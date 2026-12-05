<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Tickets\DataTransferObjects\TagData;
use RoundlyConsulting\Tickets\DataTransferObjects\UpdateTagData;
use RoundlyConsulting\Tickets\Enums\ActivityType;
use RoundlyConsulting\Tickets\Events\TicketTagged;
use RoundlyConsulting\Tickets\Events\TicketUntagged;
use RoundlyConsulting\Tickets\Exceptions\InvalidTagException;
use RoundlyConsulting\Tickets\Facades\Tickets;
use RoundlyConsulting\Tickets\Models\Ticket;
use RoundlyConsulting\Tickets\Models\TicketActivity;
use RoundlyConsulting\Tickets\Models\TicketTag;
use RoundlyConsulting\Tickets\Tests\Fixtures\Models\Project;
use RoundlyConsulting\Tickets\Tests\Fixtures\Models\User;
use RoundlyConsulting\Tickets\Tests\Support\RecordsLocks;

function tagTicket(?Project $project = null): Ticket
{
    return Tickets::make()->subject('Printer offline')->requester(User::query()->create(['name' => 'Ada']))->project($project)->asSystem()->create();
}

/**
 * @return list<string>
 */
function tagSlugs(Ticket $ticket): array
{
    return Tickets::for($ticket)->tags()->all()->pluck('slug')->sort()->values()->all();
}

describe('tag admin', function (): void {
    it('creates global and project tags, with a colour', function (): void {
        $project = Project::query()->create(['name' => 'Helpdesk', 'key' => 'SUP']);

        $global = Tickets::tags()->create('Printer', color: '#F24E29');
        $scoped = Tickets::tags()->create(new TagData('Printer', project: $project));

        expect($global->slug)->toBe('printer')
            ->and($global->color)->toBe('#f24e29')
            ->and($global->project_type)->toBeNull()
            ->and($scoped->slug)->toBe('printer')
            ->and($scoped->project?->is($project))->toBeTrue()
            ->and(Tickets::tags()->all()->modelKeys())->toBe([$global->id])
            ->and(Tickets::tags()->all($project)->modelKeys())->toEqualCanonicalizing([$global->id, $scoped->id]);
    });

    it('refuses a bad name, a bad colour and a name the scope holds', function (Closure $create, string $message): void {
        Tickets::tags()->create('printer');

        expect($create)->toThrow(InvalidTagException::class, $message);
    })->with([
        'empty' => [fn () => Tickets::tags()->create('  '), 'name'],
        'too long' => [fn () => Tickets::tags()->create(str_repeat('a', 65)), 'name'],
        'no slug' => [fn () => Tickets::tags()->create('!!!'), 'name'],
        'colour' => [fn () => Tickets::tags()->create('scanner', color: 'red'), 'red'],
        'duplicate' => [fn () => Tickets::tags()->create('Printer'), 'Printer'],
    ]);

    it('finds or creates a tag once', function (): void {
        $first = Tickets::tags()->findOrCreate('Printer');
        $again = Tickets::tags()->findOrCreate('printer');

        expect($again->is($first))->toBeTrue()
            ->and(TicketTag::query()->count())->toBe(1);
    });

    it('renames a tag, its slug following, and recolours it', function (): void {
        $tag = Tickets::tags()->create('printer');
        Tickets::tags()->create('scanner');

        Tickets::tags()->rename($tag, 'Printers');
        Tickets::tags()->recolor($tag, '#00aa00');

        expect($tag->fresh()?->slug)->toBe('printers')
            ->and($tag->fresh()?->color)->toBe('#00aa00')
            ->and(Tickets::tags()->findOrCreate('printers')->is($tag))->toBeTrue()
            ->and(fn () => Tickets::tags()->rename($tag, 'Scanner'))->toThrow(InvalidTagException::class, 'Scanner')
            ->and(Tickets::tags()->update($tag, new UpdateTagData(color: null))->color)->toBeNull();
    });

    it('takes a deleted tag off its tickets, on the record, and brings the name back empty', function (): void {
        Event::fake([TicketUntagged::class, TicketTagged::class]);
        $agent = User::query()->create(['name' => 'Grace']);
        $ticket = tagTicket();
        $other = tagTicket();
        $trashed = tagTicket();
        $tag = Tickets::tags()->create('printer');
        $kept = Tickets::tags()->create('scanner');
        foreach ([$ticket, $other, $trashed] as $carrier) {
            Tickets::for($carrier)->asSystem()->tags()->attach([$tag, $kept]);
        }
        Tickets::for($trashed)->asSystem()->delete();

        $this->actingAs($agent);
        Tickets::tags()->delete($tag);

        $untagged = TicketActivity::query()->where('ticket_id', $ticket->id)->where('type', ActivityType::Untagged->value)->sole();
        expect(tagSlugs($ticket))->toBe(['scanner'])
            ->and(tagSlugs($other))->toBe(['scanner'])
            ->and($tag->tickets()->withTrashed()->count())->toBe(0)
            ->and($untagged->properties)->toBe(['added' => [], 'removed' => ['printer']])
            ->and($untagged->actor_id)->toBe($agent->id)
            ->and(fn () => Tickets::tags()->rename(Tickets::tags()->create('fax'), 'printer'))->toThrow(InvalidTagException::class);
        Event::assertDispatchedTimes(TicketUntagged::class, 2);

        // The name is the tag's for good (the row comes back) — its old tickets are not.
        $back = Tickets::tags()->create('Printer', color: '#123456');

        expect($back->is($tag))->toBeTrue()
            ->and($back->trashed())->toBeFalse()
            ->and($back->color)->toBe('#123456')
            ->and(TicketTag::withTrashed()->where('slug', 'like', 'printer%')->count())->toBe(1)
            ->and(tagSlugs($ticket))->toBe(['scanner'])
            ->and($back->tickets()->withTrashed()->count())->toBe(0);
    });

    it('never re-labels old tickets when one ticket gets a deleted tag\'s name', function (): void {
        Event::fake([TicketTagged::class]);
        $old = tagTicket();
        Tickets::for($old)->asSystem()->tags()->attach('legacy');
        Tickets::tags()->delete(Tickets::tags()->find('legacy') ?? throw new RuntimeException('no tag'));
        $new = tagTicket();

        Tickets::for($new)->asSystem()->tags()->attach('legacy');

        expect(tagSlugs($old))->toBe([])
            ->and(tagSlugs($new))->toBe(['legacy']);
        Event::assertDispatchedTimes(TicketTagged::class, 2);
    });
});

