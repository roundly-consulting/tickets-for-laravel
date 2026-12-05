<?php

declare(strict_types=1);

use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RoundlyConsulting\Tickets\Events\TicketCreated;
use RoundlyConsulting\Tickets\Facades\Tickets;
use RoundlyConsulting\Tickets\Models\Ticket;
use RoundlyConsulting\Tickets\Support\TicketTransaction;
use RoundlyConsulting\Tickets\Tests\Fixtures\Models\User;

/**
 * The events are `ShouldDispatchAfterCommit`: a host listener that fails runs after the write
 * committed. The action reports that failure and still answers with what it wrote — throwing
 * would make the client retry a write that exists (a second ticket with a new reference).
 */
describe('after_commit_failures_do_not_undo_the_answer', function (): void {
    it('returns the created ticket and reports a failing TicketCreated listener', function (): void {
        Exceptions::fake();
        Event::listen(TicketCreated::class, static fn () => throw new RuntimeException('listener down'));

        $ticket = Tickets::make()->subject('Printer jammed')->requester(User::query()->create(['name' => 'Ada']))->asSystem()->create();

        expect($ticket->exists)->toBeTrue()
            ->and($ticket->reference)->toBe('TCK-1')
            ->and(Ticket::query()->count())->toBe(1);

        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'listener down');
    });

    it('reports a failing callback of a nested level too — those run before the outer level\'s own', function (): void {
        Exceptions::fake();
        $model = new Ticket;

        $result = TicketTransaction::run($model, static function () use ($model): string {
            TicketTransaction::run($model, static function (): void {
                DB::afterCommit(static fn () => throw new RuntimeException('nested listener down'));
            });

            return 'written';
        });

        expect($result)->toBe('written');
        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'nested listener down');
    });

    it('still throws when the commit itself fails', function (): void {
        Exceptions::fake();
        Event::listen(TransactionCommitting::class, static fn () => throw new RuntimeException('commit refused'));

        try {
            expect(fn () => Tickets::make()->subject('Printer jammed')->requester(User::query()->create(['name' => 'Ada']))->asSystem()->create())
                ->toThrow(RuntimeException::class, 'commit refused');
        } finally {
            // The refused commit leaves the PDO transaction open; Laravel's counter is already 0.
            if (DB::connection()->getPdo()->inTransaction()) {
                DB::connection()->getPdo()->rollBack();
            }
        }

        expect(Ticket::query()->count())->toBe(0);
        Exceptions::assertNothingReported();
    });

    it('leaves a failure to the host\'s own transaction when the action runs inside one', function (): void {
        Exceptions::fake();
        Event::listen(TicketCreated::class, static fn () => throw new RuntimeException('listener down'));
        $requester = User::query()->create(['name' => 'Ada']);

        expect(fn () => DB::transaction(static fn () => Tickets::make()->subject('Printer jammed')->requester($requester)->asSystem()->create()))
            ->toThrow(RuntimeException::class, 'listener down');

        Exceptions::assertNothingReported();
    });
});
