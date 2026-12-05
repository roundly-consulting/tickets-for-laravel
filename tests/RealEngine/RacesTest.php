<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RoundlyConsulting\Tickets\DataTransferObjects\SweepResult;
use RoundlyConsulting\Tickets\Enums\ActivityType;
use RoundlyConsulting\Tickets\Enums\LinkType;
use RoundlyConsulting\Tickets\Enums\TicketStatus;
use RoundlyConsulting\Tickets\Exceptions\InvalidCategoryException;
use RoundlyConsulting\Tickets\Exceptions\InvalidTicketLinkException;
use RoundlyConsulting\Tickets\Exceptions\TicketBlockedException;
use RoundlyConsulting\Tickets\Facades\Tickets;
use RoundlyConsulting\Tickets\Models\Ticket;
use RoundlyConsulting\Tickets\Models\TicketCategory;
use RoundlyConsulting\Tickets\Models\TicketGuest;
use RoundlyConsulting\Tickets\Models\TicketLink;
use RoundlyConsulting\Tickets\Models\TicketTag;
use RoundlyConsulting\Tickets\Tests\Fixtures\Models\Project;
use RoundlyConsulting\Tickets\Tests\Fixtures\Models\User;
use RoundlyConsulting\Tickets\Tests\Support\Racer;

/**
 * Two sessions at once on a real engine (pgsql, mysql). The parent holds its transaction
 * open while a forked racer runs the competing write, then commits; the racer must wait on
 * the lock and decide on the committed state.
 */
