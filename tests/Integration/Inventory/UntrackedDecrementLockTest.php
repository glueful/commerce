<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockWriteScope;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\QueryLoggingPdoStatement;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Commerce\Tests\Support\ServerRaceLane;

/**
 * A5: a decrement of an untracked variant decides "not claimable" from a
 * plain read and takes no row lock at all (no locking read is issued).
 *
 * The MySQL motivation for A5 was that InnoDB keeps a row lock taken after a
 * savepoint once the savepoint is rolled back (as the MySQL manual's SAVEPOINT
 * page says). Measured on MySQL 5.7.44 and 8.0.44 it does not: ROLLBACK TO
 * SAVEPOINT releases the record, gap and duplicate-key locks taken after the
 * savepoint, exactly as PostgreSQL does. {@see self::testAnUndoneScopeReleasesTheRowLockItsWorkTook()}
 * pins that on every server lane, so the old code's lock (taken inside the
 * decrement's own scope) was released by its undo on both engines; the
 * query-log assertion is what guards A5.
 */
final class UntrackedDecrementLockTest extends CommerceTestCase
{
    use ServerRaceLane;

    private const UNTRACKED = 'untrkdecv001';

    public function testUntrackedOrMissingDecrementReturnsFalseAndWritesNothing(): void
    {
        $stock = new StockRepository(null, new StockLocationResolver(new StockLocationRepository()));
        $stock->ensureRow($this->context, '', self::UNTRACKED, false);

        self::assertFalse($stock->decrement($this->context, '', self::UNTRACKED, 1));
        self::assertFalse($stock->decrement($this->context, '', 'untrkmissing', 1));
        self::assertSame(0, $stock->quantity($this->context, '', self::UNTRACKED));
        self::assertSame([], $stock->levels($this->context, '', self::UNTRACKED));
        self::assertSame(0, $this->connection->getTransactionManager()->getLevel());
    }

    /**
     * On the server lanes: no locking read is issued, and while the decrement's
     * transaction is still open a second session can lock the stock row at
     * once (`FOR UPDATE NOWAIT` on PostgreSQL and MySQL 8.0; MySQL 5.7 has no
     * NOWAIT, so there the probe runs with `innodb_lock_wait_timeout = 1`).
     * The query log is what guards A5 (no locking read for an untracked
     * variant). The lock probe is only a regression guard: `ROLLBACK TO
     * SAVEPOINT` releases the row locks taken after the savepoint on
     * PostgreSQL and on InnoDB (measured on MySQL 5.7 and 8.0), so a locking
     * read undone inside the decrement's own scope would not be seen here; it
     * catches a lock still held by the open transaction.
     */
    public function testUntrackedDecrementHoldsNoRowLock(): void
    {
        $tenant = 'untrkdectn01';
        $server = $this->migratedConnection($this->laneConfig());
        $context = $this->laneContext($server);
        $other = new Connection($this->laneConfig());
        $this->purgeStockTenant($server, $tenant);

        try {
            $stock = new StockRepository(null, new StockLocationResolver(new StockLocationRepository()));
            $stock->ensureRow($context, $tenant, self::UNTRACKED, false);
            $server->getPDO()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [QueryLoggingPdoStatement::class]);
            QueryLoggingPdoStatement::$queries = [];

            $manager = $server->getTransactionManager();
            $manager->begin();
            try {
                self::assertFalse($stock->decrement($context, $tenant, self::UNTRACKED, 1));
                $locking = array_values(array_filter(
                    QueryLoggingPdoStatement::$queries,
                    static fn (string $sql): bool => stripos($sql, 'FOR UPDATE') !== false
                        || stripos($sql, 'FOR SHARE') !== false
                        || stripos($sql, 'LOCK IN SHARE MODE') !== false
                ));
                self::assertSame([], $locking, 'no locking read for an untracked variant');

                // The first transaction is still open: another session can lock the row at once.
                self::assertTrue(
                    $this->lockRowWithoutWaiting($other, $tenant, self::UNTRACKED),
                    'a second session locks the untracked stock row while the decrement\'s transaction is open'
                );
            } finally {
                $manager->rollback();
            }
        } finally {
            $server->getPDO()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
            $this->purgeStockTenant($server, $tenant);
        }
    }

    /**
     * Engine fact the stock write scope relies on for concurrency (and the
     * reason A5 is not RED on a server lane): a locking read made by work that
     * {@see StockWriteScope::run()} then undoes (abort, refusal) is released by
     * the savepoint rollback, while the caller's transaction stays open. So a
     * refused claim inside a checkout does not keep its rows locked until the
     * checkout commits. Measured on PostgreSQL, MySQL 5.7.44 and 8.0.44.
     */
    public function testAnUndoneScopeReleasesTheRowLockItsWorkTook(): void
    {
        $tenant = 'untrkdectn02';
        $server = $this->migratedConnection($this->laneConfig());
        $context = $this->laneContext($server);
        $other = new Connection($this->laneConfig());
        $this->purgeStockTenant($server, $tenant);

        try {
            $stock = new StockRepository(null, new StockLocationResolver(new StockLocationRepository()));
            $stock->ensureRow($context, $tenant, self::UNTRACKED, false);

            $manager = $server->getTransactionManager();
            $manager->begin();
            try {
                $undone = StockWriteScope::run($context, static function () use ($server, $tenant): bool {
                    $server->getPDO()->prepare(
                        'SELECT quantity FROM commerce_stock WHERE tenant_uuid = ? AND variant_uuid = ? FOR UPDATE'
                    )->execute([$tenant, self::UNTRACKED]);

                    StockWriteScope::abort(true);
                });
                self::assertTrue($undone);
                self::assertSame(1, $manager->getLevel(), 'the caller\'s transaction is still open');

                self::assertTrue(
                    $this->lockRowWithoutWaiting($other, $tenant, self::UNTRACKED),
                    'the undone scope released the row lock its work took'
                );
            } finally {
                $manager->rollback();
            }
        } finally {
            $this->purgeStockTenant($server, $tenant);
        }
    }

    /**
     * Tries to lock the stock row from `$other` without waiting for another
     * session's lock: true when locked, false when it is held elsewhere.
     */
    private function lockRowWithoutWaiting(Connection $other, string $tenant, string $variant): bool
    {
        $pdo = $other->getPDO();
        $sql = 'SELECT quantity FROM commerce_stock WHERE tenant_uuid = ? AND variant_uuid = ? FOR UPDATE';
        if (ServerLane::isMysql57($other)) {
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        } else {
            $sql .= ' NOWAIT';
        }

        $pdo->beginTransaction();
        try {
            $probe = $pdo->prepare($sql);
            $probe->execute([$tenant, $variant]);

            return count($probe->fetchAll()) === 1;
        } catch (\PDOException $e) {
            // 55P03 (pgsql NOWAIT), 3572 (MySQL 8.0 NOWAIT), 1205 (MySQL lock wait timeout).
            if (in_array((string) ($e->errorInfo[1] ?? ''), ['3572', '1205'], true) || $e->getCode() === '55P03') {
                return false;
            }

            throw $e;
        } finally {
            $pdo->rollBack();
        }
    }
}
