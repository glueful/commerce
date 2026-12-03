<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Validation\ValidationException;
use PDO;

/**
 * The transaction boundary for every multi-statement stock write (stock
 * locations spec §7.0).
 *
 * - **No transaction open:** `db($context)->transaction()` opens the
 *   outermost boundary: it owns deadlock / lock-contention retry and the
 *   framework's rollback-failure recovery. Inside it the work runs in the
 *   same raw savepoint as below, so an `abort()` is undone at the savepoint
 *   and the framework transaction commits empty: a business outcome never
 *   takes (or logs) the framework's transaction-failure path.
 * - **Transaction already open:** the work runs inside a raw `SAVEPOINT`
 *   issued on the PDO handle, used only to undo this work's own partial
 *   writes. It never goes through the TransactionManager, so the manager's
 *   depth stays where the outer frame left it. A nested
 *   `db()->transaction()` would raise that depth, and when MySQL aborts the
 *   whole transaction on a deadlock the vanished savepoint makes the
 *   manager's rollback throw before it decrements: the outermost frame then
 *   recovers to depth 1 instead of 0 and replays inside a savepoint rather
 *   than a fresh transaction. No retry happens at this level; failures
 *   (retryable ones included) propagate unchanged to the outermost frame,
 *   which replays the whole operation.
 *
 * Never nest a `Connection::transaction()` around a stock write (or inside
 * one): the framework retries a retryable failure at EVERY transaction frame,
 * nested ones included, and a nested frame retries at the savepoint level, in
 * the same transaction and the same (possibly stale) MySQL snapshot. An
 * app-raised retryable failure leaves that savepoint in place, so the nested
 * frame replays deterministically into the same failure, burns the retry
 * budget it shares with the outermost frame (with the production backoff
 * sleeps, while holding locks), and the outermost frame can no longer replay
 * the operation from a fresh transaction. Open the outermost transaction with
 * `run()` (or one `db()->transaction()` at the request boundary) and let
 * everything inside it use `run()`.
 *
 * Rules for `$work`:
 * - it takes no arguments;
 * - it must not call `db()->transaction()`: inner savepoints in stock code
 *   always go through `run()`, including savepoint-guarded duplicate-key
 *   inserts;
 * - it registers its after-commit callbacks with {@see self::afterCommit()},
 *   not `db()->afterCommit()`. Inside a `run()` those are held by the scope:
 *   a work that completes hands them to the enclosing `run()`, and the
 *   outermost `run()` hands them to the TransactionManager, so they fire at
 *   the real commit (and are dropped by its rollback); an aborted, refused or
 *   failed work's callbacks are dropped with its savepoint, nested or
 *   standalone (A26). Registered this way: `stock.changed` (through
 *   StorefrontCatalogChangeDispatcher), `StockTransferred`, and the seller
 *   webhook outbox's queue hint (SellerWebhookOutboxPublisher::capture(),
 *   which a refund runs before its restock; R10). RefundService's own
 *   RefundCompleted / RefundFailed dispatches still go to the manager
 *   directly; each is registered after its scope's last possible refusal.
 * - a callback registered DIRECTLY with the manager (`db()->afterCommit()`)
 *   cannot be un-registered by a savepoint rollback, and the framework's
 *   TransactionManager has no API to remove one, so such a callback must be
 *   registered only after the work's last possible `abort()` / `refuse()`.
 *   A guard enforces it: an abort or refusal whose work left more pending
 *   manager callbacks than it started with throws a \LogicException. The
 *   check is unconditional (it does not depend on `zend.assertions`), so it
 *   holds in production too. One exception: a STANDALONE run owns its
 *   transaction, so every pending manager callback is its work's; there an
 *   aborted or refused work's callbacks are discarded by rolling that
 *   transaction back (with the manager's own `rollback()`, so nothing is
 *   logged) and an empty one is begun for the framework frame to commit.
 *
 * Business refusals (an unknown location, a short transfer, a stale
 * revision) never escape a `run()` as an exception from inside the
 * transaction: the work calls {@see self::refuse()}, which undoes it like
 * {@see self::abort()}, and `run()` throws the refusal only once it has left
 * its boundary. Standalone, that is after the (empty) framework transaction
 * committed, so the TransactionManager never logs a business outcome as
 * "Transaction failed". A refusal thrown by a nested `run()` is recognised by
 * every enclosing `run()` and handled the same way, unchanged.
 */
