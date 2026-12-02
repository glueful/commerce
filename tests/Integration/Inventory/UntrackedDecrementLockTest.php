<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\PgsqlRaceLane;
use Glueful\Extensions\Commerce\Tests\Support\QueryLoggingPdoStatement;

/**
 * A5: a decrement of an untracked variant decides "not claimable" from a
 * plain read and takes no row lock. On MySQL a `FOR UPDATE` taken inside the
 * decrement's savepoint would outlive the savepoint rollback and stay held
 * until the caller's transaction ends.
 */
final class UntrackedDecrementLockTest extends CommerceTestCase
{
    use PgsqlRaceLane;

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

    public function testUntrackedDecrementHoldsNoRowLockOnPostgres(): void
    {
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

        $tenant = 'untrkdectn01';
        $pg = $this->migratedConnection($this->pgConfig());
        $context = $this->pgsqlContext($pg);
        $other = new Connection($this->pgConfig());
        $this->purgeStockTenant($pg, $tenant);

        try {
            $stock = new StockRepository(null, new StockLocationResolver(new StockLocationRepository()));
            $stock->ensureRow($context, $tenant, self::UNTRACKED, false);
            $pg->getPDO()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [QueryLoggingPdoStatement::class]);
            QueryLoggingPdoStatement::$queries = [];

            $manager = $pg->getTransactionManager();
            $manager->begin();
            try {
                self::assertFalse($stock->decrement($context, $tenant, self::UNTRACKED, 1));
                $locking = array_values(array_filter(
                    QueryLoggingPdoStatement::$queries,
                    static fn (string $sql): bool => stripos($sql, 'FOR UPDATE') !== false
                        || stripos($sql, 'FOR SHARE') !== false
                ));
                self::assertSame([], $locking, 'no locking read for an untracked variant');

                // The first transaction is still open: another session can lock the row at once.
                $probe = $other->getPDO()->prepare(
                    'SELECT quantity FROM commerce_stock WHERE tenant_uuid = ? AND variant_uuid = ? FOR UPDATE NOWAIT'
                );
                $other->getPDO()->beginTransaction();
                try {
                    self::assertTrue($probe->execute([$tenant, self::UNTRACKED]));
                    self::assertSame(1, count($probe->fetchAll()));
                } finally {
                    $other->getPDO()->rollBack();
                }
            } finally {
                $manager->rollback();
            }
        } finally {
            $pg->getPDO()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
            $this->purgeStockTenant($pg, $tenant);
        }
    }
}