describe('ticket tags', function (): void {
    /**
     * A name whose slug outgrows the column's 80 characters (`щ` transliterates to several
     * letters): the lookup cuts the slug the way the stored one is cut, so the name finds its tag.
     */
    it('finds a long-slug name again instead of creating a -2 tag', function (): void {
        $name = str_repeat('щ', 64);
        $first = tagTicket();
        $second = tagTicket();

        Tickets::for($first)->asSystem()->tags()->attach($name);
        Tickets::for($second)->asSystem()->tags()->attach($name);
        Tickets::tags()->findOrCreate($name);

        $tag = TicketTag::withTrashed()->sole();

        expect(mb_strlen($tag->slug))->toBeLessThanOrEqual(80)
            ->and(tagSlugs($first))->toBe([$tag->slug])
            ->and(tagSlugs($second))->toBe([$tag->slug])
            ->and(Tickets::tags()->find($name)?->is($tag))->toBeTrue()
            ->and(fn () => Tickets::tags()->create($name))->toThrow(InvalidTagException::class);
    });

    it('attaches by name and model, creating unknown names, idempotently', function (): void {
        Event::fake([TicketTagged::class]);
        $ticket = tagTicket();
        $scanner = Tickets::tags()->create('scanner');

        $tags = Tickets::for($ticket)->asSystem()->tags();
        $chained = $tags->attach(['printer', $scanner])->attach('printer');

        $entry = $ticket->activities()->where('type', ActivityType::Tagged->value)->sole();

        expect($chained)->toBe($tags)
            ->and($tags->ticket())->toBe($ticket)
            ->and(tagSlugs($ticket))->toBe(['printer', 'scanner'])
            ->and(keySorted($entry->properties))->toBe(['added' => ['printer', 'scanner'], 'removed' => []]);

        Event::assertDispatchedTimes(TicketTagged::class, 1);
    });

    it('detaches, ignoring tags the ticket does not carry', function (): void {
        Event::fake([TicketUntagged::class]);
        $ticket = tagTicket();
        Tickets::for($ticket)->asSystem()->tags()->attach(['printer', 'scanner']);
        $activities = TicketActivity::query()->count();

        Tickets::for($ticket)->asSystem()->tags()->detach(['printer', 'unknown'])->detach('printer');

        expect(tagSlugs($ticket))->toBe(['scanner'])
            ->and(TicketActivity::query()->count())->toBe($activities + 1)
            ->and($ticket->activities()->where('type', ActivityType::Untagged->value)->sole()->properties)->toBe(['added' => [], 'removed' => ['printer']]);

        Event::assertDispatchedTimes(TicketUntagged::class, 1);
    });

    it('syncs to exactly a set, with one activity entry for the diff', function (): void {
        Event::fake([TicketTagged::class, TicketUntagged::class]);
        $ticket = tagTicket();
        Tickets::for($ticket)->asSystem()->tags()->attach(['printer', 'scanner']);

        Tickets::for($ticket)->asSystem()->tags()->sync(['scanner', 'toner'])->sync(['scanner', 'toner']);

        $entries = $ticket->activities()->whereIn('type', [ActivityType::Tagged->value, ActivityType::Untagged->value])->get();

        expect(tagSlugs($ticket))->toBe(['scanner', 'toner'])
            ->and($entries)->toHaveCount(2)
            ->and($entries->last()?->properties)->toBe(['added' => ['toner'], 'removed' => ['printer']]);

        Event::assertDispatchedTimes(TicketTagged::class, 2);
        Event::assertDispatchedTimes(TicketUntagged::class, 1);
    });

    it('creates an unknown name in the ticket\'s project, and finds global tags too', function (): void {
        $project = Project::query()->create(['name' => 'Helpdesk', 'key' => 'SUP']);
        $global = Tickets::tags()->create('printer');
        $ticket = tagTicket($project);

        Tickets::for($ticket)->asSystem()->tags()->attach(['printer', 'vpn']);

        $vpn = TicketTag::query()->where('slug', 'vpn')->sole();

        expect($ticket->tags()->pluck('ticket_tags.id')->all())->toContain($global->id)
            ->and($vpn->project?->is($project))->toBeTrue();
    });

    it('prefers a live global tag to a deleted project tag of the same name', function (bool $freeForm): void {
        config()->set('tickets.tags.free_form', $freeForm);
        $project = Project::query()->create(['name' => 'Support', 'key' => 'SUP']);
        $global = Tickets::tags()->create('printer');
        $deleted = Tickets::tags()->delete(Tickets::tags()->create('printer', project: $project));
        $ticket = tagTicket($project);

        Tickets::for($ticket)->asSystem()->tags()->attach('printer');

        expect(Tickets::for($ticket)->tags()->all()->modelKeys())->toBe([$global->getKey()])
            ->and($deleted->fresh()?->trashed())->toBeTrue();
    })->with(['free_form on' => [true], 'free_form off' => [false]]);

    it('brings a deleted project tag back only when no live tag has the name', function (): void {
        $project = Project::query()->create(['name' => 'Support', 'key' => 'SUP']);
        $deleted = Tickets::tags()->delete(Tickets::tags()->create('printer', project: $project));
        $ticket = tagTicket($project);

        Tickets::for($ticket)->asSystem()->tags()->attach('printer');

        expect(Tickets::for($ticket)->tags()->all()->modelKeys())->toBe([$deleted->getKey()])
            ->and($deleted->fresh()?->trashed())->toBeFalse();
    });

    it('refuses an unknown name with free-form tags off', function (): void {
        config()->set('tickets.tags.free_form', 'off');
        $ticket = tagTicket();
        Tickets::tags()->create('printer');

        Tickets::for($ticket)->asSystem()->tags()->attach('printer');

        expect(fn () => Tickets::for($ticket)->asSystem()->tags()->attach('vpn'))->toThrow(InvalidTagException::class, 'vpn')
            ->and(tagSlugs($ticket))->toBe(['printer']);
    });

    it('refuses another project\'s tag and a deleted one', function (): void {
        $project = Project::query()->create(['name' => 'Helpdesk', 'key' => 'SUP']);
        $other = Project::query()->create(['name' => 'Facilities', 'key' => 'FAC']);
        $foreign = Tickets::tags()->create('printer', project: $other);
        $deleted = Tickets::tags()->create('old');
        Tickets::tags()->delete($deleted);
        $ticket = tagTicket($project);

        expect(fn () => Tickets::for($ticket)->asSystem()->tags()->attach($foreign))->toThrow(InvalidTagException::class, 'printer')
            ->and(fn () => Tickets::for($ticket)->asSystem()->tags()->attach($deleted))->toThrow(InvalidTagException::class)
            ->and(fn () => Tickets::for(tagTicket())->asSystem()->tags()->attach($foreign))->toThrow(InvalidTagException::class);
    });

    it('files a ticket with its tags', function (): void {
        $ticket = Tickets::make()->subject('a')->requester(User::query()->create())->tags(['printer'])->tags('scanner')->asSystem()->create();

        expect(tagSlugs($ticket))->toBe(['printer', 'scanner'])
            ->and(Ticket::query()->taggedWith('printer')->pluck('id')->all())->toBe([$ticket->id]);
    });
});