final class StockWriteScope
{
    /** Source of savepoint names; distinct from the manager's `trans_N` names. */
    private static int $savepointCounter = 0;

    /** @var \WeakMap<\Throwable, true>|null */
    private static ?\WeakMap $refusals = null;

    /**
     * Open scopes per connection, innermost last: the manager level each was
     * opened at and the callbacks its work registered through {@see afterCommit()}.
     *
     * @var \WeakMap<Connection, list<array{level: int, callbacks: list<callable>}>>|null
     */
    private static ?\WeakMap $frames = null;

    /**
     * Run `$work` at the correct transaction boundary and return its result,
     * or the value passed to {@see abort()} once the work has been undone.
     *
     * @throws \Throwable the refusal passed to {@see refuse()}, after the work was undone
     */
    public static function run(ApplicationContext $context, callable $work): mixed
    {
        $connection = db($context);

        if (!$connection->getTransactionManager()->isActive()) {
            // The framework transaction owns retry; the work still runs in our
            // savepoint so an abort() is undone there and returned normally, and the
            // (then empty) transaction commits instead of taking the failure path.
            // The PDO is fetched per attempt: a replay after reconnect needs the new one.
            $result = $connection->transaction(
                static fn (): mixed => self::runInSavepoint($connection, $work, true)
            );
        } else {
            $result = self::runInSavepoint($connection, $work, false);
        }

        if ($result instanceof StockWriteRefusal) {
            // Outside our boundary now: standalone, the framework transaction has
            // committed; nested, only our savepoint was undone.
            self::refusals()[$result->refusal] = true;

            throw $result->refusal;
        }

        return $result;
    }

    /**
     * Undo the enclosing `run()`'s work and make that `run()` return `$result`.
     * Used for business outcomes (e.g. "location short") that must discard
     * partial writes without an exception escaping to the caller.
     *
     * Call it only from within a `run()` work callable; anywhere else nothing catches it.
     *
     * @throws \LogicException from the enclosing `run()` if the work could not be undone
     */
    public static function abort(mixed $result): never
    {
        throw new StockWriteAborted($result);
    }

    /**
     * Undo the enclosing `run()`'s work and make that `run()` throw `$refusal`,
     * unchanged, once it has left its transaction boundary. For business
     * refusals (validation errors, conflicts, not-found) found inside the work:
     * thrown directly they would unwind a standalone framework transaction,
     * which logs them as "Transaction failed" at error level.
     *
     * Call it only from within a `run()` work callable; anywhere else nothing catches it.
     */
    public static function refuse(\Throwable $refusal): never
    {
        throw new StockWriteAborted(new StockWriteRefusal($refusal));
    }

    /**
     * The savepoint-guarded duplicate-key shape (A13): runs `$write` in a nested
     * {@see run()}, so a unique violation is undone at that inner savepoint and
     * the enclosing transaction stays usable (on PostgreSQL too), then hands the
     * violation to `$onDuplicate`, which decides: return a value (say, a winner
     * it re-read with a locking read), {@see refuse()}, or rethrow it. Nothing is
     * logged as "Transaction failed", standalone or nested. Whatever else
     * `$write` throws propagates unchanged.
     *
     * It catches `ConstraintViolationException`, the parent class, on purpose:
     * SQLite reports a duplicate as the bare constraint code, so the subclass
     * cannot tell it from any other constraint failure; `$onDuplicate` confirms it.
     *
     * Call it only from within a `run()` work callable: that outer scope owns
     * the transaction, so a standalone caller's re-read also runs inside one.
     *
     * @template T
     * @template U
     * @param callable(): T $write
     * @param callable(ConstraintViolationException): U $onDuplicate
     * @return T|U
     */
    public static function runCatchingDuplicate(
        ApplicationContext $context,
        callable $write,
        callable $onDuplicate
    ): mixed {
        try {
            return self::run($context, $write);
        } catch (ConstraintViolationException $violation) {
            return $onDuplicate($violation);
        }
    }

