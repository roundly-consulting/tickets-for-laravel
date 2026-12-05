<?php

declare(strict_types=1);

namespace RoundlyConsulting\Tickets\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Every mutating action runs here: on the model's connection, retried after a deadlock
 * when this is the outermost transaction (Laravel never retries a nested level).
 *
 * The outermost level also keeps the answer once the write committed: the events are
 * `ShouldDispatchAfterCommit`, so a host listener that fails throws out of the commit of a
 * write that already exists. That failure is reported and the callback's result returned —
 * a thrown error would make the client retry the write (a second ticket, say). A nested level
 * commits nothing, so it keeps Laravel's plain behaviour.
 *
 * @internal
 */
final class TicketTransaction
{
    public const int ATTEMPTS = 3;

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function run(Model $model, Closure $callback): mixed
    {
        $connection = $model->getConnection();

        if ($connection->transactionLevel() > 0) {
            return $connection->transaction($callback, self::ATTEMPTS);
        }

        // Per attempt: the callback returned, and nothing rolled the transaction back since. A
        // refused commit rolls back (Laravel runs the rollback callbacks), so both together
        // mean the commit went through and whatever threw ran after it. A rollback flag rather
        // than a first after-commit callback: a nested level's callbacks run before this
        // level's own, so a failing one of them would come before any flag of ours.
        $state = new class
        {
            public bool $returned = false;

            public bool $rolledBack = false;

            public mixed $result = null;
        };

        try {
            return $connection->transaction(static function () use ($connection, $callback, $state): mixed {
                $state->returned = false;
                $state->rolledBack = false;
                $connection->afterRollBack(static function () use ($state): void {
                    $state->rolledBack = true;
                });

                $state->result = $callback();
                $state->returned = true;

                return $state->result;
            }, self::ATTEMPTS);
        } catch (Throwable $exception) {
            if (! $state->returned || $state->rolledBack) {
                throw $exception;
            }

            report($exception);

            /** @var TReturn */
            return $state->result;
        }
    }
}
