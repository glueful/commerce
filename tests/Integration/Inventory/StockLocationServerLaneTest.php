<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\QueryLoggingPdoStatement;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Commerce\Tests\Support\ServerRaceLane;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;

/**
 * Engine-specific facts of the stock-location locking, proven on the server
 * lane (PostgreSQL READ COMMITTED, MySQL 5.7 / 8.0 REPEATABLE READ) with two
 * sessions in one process:
 * - the shared-lock clause each engine is sent, and that it is a real shared
 *   row lock (A10);
 * - adoption under a transaction snapshot that predates a committed
 *   makeDefault (spec §7.3 step 4, M5);
 * - `null`-location receipts and claims under such a snapshot (A16, R20).
 */
final class StockLocationServerLaneTest extends CommerceTestCase
{
    use ServerRaceLane;

    private const A = 'slsvvariantA';

    private Connection $server;
    private ApplicationContext $serverContext;
    private StockLocationResolver $resolver;
    private StockLocationService $locationService;
    private StockRepository $stock;

    /**
     * A10: a receipt at an explicit location and adoption's default read send
     * the engine's shared-lock clause (` LOCK IN SHARE MODE` on MySQL 5.7 and
     * 8.0, ` FOR SHARE` on PostgreSQL), and the lock is a real shared row lock
     * held to commit: while the receipt's transaction is open another session
     * can share-lock both rows at once but cannot lock them exclusively.
     */
    public function testReceiptAndAdoptionSendTheEnginesShareLockAndHoldIt(): void
    {
        $tenant = 'slsvsharelck';
        $this->bootLane($tenant);
        $other = new Connection($this->laneConfig());

        try {
            $this->seedLegacyStock($tenant, self::A, 4);
            $main = $this->resolver->defaultFor($this->serverContext, $tenant);
            $wh1 = $this->createLocation('WH1');

            $this->server->getPDO()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [QueryLoggingPdoStatement::class]);
            QueryLoggingPdoStatement::$queries = [];

            $manager = $this->server->getTransactionManager();
            $manager->begin();
            try {
                // Receipt at WH1 of an unadopted variant: share-locks WH1, then adopts at MAIN.
                $this->stock->increment($this->serverContext, $tenant, self::A, 1, $wh1);

                $clause = ServerLane::driver() === 'mysql' ? ' LOCK IN SHARE MODE' : ' FOR SHARE';
                $locationReads = array_values(array_filter(
                    QueryLoggingPdoStatement::$queries,
                    static fn (string $sql): bool => str_starts_with($sql, 'SELECT * FROM commerce_stock_locations')
                ));
                self::assertSame(
                    [
                        'SELECT * FROM commerce_stock_locations WHERE tenant_uuid = ? AND uuid = ?' . $clause,
                        'SELECT * FROM commerce_stock_locations WHERE tenant_uuid = ? AND default_marker = ?' . $clause,
                    ],
                    $locationReads,
                    'the receipt share-locks WH1, adoption share-locks the default; no plain location read'
                );

                foreach ([$wh1, $main] as $location) {
                    self::assertTrue(
                        $this->tryLockLocation($other, $tenant, $location, exclusive: false),
                        'another session can share-lock the row at once'
                    );
                    self::assertFalse(
                        $this->tryLockLocation($other, $tenant, $location, exclusive: true),
                        'no other session can lock the row exclusively while the receipt is open'
                    );
                }
                $manager->commit();
            } catch (\Throwable $e) {
                $manager->rollback();
                throw $e;
            }

            self::assertTrue(
                $this->tryLockLocation($other, $tenant, $wh1, exclusive: true),
                'the commit released the shared lock'
            );
            $expected = [$main => 4, $wh1 => 1];
            ksort($expected);
            self::assertSame($expected, $this->levelsOf($tenant, self::A));
        } finally {
            $this->server->getPDO()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
            $this->purgeStockTenant($this->server, $tenant);
        }
    }

    /**
     * Spec §7.3 step 4 under REPEATABLE READ. The transaction's snapshot is
     * taken (a plain read sees MAIN as the default), then another session's
     * makeDefault(WH1) commits. On MySQL the transaction's plain reads still
     * see MAIN; on PostgreSQL (READ COMMITTED) every statement sees WH1.
     * Adoption's shared-lock read is a current read, so the opening balance is
     * never placed at MAIN, the default that was already replaced.
     *
     * The receipt is at an explicit location (WH2), so only adoption reads the
     * default. Nothing is replayed on any engine: no write resolves the default
     * by a plain read, so a stale snapshot is harmless here (L10: asserted).
     */
    public function testAdoptionPlacesTheOpeningBalanceAtTheCurrentDefaultUnderAStaleSnapshot(): void
    {
        $tenant = 'slsvstaleadp';
        $this->bootLane($tenant);

        try {
            $this->seedLegacyStock($tenant, self::A, 6);
            $main = $this->resolver->defaultFor($this->serverContext, $tenant);
            $wh1 = $this->createLocation('WH1');
            $wh2 = $this->createLocation('WH2');

            $attempts = 0;
            $sawStaleDefault = null;
            $this->server->transaction(function () use ($tenant, $wh1, $wh2, &$attempts, &$sawStaleDefault): void {
                $attempts++;
                if ($attempts === 1) {
                    $sawStaleDefault = $this->makeDefaultAfterTakingASnapshot($tenant, $wh1);
                }

                $this->stock->increment($this->serverContext, $tenant, self::A, 1, $wh2);
            });

            self::assertSame(
                ServerLane::driver() === 'mysql' ? $main : $wh1,
                $sawStaleDefault,
                'a plain read inside the transaction: REPEATABLE READ keeps the snapshot, READ COMMITTED does not'
            );
            self::assertSame(1, $attempts, 'one attempt on every engine: nothing to replay');
            $expected = [$wh1 => 6, $wh2 => 1];
            ksort($expected);
            self::assertSame(
                $expected,
                $this->levelsOf($tenant, self::A),
                'the opening balance went to the current default WH1, never to the replaced MAIN'
            );
            self::assertSame(7, $this->stock->quantity($this->serverContext, $tenant, self::A));
        } finally {
            $this->purgeStockTenant($this->server, $tenant);
        }
    }

    /**
     * The same stale snapshot, with a write whose location is `null` (the
     * default): a sale of an unadopted variant. Adoption puts the opening
     * balance at the CURRENT default (WH1, a current read). A plain read of
     * the default would, on MySQL REPEATABLE READ, return the snapshot's MAIN,
     * where nothing is, and the sale would fail although the tenant holds 5
     * units at its default. The sale therefore claims at the location adoption
     * returned, not at a second, plain resolution: one attempt, every engine.
     */
    public function testNullLocationWriteUnderAStaleSnapshotLandsWhereAdoptionPutTheBalance(): void
    {
        $tenant = 'slsvstalenul';
        $this->bootLane($tenant);

        try {
            $this->seedLegacyStock($tenant, self::A, 5);
            $wh1 = $this->createLocation('WH1');

            $attempts = 0;
            $sold = $this->server->transaction(function () use ($tenant, $wh1, &$attempts): bool {
                $attempts++;
                if ($attempts === 1) {
                    $this->makeDefaultAfterTakingASnapshot($tenant, $wh1);
                }

                return $this->stock->decrement($this->serverContext, $tenant, self::A, 2);
            });

            self::assertTrue($sold, 'the sale is claimed from the default that holds the stock');
            self::assertSame(1, $attempts, 'claimed where adoption put the balance; nothing replayed');
            self::assertSame([$wh1 => 3], $this->levelsOf($tenant, self::A));
            self::assertSame(3, $this->stock->quantity($this->serverContext, $tenant, self::A));
        } finally {
            $this->purgeStockTenant($this->server, $tenant);
        }
    }

    /**
     * A16 (R20) on a levelled variant: a receipt with no location under a
     * snapshot that predates a committed makeDefault(WH1) lands at the NEW
     * default. The default is read with the shared lock, a current read, so
     * MySQL REPEATABLE READ cannot hand it the snapshot's MAIN (before R20 it
     * did, on 5.7 and 8.0). PostgreSQL READ COMMITTED reads fresh either way.
     * Covers increment, a positive adjustment and a restock falling back to the
     * default (its line location archived).
     *
     * @dataProvider nullLocationReceipts
     */
    public function testNullLocationReceiptUnderAStaleSnapshotLandsAtTheNewDefault(string $receipt): void
    {
        $tenant = 'slsvstalercp';
        $this->bootLane($tenant);

        try {
            $this->stock->ensureRow($this->serverContext, $tenant, self::A, true);
            $this->stock->increment($this->serverContext, $tenant, self::A, 3);
            $main = $this->resolver->defaultFor($this->serverContext, $tenant);
            $wh1 = $this->createLocation('WH1');
            $wh2 = $this->createLocation('WH2');
            $this->locationService->archive($this->serverContext, $wh2);
            $inventory = new InventoryService(
                $this->stock,
                $this->tenantResolver($tenant),
                locations: $this->resolver,
                transfers: new StockTransferRepository(),
            );

            $attempts = 0;
            $this->server->transaction(function () use ($tenant, $wh1, $wh2, $receipt, $inventory, &$attempts): void {
                $attempts++;
                $this->makeDefaultAfterTakingASnapshot($tenant, $wh1);

                match ($receipt) {
                    'increment' => $this->stock->increment($this->serverContext, $tenant, self::A, 2),
                    'adjust' => $inventory->adjustAt($this->serverContext, self::A, 2),
                    'restock' => $this->stock->restock(
                        $this->serverContext,
                        $tenant,
                        self::A,
                        2,
                        $wh2,
                        'cancel',
                        'ref'
                    ),
                };
            });

            self::assertSame(1, $attempts);
            $expected = [$main => 3, $wh1 => 2];
            ksort($expected);
            self::assertSame($expected, $this->levelsOf($tenant, self::A), 'the receipt landed at the new default WH1');
            self::assertSame(5, $this->stock->quantity($this->serverContext, $tenant, self::A));
        } finally {
            $this->purgeStockTenant($this->server, $tenant);
        }
    }

    /** @return array<string,array{string}> */
    public static function nullLocationReceipts(): array
    {
        return ['increment' => ['increment'], 'adjust' => ['adjust'], 'restock fallback' => ['restock']];
    }

    /**
     * A16 (extended): a `null`-location CLAIM of a levelled variant keeps the
     * plain read. On MySQL REPEATABLE READ, under a snapshot that predates a
     * committed makeDefault(WH1), it sells from the previous default MAIN (a
     * legitimate serialization of the sale before the default change, R6); on
     * PostgreSQL READ COMMITTED it reads WH1, which holds nothing, and is short.
     * Pinned so the documented engine difference cannot change unnoticed.
     */
    public function testNullLocationClaimOfALevelledVariantKeepsThePlainRead(): void
    {
        $tenant = 'slsvstaleclm';
        $this->bootLane($tenant);

        try {
            $this->stock->ensureRow($this->serverContext, $tenant, self::A, true);
            $this->stock->increment($this->serverContext, $tenant, self::A, 3);
            $main = $this->resolver->defaultFor($this->serverContext, $tenant);
            $wh1 = $this->createLocation('WH1');

            $sold = $this->server->transaction(function () use ($tenant, $wh1): bool {
                $this->makeDefaultAfterTakingASnapshot($tenant, $wh1);

                return $this->stock->decrement($this->serverContext, $tenant, self::A, 1);
            });

            if (ServerLane::driver() === 'mysql') {
                self::assertTrue($sold, 'sold from the snapshot\'s default');
                self::assertSame([$main => 2], $this->levelsOf($tenant, self::A));
            } else {
                self::assertFalse($sold, 'READ COMMITTED reads the new default, which holds nothing');
                self::assertSame([$main => 3], $this->levelsOf($tenant, self::A));
            }
        } finally {
            $this->purgeStockTenant($this->server, $tenant);
        }
    }

    /**
     * A20 on the server engines: a real code collision (the unique index fires,
     * the insert/update is undone at its inner savepoint, a share-locked re-read
     * finds the holder) is still "Code is already in use.", and the transaction
     * stays usable (PostgreSQL aborts a transaction on a failed statement).
     */
    public function testCodeCollisionIsConfirmedAndRefusedOnTheServer(): void
    {
        $tenant = 'slsvcodecoll';
        $this->bootLane($tenant);

        try {
            $this->resolver->defaultFor($this->serverContext, $tenant);
            $this->createLocation('HUB');
            $depot = $this->createLocation('DEPOT');

            foreach (
                [
                    fn () => $this->locationService->create($this->serverContext, ['name' => 'X', 'code' => 'HUB']),
                    fn () => $this->locationService->update($this->serverContext, $depot, 0, ['code' => 'HUB']),
                ] as $collide
            ) {
                try {
                    $collide();
                    self::fail('Expected the code collision.');
                } catch (\Glueful\Validation\ValidationException $e) {
                    self::assertSame(['code' => ['Code is already in use.']], $e->errors());
                }
            }
            self::assertSame(
                3,
                $this->server->table('commerce_stock_locations')->where('tenant_uuid', '=', $tenant)->count()
            );
        } finally {
            $this->purgeStockTenant($this->server, $tenant);
        }
    }

    // --- plumbing ------------------------------------------------------------

    private function bootLane(string $tenant): void
    {
        $this->server = $this->migratedConnection($this->laneConfig());
        $this->serverContext = $this->laneContext($this->server);

        $repository = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($repository);
        $this->locationService = new StockLocationService($repository, $this->resolver, $this->tenantResolver($tenant));
        $this->stock = new StockRepository(null, $this->resolver);

        $this->purgeStockTenant($this->server, $tenant);
    }

    private function tenantResolver(string $tenant): CurrentTenantResolver
    {
        return new class ($tenant) implements CurrentTenantResolver {
            public function __construct(private string $tenant)
            {
            }

            public function tenantUuid(ApplicationContext $context): string
            {
                return $this->tenant;
            }
        };
    }

    /**
     * Inside the caller's open transaction: takes the snapshot with a plain
     * read of the default, lets ANOTHER session make `$location` the default
     * (committed), and returns what a plain read in this transaction now sees.
     */
    private function makeDefaultAfterTakingASnapshot(string $tenant, string $location): ?string
    {
        $repository = new StockLocationRepository();
        self::assertNotNull($repository->findDefault($this->serverContext, $tenant), 'snapshot taken');

        $other = new Connection($this->laneConfig());
        $otherContext = $this->laneContext($other);
        $otherResolver = new StockLocationResolver($repository);
        (new StockLocationService($repository, $otherResolver, $this->tenantResolver($tenant)))
            ->makeDefault($otherContext, $location);

        return $repository->findDefault($this->serverContext, $tenant)['uuid'] ?? null;
    }

    /**
     * Legacy (pre-levels) stock: a tracked total with no level rows, the only
     * state in which a write adopts.
     */
    private function seedLegacyStock(string $tenant, string $variant, int $quantity): void
    {
        $this->stock->ensureRow($this->serverContext, $tenant, $variant, true);
        $this->stock->increment($this->serverContext, $tenant, $variant, $quantity);
        $this->server->table('commerce_stock_levels')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', $variant)
            ->delete();
    }

    private function createLocation(string $code): string
    {
        $created = $this->locationService->create($this->serverContext, ['name' => $code, 'code' => $code]);

        return (string) $created['uuid'];
    }

    /** @return array<string,int> location_uuid => quantity */
    private function levelsOf(string $tenant, string $variant): array
    {
        $levels = [];
        foreach (
            $this->server->table('commerce_stock_levels')
                ->where('tenant_uuid', '=', $tenant)
                ->where('variant_uuid', '=', $variant)
                ->get() as $row
        ) {
            $levels[(string) $row['location_uuid']] = (int) $row['quantity'];
        }
        ksort($levels);

        return $levels;
    }

    /**
     * Tries to lock a location row from `$other` without waiting on another
     * session: `NOWAIT` where the engine has it, otherwise a 1 second lock
     * wait. True when locked, false when held elsewhere.
     */
    private function tryLockLocation(Connection $other, string $tenant, string $location, bool $exclusive): bool
    {
        $pdo = $other->getPDO();
        if ($other->getDriverName() === 'pgsql') {
            $clause = $exclusive ? ' FOR UPDATE NOWAIT' : ' FOR SHARE NOWAIT';
        } elseif ($exclusive && !ServerLane::isMysql57($other)) {
            $clause = ' FOR UPDATE NOWAIT';
        } else {
            // MySQL 5.7 has no NOWAIT, and 8.0 takes none after LOCK IN SHARE MODE.
            $clause = $exclusive ? ' FOR UPDATE' : ' LOCK IN SHARE MODE';
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        }

        $pdo->beginTransaction();
        try {
            $probe = $pdo->prepare(
                "SELECT uuid FROM commerce_stock_locations WHERE tenant_uuid = ? AND uuid = ?{$clause}"
            );
            $probe->execute([$tenant, $location]);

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