    /**
     * {@see runCatchingDuplicate()} for an insert whose duplicate means a
     * concurrent writer won: returns null once `$insert` succeeded, otherwise the
     * winner `$findWinner` re-reads. That re-read must be a locking (current)
     * read: on MySQL REPEATABLE READ a plain read may not see a row committed
     * after the transaction's snapshot. When there is no winner the violation was
     * something else and is rethrown.
     *
     * Call it only from within a `run()` work callable.
     *
     * @param callable(): mixed $insert
     * @param callable(): (array<string,mixed>|null) $findWinner
     * @return array<string,mixed>|null
     */
    public static function insertOrFindWinner(
        ApplicationContext $context,
        callable $insert,
        callable $findWinner
    ): ?array {
        /** @var array<string,mixed>|null */
        return self::runCatchingDuplicate(
            $context,
            static function () use ($insert): ?array {
                $insert();

                return null;
            },
            static function (ConstraintViolationException $violation) use ($findWinner): array {
                $winner = $findWinner();
                if ($winner === null) {
                    throw $violation;
                }

                return $winner;
            }
        );
    }

    /**
     * Registers `$callback` to run once the transaction commits, like
     * `db($context)->afterCommit()`, but scope-aware (A26): inside a `run()`
     * the callback is held by the innermost scope and dropped if that scope's
     * work is aborted, refused or fails, nested or standalone; once the
     * outermost scope's work completes it is handed to the TransactionManager,
     * which fires it at commit or drops it on rollback. Outside any `run()` (or
     * inside a transaction frame opened after the innermost scope) it goes to
     * the manager directly, exactly as `db()->afterCommit()` does.
     */
    public static function afterCommit(ApplicationContext $context, callable $callback): void
    {
        $connection = db($context);
        $stack = self::frames()[$connection] ?? [];
        $top = array_key_last($stack);

        if ($top === null || $stack[$top]['level'] !== $connection->getTransactionManager()->getLevel()) {
            $connection->afterCommit($callback);

            return;
        }

        $stack[$top]['callbacks'][] = $callback;
        self::frames()[$connection] = $stack;
    }

    /**
     * Returns `$check()`; a {@see ValidationException} it throws (an unknown or
     * archived location, say) is {@see self::refuse()}d instead, so the enclosing
     * `run()` throws it unchanged once its work is undone. Any other exception
     * propagates as it is.
     *
     * Call it only from within a `run()` work callable; anywhere else nothing catches it.
     *
     * @template T
     * @param callable(): T $check
     * @return T
     */
    public static function refuseInvalid(callable $check): mixed
    {
        try {
            return $check();
        } catch (ValidationException $refusal) {
            self::refuse($refusal);
        }
    }

