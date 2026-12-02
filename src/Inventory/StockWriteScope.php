<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Bootstrap\ApplicationContext;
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
 * Rules for `$work`:
 * - it takes no arguments;
 * - it must not call `db()->transaction()`: inner savepoints in stock code
 *   always go through `run()`, including savepoint-guarded duplicate-key
 *   inserts;
 * - it registers `afterCommit` callbacks only after its last possible
 *   `abort()`, because a savepoint rollback cannot un-register a callback
 *   the manager holds at the outer level.
 */
final class StockWriteScope
{
    /** Source of savepoint names; distinct from the manager's `trans_N` names. */
    private static int $savepointCounter = 0;

    /**
     * Run `$work` at the correct transaction boundary and return its result,
     * or the value passed to {@see abort()} once the work has been undone.
     */
    public static function run(ApplicationContext $context, callable $work): mixed
    {
        $connection = db($context);

        if (!$connection->getTransactionManager()->isActive()) {
            // The framework transaction owns retry; the work still runs in our
            // savepoint so an abort() is undone there and returned normally, and the
            // (then empty) transaction commits instead of taking the failure path.
            // The PDO is fetched per attempt: a replay after reconnect needs the new one.
            return $connection->transaction(
                static fn (): mixed => self::runInSavepoint($connection->getPDO(), $work)
            );
        }

        return self::runInSavepoint($connection->getPDO(), $work);
    }

    /**
     * Undo the enclosing `run()`'s work and make that `run()` return `$result`.
     * Used for business outcomes (e.g. "location short") that must discard
     * partial writes without an exception escaping to the caller.
     */
    public static function abort(mixed $result): never
    {
        throw new StockWriteAborted($result);
    }

    private static function runInSavepoint(PDO $pdo, callable $work): mixed
    {
        $name = 'stock_ws_' . ++self::$savepointCounter;
        $pdo->exec("SAVEPOINT {$name}");

        try {
            $result = $work();
            $pdo->exec("RELEASE SAVEPOINT {$name}");

            return $result;
        } catch (\Throwable $failure) {
            self::rollBackToSavepoint($pdo, $name);

            if ($failure instanceof StockWriteAborted) {
                return $failure->result;
            }

            throw $failure;
        }
    }

    /**
     * Best-effort undo of this scope's own work. A failure here (the
     * savepoint vanished because the database aborted the whole transaction)
     * is swallowed so the original failure reaches the outermost frame, whose
     * own recovery rolls back the real transaction.
     */
    private static function rollBackToSavepoint(PDO $pdo, string $name): void
    {
        try {
            $pdo->exec("ROLLBACK TO SAVEPOINT {$name}");
            $pdo->exec("RELEASE SAVEPOINT {$name}");
        } catch (\Throwable) {
            // Deliberately swallowed; see the method docblock.
        }
    }
}
