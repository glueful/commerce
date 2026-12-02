<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\QueryLoggingPdoStatement;
use Glueful\Extensions\Commerce\Tests\Support\ServerRaceLane;

/**
 * A5: a decrement of an untracked variant decides "not claimable" from a
 * plain read and takes no row lock. On MySQL a `FOR UPDATE` taken inside the
 * decrement's savepoint would outlive the savepoint rollback and stay held
 * until the caller's transaction ends.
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
     * The second half is the MySQL-specific proof: InnoDB keeps a row lock
     * taken inside a savepoint after `ROLLBACK TO SAVEPOINT`, so a locking read
     * inside the decrement's scope would still be held here.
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
     * Tries to lock the stock row from `$other` without waiting for another
     * session's lock: true when locked, false when it is held elsewhere.
     */
    private function lockRowWithoutWaiting(Connection $other, string $tenant, string $variant): bool
    {
        $pdo = $other->getPDO();
        $sql = 'SELECT quantity FROM commerce_stock WHERE tenant_uuid = ? AND variant_uuid = ? FOR UPDATE';
        $mysql57 = $other->getDriverName() === 'mysql'
            && version_compare((string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), '8.0.1', '<');
        if ($mysql57) {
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
