<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Events\EventDispatcher;
use Glueful\Events\EventService;
use Glueful\Events\ListenerProvider;
use Glueful\Extensions\Commerce\Catalog\StorefrontCatalogChangeDispatcher;
use Glueful\Extensions\Commerce\Events\StorefrontCatalogChanged;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Validation\ValidationException;
use Psr\Log\AbstractLogger;

/**
 * Per-location stock levels in {@see StockRepository} (stock locations spec
 * §7.1-§7.3): level/total guarding, the drift contract, lazy adoption and the
 * location-aware {@see InventoryService::adjustAt()}.
 */
final class StockLocationLevelsTest extends CommerceTestCase
{
    private const VARIANT = 'lvlvariant01';

    private StockLocationResolver $resolver;
    private StockLocationService $locations;
    private StockRepository $stock;
    private InventoryService $inventory;

    /** @var AbstractLogger&object{records: list<array{level: mixed, message: string, context: array<string,mixed>}>} */
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $repository = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($repository);
        $this->locations = new StockLocationService($repository, $this->resolver, new SentinelTenantResolver());
        $this->logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<string,mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $this->stock = new StockRepository(null, $this->resolver, $this->logger);
        $this->inventory = new InventoryService($this->stock, new SentinelTenantResolver(), locations: $this->resolver);
    }

    public function testEnsureRowSeedsDefaultLevelForTrackedOnly(): void
    {
        $this->stock->ensureRow($this->context, '', self::VARIANT, true);
        $this->stock->ensureRow($this->context, '', self::VARIANT, true);
        $this->stock->ensureRow($this->context, '', 'lvluntracked', false);

        self::assertSame(
            [['location_uuid' => $this->main(), 'quantity' => 0]],
            $this->stock->levels($this->context, '', self::VARIANT)
        );
        self::assertSame([], $this->stock->levels($this->context, '', 'lvluntracked'));
        self::assertSame(1, $this->levelRowCount(self::VARIANT));
        self::assertSame(0, $this->levelRowCount('lvluntracked'));
    }

    public function testEnsureRowDoesNotLevelAPreExistingUnlevelledRow(): void
    {
        // A row written before this release: a re-run of ensureRow must leave it to
        // adoption, never seed an empty level that would hide its opening balance.
        $this->insertRawStock(self::VARIANT, 4);

        $this->stock->ensureRow($this->context, '', self::VARIANT, true);

        self::assertSame(0, $this->levelRowCount(self::VARIANT));
        self::assertTrue($this->stock->decrement($this->context, '', self::VARIANT, 1));
        self::assertSame(
            [['location_uuid' => $this->main(), 'quantity' => 3]],
            $this->stock->levels($this->context, '', self::VARIANT)
        );
    }

    public function testDecrementAtLocationGuardsTheLocationNotJustTheTotal(): void
    {
        $this->seedTracked(5);
        $wh1 = $this->createLocation('WH1');

        self::assertFalse($this->stock->decrement($this->context, '', self::VARIANT, 1, $wh1));

        self::assertSame(5, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame(5, $this->stock->quantity($this->context, '', self::VARIANT, $this->main()));
        self::assertSame(0, $this->stock->quantity($this->context, '', self::VARIANT, $wh1));
        self::assertSame(1, $this->levelRowCount(self::VARIANT), 'a refused decrement creates no level row');
        self::assertSame([], $this->logger->records);
    }

    public function testIncrementAtNewLocationCreatesLevelAndRaisesTotal(): void
    {
        $this->stock->ensureRow($this->context, '', self::VARIANT, true);
        $wh1 = $this->createLocation('WH1');

        $this->stock->increment($this->context, '', self::VARIANT, 3, $wh1);

        self::assertSame(
            [
                ['location_uuid' => $this->main(), 'quantity' => 0],
                ['location_uuid' => $wh1, 'quantity' => 3],
            ],
            $this->stock->levels($this->context, '', self::VARIANT)
        );
        self::assertSame(3, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame(3, $this->stock->quantity($this->context, '', self::VARIANT, $wh1));

        self::assertTrue($this->stock->incrementChecked($this->context, '', self::VARIANT, 2, $wh1));
        self::assertTrue($this->stock->decrement($this->context, '', self::VARIANT, 4, $wh1));
        self::assertSame(1, $this->stock->quantity($this->context, '', self::VARIANT, $wh1));
        self::assertSame(1, $this->stock->quantity($this->context, '', self::VARIANT));
    }

    /**
     * C5: the total row vanishes, or loses tracking, after add() read it but
     * before its total update: that update touches 0 rows and the level write
     * already made is undone (abort), so a level never runs ahead of its total.
     * A SQLite trigger plays the concurrent writer: it fires on the level update
     * and changes the stock row in the same statement, inside the scope, so the
     * abort's savepoint rollback undoes it too.
     *
     * @dataProvider vanishingTotalRows
     */
    public function testReceiptWhoseTotalRowChangedUnderItIsUndone(string $change, bool $checked): void
    {
        $this->stock->ensureRow($this->context, '', self::VARIANT, true);
        $this->stock->increment($this->context, '', self::VARIANT, 5);
        $main = $this->main();
        $this->connection->getPDO()->exec(
            'CREATE TRIGGER lvl_total_row_changes AFTER UPDATE ON commerce_stock_levels BEGIN '
                . $change . " WHERE variant_uuid = '" . self::VARIANT . "'; END"
        );

        try {
            if ($checked) {
                self::assertFalse($this->stock->incrementChecked($this->context, '', self::VARIANT, 2, $main));
            } else {
                $this->stock->increment($this->context, '', self::VARIANT, 2, $main);
            }
        } finally {
            $this->connection->getPDO()->exec('DROP TRIGGER lvl_total_row_changes');
        }

        self::assertSame(
            [['location_uuid' => $main, 'quantity' => 5]],
            $this->stock->levels($this->context, '', self::VARIANT),
            'the level write was undone with the failed total update'
        );
        self::assertSame(5, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertTrue(
            $this->stock->isTracked($this->context, '', self::VARIANT),
            'the trigger\'s change was undone too'
        );
        self::assertSame(0, $this->connection->getTransactionManager()->getLevel());
    }

    /** @return array<string,array{string,bool}> */
    public static function vanishingTotalRows(): array
    {
        return [
            'incrementChecked, tracking lost' => ['UPDATE commerce_stock SET tracked = 0', true],
            'increment, row deleted' => ['DELETE FROM commerce_stock', false],
        ];
    }

    public function testNullLocationKeepsSingleLocationBehaviour(): void
    {
        // StockTest::testConditionalDecrementIsOversellSafe through a null location.
        $this->stock->ensureRow($this->context, '', self::VARIANT, true);
        $this->stock->increment($this->context, '', self::VARIANT, 1);
        self::assertTrue($this->stock->decrement($this->context, '', self::VARIANT, 1));
        self::assertFalse($this->stock->decrement($this->context, '', self::VARIANT, 1));
        self::assertSame(0, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertTrue($this->stock->incrementChecked($this->context, '', self::VARIANT, 2));
        self::assertSame(2, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame(
            [['location_uuid' => $this->main(), 'quantity' => 2]],
            $this->stock->levels($this->context, '', self::VARIANT)
        );

        // Untracked: decrement / incrementChecked refuse, increment still raises the
        // total exactly as before, and no level row ever appears.
        $this->stock->ensureRow($this->context, '', 'lvluntracked', false);
        self::assertFalse($this->stock->decrement($this->context, '', 'lvluntracked', 1));
        self::assertFalse($this->stock->incrementChecked($this->context, '', 'lvluntracked', 1));
        $this->stock->increment($this->context, '', 'lvluntracked', 4);
        self::assertSame(4, $this->stock->quantity($this->context, '', 'lvluntracked'));
        self::assertSame(0, $this->levelRowCount('lvluntracked'));

        // Missing row: increment is a no-op, the checked writes refuse.
        $this->stock->increment($this->context, '', 'lvlnosuchrow', 1);
        self::assertFalse($this->stock->incrementChecked($this->context, '', 'lvlnosuchrow', 1));
        self::assertFalse($this->stock->decrement($this->context, '', 'lvlnosuchrow', 1));
        self::assertSame(0, $this->stock->quantity($this->context, '', 'lvlnosuchrow'));
        self::assertSame(0, $this->connection->table('commerce_stock')
            ->where('variant_uuid', '=', 'lvlnosuchrow')
            ->count());
        self::assertSame(0, $this->levelRowCount('lvlnosuchrow'));

        // Same ledger, adjustment and refusal semantics through InventoryService::adjust().
        self::assertSame(7, $this->inventory->adjust($this->context, self::VARIANT, 5, 'received'));
        $this->expectException(ValidationException::class);
        $this->inventory->adjust($this->context, self::VARIANT, -8);
    }

    public function testDriftPassesSilentlyWhenBothChecksPass(): void
    {
        $this->seedTracked(5);
        $this->setTotalDirectly(10);

        self::assertTrue($this->stock->decrement($this->context, '', self::VARIANT, 1, $this->main()));

        self::assertSame(9, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame(4, $this->stock->quantity($this->context, '', self::VARIANT, $this->main()));
        self::assertSame([], $this->logger->records);
    }

    public function testDriftRefusesAndWarnsWhenTotalShortButLocationCovers(): void
    {
        $this->seedTracked(100);
        $this->setTotalDirectly(2);

        self::assertFalse($this->stock->decrement($this->context, '', self::VARIANT, 3));

        self::assertSame(100, $this->stock->quantity($this->context, '', self::VARIANT, $this->main()));
        self::assertSame(2, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame('commerce.stock.drift', $this->logger->records[0]['message']);
        self::assertSame(
            ['tenant_uuid' => '', 'variant_uuid' => self::VARIANT, 'location_uuid' => $this->main()],
            $this->logger->records[0]['context']
        );
    }

    public function testLocationShortRefusesWithoutWarning(): void
    {
        $this->seedTracked(2);

        self::assertFalse($this->stock->decrement($this->context, '', self::VARIANT, 3));

        self::assertSame(2, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame(2, $this->stock->quantity($this->context, '', self::VARIANT, $this->main()));
        self::assertSame([], $this->logger->records);
    }

    public function testClaimableAtReportsTheTotalForAnUnadoptedVariantAtTheDefault(): void
    {
        $this->insertRawStock(self::VARIANT, 6);

        self::assertSame(6, $this->stock->claimableAt($this->context, '', self::VARIANT, $this->main()));
        self::assertSame(0, $this->levelRowCount(self::VARIANT), 'a read never adopts');
    }

    public function testClaimableAtIsZeroForAnUnadoptedVariantElsewhere(): void
    {
        $this->insertRawStock(self::VARIANT, 6);
        $wh1 = $this->createLocation('WH1');

        self::assertSame(0, $this->stock->claimableAt($this->context, '', self::VARIANT, $wh1));
    }

    public function testClaimableAtIsBoundedByTheTotalWhenTheLevelHasDrifted(): void
    {
        $this->seedTracked(100);
        $this->setTotalDirectly(2);
        $wh1 = $this->createLocation('WH1');

        self::assertSame(2, $this->stock->claimableAt($this->context, '', self::VARIANT, $this->main()));
        self::assertSame(0, $this->stock->claimableAt($this->context, '', self::VARIANT, $wh1));

        $this->setTotalDirectly(500);
        self::assertSame(100, $this->stock->claimableAt($this->context, '', self::VARIANT, $this->main()));
    }

    public function testAdoptionCreatesOneDefaultLevelForUnlevelledStock(): void
    {
        $this->seedTracked(6);
        $this->connection->table('commerce_stock_levels')->where('variant_uuid', '=', self::VARIANT)->delete();

        self::assertTrue($this->stock->decrement($this->context, '', self::VARIANT, 1));

        self::assertSame(
            [['location_uuid' => $this->main(), 'quantity' => 5]],
            $this->stock->levels($this->context, '', self::VARIANT)
        );
        self::assertSame(5, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame(1, $this->levelRowCount(self::VARIANT));
    }

    public function testAdoptionCreatesTheDefaultLocationWhenTheTenantHasNone(): void
    {
        $this->insertRawStock(self::VARIANT, 6);
        self::assertSame(0, $this->connection->table('commerce_stock_locations')->count());
        $wh1Free = 'lvlnotalocn';

        // Increment at an unknown location fails before anything is written ...
        try {
            $this->stock->increment($this->context, '', self::VARIANT, 1, $wh1Free);
            self::fail('An unknown location must be rejected.');
        } catch (ValidationException $e) {
            // Ruling R12: an unknown location reference is a field error, not a 404.
            self::assertArrayHasKey('location_uuid', $e->errors());
            self::assertSame(0, $this->levelRowCount(self::VARIANT));
        }

        // ... while a null-location increment adopts the opening balance at the lazily
        // created default and then adds to it.
        $this->stock->increment($this->context, '', self::VARIANT, 2);

        self::assertSame(
            [['location_uuid' => $this->main(), 'quantity' => 8]],
            $this->stock->levels($this->context, '', self::VARIANT)
        );
        self::assertSame(8, $this->stock->quantity($this->context, '', self::VARIANT));
    }

    public function testAdoptionBeforeAnIncrementElsewhereKeepsTheOpeningBalanceAtTheDefault(): void
    {
        $this->seedTracked(6);
        $wh1 = $this->createLocation('WH1');
        $this->connection->table('commerce_stock_levels')->where('variant_uuid', '=', self::VARIANT)->delete();

        $this->stock->increment($this->context, '', self::VARIANT, 2, $wh1);

        self::assertSame(
            [
                ['location_uuid' => $this->main(), 'quantity' => 6],
                ['location_uuid' => $wh1, 'quantity' => 2],
            ],
            $this->stock->levels($this->context, '', self::VARIANT)
        );
        self::assertSame(8, $this->stock->quantity($this->context, '', self::VARIANT));
    }

    public function testIncrementRejectsAnArchivedLocation(): void
    {
        $this->seedTracked(1);
        $wh2 = $this->createLocation('WH2');
        $this->locations->archive($this->context, $wh2);

        foreach (['increment', 'incrementChecked'] as $method) {
            try {
                $this->stock->{$method}($this->context, '', self::VARIANT, 1, $wh2);
                self::fail("{$method} must reject an archived location.");
            } catch (ValidationException $e) {
                self::assertArrayHasKey('location_uuid', $e->errors());
            }
        }

        self::assertSame(1, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame(0, $this->stock->quantity($this->context, '', self::VARIANT, $wh2));
    }

    public function testAdjustNegativeAtLocationWithNoRowIs422(): void
    {
        $this->seedTracked(5);
        $wh1 = $this->createLocation('WH1');

        try {
            $this->inventory->adjust($this->context, self::VARIANT, -1, 'adjustment', null, $wh1);
            self::fail('A negative adjustment at a location without stock must be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('quantity', $e->errors());
        }

        self::assertSame(1, $this->levelRowCount(self::VARIANT), 'no level row created at WH1');
        self::assertSame(5, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame(0, $this->connection->table('commerce_stock_movements')
            ->where('location_uuid', '=', $wh1)
            ->count());
    }

    public function testRecordMovementStampsLocation(): void
    {
        $wh1 = $this->createLocation('WH1');

        $this->stock->recordMovement($this->context, '', self::VARIANT, 2, 'restock', 'lvlrefdflt01');
        $this->stock->recordMovement($this->context, '', self::VARIANT, -1, 'sale', 'lvlrefwh1001', $wh1);

        $movements = $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', self::VARIANT)
            ->orderBy('id', 'ASC')
            ->get();
        self::assertCount(2, $movements);
        self::assertSame($this->main(), $movements[0]['location_uuid']);
        self::assertSame('lvlrefdflt01', $movements[0]['reference_uuid']);
        self::assertSame($wh1, $movements[1]['location_uuid']);
        self::assertSame(-1, (int) $movements[1]['delta']);
    }

    public function testAdjustAtReturnsTotalAndLocationQuantity(): void
    {
        $this->stock->ensureRow($this->context, '', self::VARIANT, true);
        $wh1 = $this->createLocation('WH1');

        self::assertSame(
            ['quantity' => 5, 'location_quantity' => 5, 'location_uuid' => $this->main()],
            $this->inventory->adjustAt($this->context, self::VARIANT, 5, 'received')
        );
        self::assertSame(
            ['quantity' => 8, 'location_quantity' => 3, 'location_uuid' => $wh1],
            $this->inventory->adjustAt($this->context, self::VARIANT, 3, 'received', 'lvlref000001', $wh1)
        );
        self::assertSame(
            ['quantity' => 7, 'location_quantity' => 2, 'location_uuid' => $wh1],
            $this->inventory->adjustAt($this->context, self::VARIANT, -1, 'adjustment', null, $wh1)
        );
        self::assertSame(7, $this->inventory->adjust($this->context, self::VARIANT, 0, 'count_correction', null, $wh1));

        $movements = $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', self::VARIANT)
            ->orderBy('id', 'ASC')
            ->get();
        self::assertSame(
            [$this->main(), $wh1, $wh1, $wh1],
            array_map(static fn (array $row): string => (string) $row['location_uuid'], $movements)
        );
    }

    public function testMoveLevelMovesBetweenLocationsWithoutTouchingTheTotal(): void
    {
        $this->seedTracked(5);
        $wh1 = $this->createLocation('WH1');
        $events = $this->captureStockChanged();
        $stock = new StockRepository(new StorefrontCatalogChangeDispatcher(), $this->resolver, $this->logger);

        self::assertTrue($stock->moveLevel($this->context, '', self::VARIANT, 2, $this->main(), $wh1));
        self::assertFalse($stock->moveLevel($this->context, '', self::VARIANT, 4, $this->main(), $wh1));

        self::assertSame(
            [
                ['location_uuid' => $this->main(), 'quantity' => 3],
                ['location_uuid' => $wh1, 'quantity' => 2],
            ],
            $stock->levels($this->context, '', self::VARIANT)
        );
        self::assertSame(5, $stock->quantity($this->context, '', self::VARIANT));
        self::assertSame([], $events->events, 'a level-only move is storefront-silent');

        self::assertTrue($stock->decrement($this->context, '', self::VARIANT, 1, $wh1));
        self::assertCount(1, $events->events);
    }

    public function testLevelsForVariantsBatchesByVariant(): void
    {
        $this->seedTracked(4);
        $this->stock->ensureRow($this->context, '', 'lvlvariant02', true);
        $wh1 = $this->createLocation('WH1');
        $this->stock->increment($this->context, '', 'lvlvariant02', 3, $wh1);

        self::assertSame(
            [
                self::VARIANT => [['location_uuid' => $this->main(), 'quantity' => 4]],
                'lvlvariant02' => [
                    ['location_uuid' => $this->main(), 'quantity' => 0],
                    ['location_uuid' => $wh1, 'quantity' => 3],
                ],
                'lvlnosuchrow' => [],
            ],
            $this->stock->levelsForVariants($this->context, '', [self::VARIANT, 'lvlvariant02', 'lvlnosuchrow'])
        );
        self::assertSame([], $this->stock->levelsForVariants($this->context, '', []));
    }

    public function testLevelsAreTenantScoped(): void
    {
        $this->seedTracked(4);

        self::assertSame([], $this->stock->levels($this->context, 'othertenant1', self::VARIANT));
        self::assertSame(0, $this->stock->quantity($this->context, 'othertenant1', self::VARIANT, $this->main()));
        self::assertFalse($this->stock->decrement($this->context, 'othertenant1', self::VARIANT, 1, $this->main()));
        self::assertSame(4, $this->stock->quantity($this->context, '', self::VARIANT));
    }

    /**
     * The same SQL on the server lanes (PostgreSQL, MySQL): the locking reads (`FOR UPDATE`, including
     * `LIMIT 1 FOR UPDATE` in adoption), the bound boolean `tracked`, the
     * savepoint-guarded inserts and the code ordering, both standalone and
     * inside an already-open transaction.
     */
    public function testServerLaneRunsLevelsAdoptionAndDrift(): void
    {
        $connection = ServerLane::migratedConnection(retry: false);
        $context = ServerLane::context($connection);
        $tenant = 'lvlpgtenant1';
        ServerLane::purgeStockTenant($connection, $tenant);

        try {
            $repository = new StockLocationRepository();
            $resolver = new StockLocationResolver($repository);
            $tenants = new class ($tenant) implements CurrentTenantResolver {
                public function __construct(private string $tenant)
                {
                }

                public function tenantUuid(ApplicationContext $context): string
                {
                    return $this->tenant;
                }
            };
            $service = new StockLocationService($repository, $resolver, $tenants);
            $stock = new StockRepository(null, $resolver, $this->logger);

            $stock->ensureRow($context, $tenant, 'lvlpgvar0001', true);
            $stock->increment($context, $tenant, 'lvlpgvar0001', 5);
            $main = $resolver->defaultFor($context, $tenant);
            $wh1 = (string) $service->create($context, ['name' => 'WH1', 'code' => 'WH1'])['uuid'];

            $connection->getTransactionManager()->begin();
            try {
                self::assertFalse($stock->decrement($context, $tenant, 'lvlpgvar0001', 1, $wh1));
                $stock->increment($context, $tenant, 'lvlpgvar0001', 3, $wh1);
                self::assertTrue($stock->moveLevel($context, $tenant, 'lvlpgvar0001', 2, $main, $wh1));
                self::assertTrue($stock->decrement($context, $tenant, 'lvlpgvar0001', 4, $wh1));
                $connection->getTransactionManager()->commit();
            } catch (\Throwable $e) {
                $connection->getTransactionManager()->rollback();
                throw $e;
            }

            self::assertSame(
                [['location_uuid' => $main, 'quantity' => 3], ['location_uuid' => $wh1, 'quantity' => 1]],
                $stock->levels($context, $tenant, 'lvlpgvar0001')
            );
            self::assertSame(4, $stock->quantity($context, $tenant, 'lvlpgvar0001'));

            // Adoption of a pre-release row, then drift refusal with a warning.
            $connection->table('commerce_stock')->insert([
                'uuid' => 'lvlpgstock02',
                'tenant_uuid' => $tenant,
                'variant_uuid' => 'lvlpgvar0002',
                'quantity' => 6,
                'tracked' => true,
            ]);
            self::assertTrue($stock->decrement($context, $tenant, 'lvlpgvar0002', 1));
            self::assertSame(
                [['location_uuid' => $main, 'quantity' => 5]],
                $stock->levels($context, $tenant, 'lvlpgvar0002')
            );
            $connection->table('commerce_stock')->where('variant_uuid', '=', 'lvlpgvar0002')->update(['quantity' => 1]);
            self::assertFalse($stock->decrement($context, $tenant, 'lvlpgvar0002', 2));
            self::assertSame(5, $stock->quantity($context, $tenant, 'lvlpgvar0002', $main));
            self::assertSame(['commerce.stock.drift'], array_column($this->logger->records, 'message'));
        } finally {
            ServerLane::purgeStockTenant($connection, $tenant);
        }
    }

    // --- fixtures ---------------------------------------------------------

    private function seedTracked(int $quantity): void
    {
        $this->stock->ensureRow($this->context, '', self::VARIANT, true);
        $this->stock->increment($this->context, '', self::VARIANT, $quantity);
    }

    private function main(): string
    {
        return $this->resolver->defaultFor($this->context, '');
    }

    private function createLocation(string $code): string
    {
        return (string) $this->locations->create($this->context, ['name' => $code, 'code' => $code])['uuid'];
    }

    /** Simulates drift: a fixture-style write of the total behind the levels' back. */
    private function setTotalDirectly(int $quantity): void
    {
        $this->connection->table('commerce_stock')
            ->where('variant_uuid', '=', self::VARIANT)
            ->update(['quantity' => $quantity]);
    }

    /** A stock row as written before levels existed. */
    private function insertRawStock(string $variantUuid, int $quantity): void
    {
        $this->connection->table('commerce_stock')->insert([
            'uuid' => 'raw' . substr($variantUuid, -9),
            'tenant_uuid' => '',
            'variant_uuid' => $variantUuid,
            'quantity' => $quantity,
            'tracked' => true,
        ]);
    }

    private function levelRowCount(string $variantUuid): int
    {
        return $this->connection->table('commerce_stock_levels')->where('variant_uuid', '=', $variantUuid)->count();
    }

    /** @return object{events: list<StorefrontCatalogChanged>} */
    private function captureStockChanged(): object
    {
        $capture = new class {
            /** @var list<StorefrontCatalogChanged> */
            public array $events = [];
        };
        $listeners = new ListenerProvider();
        $listeners->addListener(
            StorefrontCatalogChanged::class,
            static function (StorefrontCatalogChanged $event) use ($capture): void {
                if ($event->reason === StorefrontCatalogChanged::REASON_STOCK_CHANGED) {
                    $capture->events[] = $event;
                }
            }
        );
        $this->bindings[EventService::class] = new EventService(new EventDispatcher($listeners), $listeners);

        return $capture;
    }
}