    /**
     * `$standalone`: this run opened the framework transaction itself, so
     * everything pending in it was registered by `$work`.
     */
    private static function runInSavepoint(Connection $connection, callable $work, bool $standalone): mixed
    {
        $pdo = $connection->getPDO();
        $manager = $connection->getTransactionManager();
        $pendingBefore = $manager->getPendingCommitCallbackCount();
        $name = 'stock_ws_' . ++self::$savepointCounter;
        $pdo->exec("SAVEPOINT {$name}");
        self::openFrame($connection, $manager->getLevel());

        try {
            $result = $work();
            $pdo->exec("RELEASE SAVEPOINT {$name}");
        } catch (\Throwable $failure) {
            // The work is undone (or the transaction is lost): its scope-held
            // callbacks go with it.
            self::closeFrame($connection);
            $undoFailure = self::rollBackToSavepoint($pdo, $name);

            // A refusal re-thrown by a nested run() is still a refusal here.
            if (!$failure instanceof StockWriteAborted && isset(self::refusals()[$failure])) {
                $failure = new StockWriteAborted(new StockWriteRefusal($failure));
            }

            if ($failure instanceof StockWriteAborted) {
                if ($undoFailure !== null) {
                    // The partial writes are still in place: returning the result would
                    // report a clean outcome (and a standalone frame would commit them).
                    throw new \LogicException('Stock write abort could not be undone.', 0, $undoFailure);
                }

                // The savepoint rollback cannot un-register a callback the manager holds,
                // so one registered by the undone work would still fire on commit.
                // Checked unconditionally (not an assert(): zend.assertions is off in
                // production php.ini), it costs one count per aborted run.
                if ($manager->getPendingCommitCallbackCount() > $pendingBefore) {
                    // Standalone at manager level 1 this run owns the transaction, so every
                    // pending callback is the undone work's: roll the (already undone)
                    // transaction back, which discards them, and begin an empty one for the
                    // framework frame to commit. No failure is logged; the outcome is
                    // returned as usual. At any deeper level the work leaked a transaction
                    // frame of its own, rollback() would only reach that frame's savepoint
                    // and the level-1 callbacks would survive: that is the guard's case (R2).
                    if ($standalone && $manager->getLevel() === 1) {
                        $manager->rollback();
                        $manager->begin();

                        return $failure->result;
                    }

                    throw new \LogicException(
                        'Stock write aborted after registering an afterCommit callback directly with '
                            . 'the transaction manager; use StockWriteScope::afterCommit(), or register '
                            . 'it only after the last possible abort.'
                    );
                }

                return $failure->result;
            }

            // A real failure is in flight: the undo failure (e.g. the savepoint
            // vanished because the database aborted the whole transaction) is
            // dropped so the original reaches the outermost frame, whose own
            // recovery rolls back the real transaction.
            throw $failure;
        }

        // Completed: hand the work's callbacks on, to the enclosing scope when it was
        // opened at this same manager level, otherwise to the manager (at the level
        // this scope runs in, so a frame that rolls back drops them).
        $callbacks = self::closeFrame($connection);
        $stack = self::frames()[$connection] ?? [];
        $parent = array_key_last($stack);
        if ($parent !== null && $stack[$parent]['level'] === $manager->getLevel()) {
            array_push($stack[$parent]['callbacks'], ...$callbacks);
            self::frames()[$connection] = $stack;
        } else {
            foreach ($callbacks as $callback) {
                $connection->afterCommit($callback);
            }
        }

        return $result;
    }

    private static function openFrame(Connection $connection, int $level): void
    {
        $stack = self::frames()[$connection] ?? [];
        $stack[] = ['level' => $level, 'callbacks' => []];
        self::frames()[$connection] = $stack;
    }

    /**
     * Pops the innermost scope of `$connection` and returns its callbacks.
     *
     * @return list<callable>
     */
    private static function closeFrame(Connection $connection): array
    {
        $stack = self::frames()[$connection] ?? [];
        $frame = array_pop($stack);
        if ($stack === []) {
            unset(self::frames()[$connection]);
        } else {
            self::frames()[$connection] = $stack;
        }

        return $frame['callbacks'] ?? [];
    }

    /**
     * @return \WeakMap<Connection, list<array{level: int, callbacks: list<callable>}>>
     */
    private static function frames(): \WeakMap
    {
        return self::$frames ??= new \WeakMap();
    }

    /**
     * Refusals already thrown by a `run()`, so an enclosing `run()` that sees one
     * propagate treats it as a refusal too. Weak keys: nothing is retained.
     *
     * @return \WeakMap<\Throwable, true>
     */
    private static function refusals(): \WeakMap
    {
        return self::$refusals ??= new \WeakMap();
    }

    /**
     * Undo this scope's own work. Returns null on success, or the failure of
     * `ROLLBACK TO SAVEPOINT` when the work could not be undone. A failed
     * `RELEASE` after a successful rollback is ignored: the work is undone and
     * the leftover savepoint name is never reused.
     */
    private static function rollBackToSavepoint(PDO $pdo, string $name): ?\Throwable
    {
        try {
            $pdo->exec("ROLLBACK TO SAVEPOINT {$name}");
        } catch (\Throwable $rollbackFailure) {
            return $rollbackFailure;
        }

        try {
            $pdo->exec("RELEASE SAVEPOINT {$name}");
        } catch (\Throwable) {
            // Work already undone; see the method docblock.
        }

        return null;
    }
}