describe('advisory_locks', function (): void {
    it('takes the tags advisory row before the ticket row when a name is attached', function (): void {
        $ticket = tagTicket();
        // The advisory row exists after its first use; the first use also inserts it.
        Tickets::tags()->create('seed');
        RecordsLocks::start();

        Tickets::for($ticket)->asSystem()->tags()->attach('printer');

        // The name is unknown, so creating it takes the same advisory row again — re-entrant
        // inside one transaction — and only then the ticket row. Each lookup by name under the
        // advisory row is a locking read (`ticket_tags`): on MySQL a plain one would read the
        // snapshot from before the wait and miss a tag the previous holder committed.
        expect(RecordsLocks::tables())->toBe(['ticket_sequences', 'ticket_tags', 'ticket_sequences', 'ticket_tags', 'tickets']);
    })->skip(fn (): bool => ! RecordsLocks::available(), 'lock recording is a sqlite grammar');

    it('takes no advisory row for tags given as models', function (): void {
        $ticket = tagTicket();
        $tag = Tickets::tags()->create('printer');
        RecordsLocks::start();

        Tickets::for($ticket)->asSystem()->tags()->attach($tag);

        expect(RecordsLocks::tables()[0] ?? null)->toBe('tickets');
    })->skip(fn (): bool => ! RecordsLocks::available(), 'lock recording is a sqlite grammar');

    it('serialises tag admin writes on the advisory row', function (Closure $write): void {
        $tag = Tickets::tags()->create('printer');
        RecordsLocks::start();

        $write($tag);

        expect(RecordsLocks::tables()[0] ?? null)->toBe('ticket_sequences');
    })->with([
        'create' => [fn () => Tickets::tags()->create('scanner')],
        'rename' => [fn (TicketTag $tag) => Tickets::tags()->rename($tag, 'printers')],
        'delete' => [fn (TicketTag $tag) => Tickets::tags()->delete($tag)],
    ])->skip(fn (): bool => ! RecordsLocks::available(), 'lock recording is a sqlite grammar');
});