describe('reference_allocation_is_race_free', function (): void {
    it('hands two concurrent creates in one project distinct, gap-free numbers', function (): void {
        $user = User::query()->create(['name' => 'Ada']);
        $project = Project::query()->create(['name' => 'Support', 'key' => 'SUP']);
        $racer = new Racer;

        DB::transaction(function () use ($user, $project, $racer): void {
            Tickets::make()->subject('parent')->requester($user)->project($project)->asSystem()->create();

            $racer->run(static fn (): string => Tickets::make()->subject('racer')
                ->requester(User::on('racer')->findOrFail($user->id))
                ->project(Project::on('racer')->findOrFail($project->id))
                ->asSystem()
                ->create()->reference)->waitUntilBlockedOrDone();
        });

        expect($racer->outcome())->toBe('SUP-2')
            ->and(Ticket::query()->orderBy('number')->pluck('reference')->all())->toBe(['SUP-1', 'SUP-2']);
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');

    it('creates the sequence row once when the first two tickets race', function (): void {
        $user = User::query()->create(['name' => 'Ada']);
        $racer = new Racer;

        DB::transaction(function () use ($user, $racer): void {
            Tickets::make()->subject('parent')->requester($user)->asSystem()->create();

            $racer->run(static fn (): string => Tickets::make()->subject('racer')
                ->requester(User::on('racer')->findOrFail($user->id))
                ->asSystem()
                ->create()->reference)->waitUntilBlockedOrDone();
        });

        expect($racer->outcome())->toBe('TCK-2')
            ->and(Ticket::query()->pluck('number')->sort()->values()->all())->toBe([1, 2]);
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');
});

describe('guest_resolution', function (): void {
    it('resolves two concurrent first tickets from one new guest to one guest', function (): void {
        $racer = new Racer;
        $fields = ['name' => 'Jo', 'email' => 'jo@acme.test'];

        $parentGuest = DB::transaction(function () use ($fields, $racer): TicketGuest {
            $guest = Tickets::guests()->resolve($fields);

            $racer->run(static fn (): string => (string) Tickets::guests()->resolve($fields)->getKey())->waitUntilBlockedOrDone();

            return $guest;
        });

        expect($racer->outcome())->toBe((string) $parentGuest->getKey())
            ->and(TicketGuest::query()->count())->toBe(1);
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');
});

describe('advisory_locks', function (): void {
    it('lets only one of two crossing category moves through', function (): void {
        $a = TicketCategory::factory()->create();
        $b = TicketCategory::factory()->create();
        $racer = new Racer;

        DB::transaction(function () use ($a, $b, $racer): void {
            Tickets::categories()->move($a, $b);

            $racer->run(static function () use ($a, $b): string {
                try {
                    Tickets::categories()->move(TicketCategory::on('racer')->findOrFail($b->id), $a->id);

                    return 'moved';
                } catch (InvalidCategoryException) {
                    return 'cycle';
                }
            })->waitUntilBlockedOrDone();
        });

        expect($racer->outcome())->toBe('cycle')
            ->and($a->fresh()?->parent_id)->toBe($b->id)
            ->and($b->fresh()?->parent_id)->toBeNull();
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');

    it('keeps a NULL-scoped category slug unique under concurrent creates', function (): void {
        $racer = new Racer;

        DB::transaction(function () use ($racer): void {
            Tickets::categories()->make('Billing')->create();

            $racer->run(static fn (): string => Tickets::categories()->make('Billing')->create()->slug)->waitUntilBlockedOrDone();
        });

        expect($racer->outcome())->not->toBe('billing')
            ->and(TicketCategory::query()->pluck('slug')->unique()->count())->toBe(2);
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');

    it('finds or creates one global tag under concurrent findOrCreate calls', function (): void {
        $racer = new Racer;

        $parentTag = DB::transaction(function () use ($racer): TicketTag {
            $tag = Tickets::tags()->findOrCreate('printer');

            $racer->run(static fn (): string => (string) Tickets::tags()->findOrCreate('Printer')->getKey())->waitUntilBlockedOrDone();

            return $tag;
        });

        expect($racer->outcome())->toBe((string) $parentTag->getKey())
            ->and(TicketTag::withTrashed()->count())->toBe(1)
            ->and($parentTag->slug)->toBe('printer');
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');

    /**
     * MySQL REPEATABLE READ: the racer's category read opens its snapshot before it waits on
     * `lock:tags`, so a plain tag lookup after the wait still misses the parent's new tag — and a
     * second global `printer` saves, its NULL project columns colliding with nothing in the
     * unique index. The lookup under the lock is a locking read: it sees the committed tag.
     */
    it('reuses a global tag a concurrent create made while the racer waited on the tag lock', function (): void {
        $user = User::query()->create(['name' => 'Ada']);
        $category = Tickets::categories()->make('Hardware')->create();
        $racer = new Racer;

        $parentTag = DB::transaction(function () use ($user, $racer, $category): TicketTag {
            $ticket = Tickets::make()->subject('parent')->requester($user)->tags(['printer'])->asSystem()->create();

            $racer->run(static fn (): string => Tickets::make()->subject('racer')
                ->requester(User::on('racer')->findOrFail($user->id))
                ->category($category->id)
                ->tags(['printer'])
                ->asSystem()
                ->create()->tags()->pluck('ticket_tags.id')->implode(','))->waitUntilBlockedOrDone();

            return $ticket->tags()->sole();
        });

        expect($racer->outcome())->toBe((string) $parentTag->getKey())
            ->and(TicketTag::withTrashed()->pluck('slug')->all())->toBe(['printer']);
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');

    it('lets only one of two crossing blocks links through', function (): void {
        $requester = User::query()->create(['name' => 'Ada']);
        $a = Tickets::make()->subject('a')->requester($requester)->asSystem()->create();
        $b = Tickets::make()->subject('b')->requester($requester)->asSystem()->create();
        $racer = new Racer;

        DB::transaction(function () use ($a, $b, $racer): void {
            Tickets::for($a)->asSystem()->links()->add($b, LinkType::Blocks);

            $racer->run(static function () use ($a, $b): string {
                try {
                    Tickets::for(Ticket::on('racer')->findOrFail($b->id))->asSystem()->links()->add(Ticket::on('racer')->findOrFail($a->id), LinkType::Blocks);

                    return 'linked';
                } catch (InvalidTicketLinkException) {
                    return 'cycle';
                }
            })->waitUntilBlockedOrDone();
        });

        expect($racer->outcome())->toBe('cycle')
            ->and(TicketLink::query()->count())->toBe(1);
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');
});

describe('overdue_fires_once', function (): void {
    it('flags an overdue ticket once under two concurrent sweeps', function (): void {
        $ticket = Tickets::make()->subject('Renew the certificate')->requester(User::query()->create(['name' => 'Ada']))
            ->due(CarbonImmutable::now()->subHour())->asSystem()->create();
        $racer = new Racer;

        $parent = DB::transaction(function () use ($racer): SweepResult {
            $result = Tickets::sweep();

            // The racer reads the ticket as not flagged yet, then waits on the parent's row lock.
            $racer->run(static fn (): string => (string) Tickets::sweep()->overdue)->waitUntilBlockedOrDone();

            return $result;
        });

        expect($parent->overdue)->toBe(1)
            ->and($racer->outcome())->toBe('0')
            ->and($ticket->activities()->where('type', ActivityType::Overdue->value)->count())->toBe(1);
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');
});

describe('blocked_start', function (): void {
    it('refuses a start that waited on a blocks link being added to the ticket', function (): void {
        defineAgents();
        config()->set('tickets.links.blockers_prevent_start', 'on');
        $agent = User::query()->create(['name' => 'Grace', 'is_agent' => true]);
        $ticket = Tickets::make()->subject('ticket')->requester($agent)->asSystem()->create();
        $blocker = Tickets::make()->subject('blocker')->requester($agent)->asSystem()->create();
        $racer = new Racer;

        DB::transaction(function () use ($ticket, $blocker, $agent, $racer): void {
            Tickets::for($blocker)->asSystem()->links()->add($ticket, LinkType::Blocks);

            // The racer waits on the ticket row the link holds, then reads the committed link.
            $racer->run(static function () use ($ticket, $agent): string {
                try {
                    Tickets::for(Ticket::on('racer')->findOrFail($ticket->id))->by(User::on('racer')->findOrFail($agent->id))->start();

                    return 'started';
                } catch (TicketBlockedException $exception) {
                    return 'blocked: '.implode(',', $exception->blockers());
                }
            })->waitUntilBlockedOrDone();
        });

        expect($racer->outcome())->toBe('blocked: TCK-2')
            ->and($ticket->fresh()?->status)->toBe(TicketStatus::New);
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');

    it('decides a start racing its blocker\'s reopen on the committed state, without waiting on the blocker', function (): void {
        defineAgents();
        config()->set('tickets.links.blockers_prevent_start', 'on');
        $agent = User::query()->create(['name' => 'Grace', 'is_agent' => true]);
        $ticket = Tickets::make()->subject('ticket')->requester($agent)->asSystem()->create();
        $blocker = Tickets::make()->subject('blocker')->requester($agent)->asSystem()->create();
        Tickets::for($blocker)->asSystem()->links()->add($ticket, LinkType::Blocks);
        Tickets::for($blocker)->by($agent)->resolve();
        $racer = new Racer;

        DB::transaction(function () use ($ticket, $blocker, $agent, $racer): void {
            Tickets::for($blocker)->by($agent)->reopen();

            // Uncommitted: the racer still reads the blocker as resolved — the start comes first.
            $racer->run(static fn (): string => Tickets::for(Ticket::on('racer')->findOrFail($ticket->id))
                ->by(User::on('racer')->findOrFail($agent->id))->start()->status()->value)->waitUntilBlockedOrDone();
        });

        expect($racer->outcome())->toBe('in_progress')
            ->and($blocker->fresh()?->status)->toBe(TicketStatus::Open)
            ->and(fn () => Tickets::for(Ticket::query()->findOrFail($ticket->id))->by($agent)->wait()->start())->toThrow(TicketBlockedException::class);
    })->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl')->group('real-engine');
});
