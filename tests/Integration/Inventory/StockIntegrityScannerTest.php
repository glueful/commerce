<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Catalog\StorefrontCatalogChangeDispatcher;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockIntegrityScanner;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Support\DiagnosticsReport;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Psr\Container\ContainerInterface;

/**
 * Read-only integrity scans for per-location stock (spec §10). Clean state is built through
 * the services; defects are written as raw rows because no service can produce them.
 */
final class StockIntegrityScannerTest extends CommerceTestCase
{
    private const A = 'scanvariantA';
    private const B = 'scanvariantB';

    private StockLocationResolver $resolver;
    private StockLocationService $locations;
    private StockRepository $stock;
    private InventoryService $inventory;
    private StockIntegrityScanner $scanner;

    protected function setUp(): void
    {
        parent::setUp();

        $repository = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($repository);
        $this->locations = new StockLocationService($repository, $this->resolver, new SentinelTenantResolver());
        $this->stock = new StockRepository(new StorefrontCatalogChangeDispatcher(), $this->resolver);
        $this->inventory = new InventoryService(
            $this->stock,
            new SentinelTenantResolver(),
            locations: $this->resolver,
        );
        $this->scanner = new StockIntegrityScanner();
    }

    public function testCleanInstallReportsNothing(): void
    {
        $this->seedTracked(self::A, 10);
        $wh = $this->createLocation('WH1');
        $this->inventory->adjustAt($this->context, self::A, 5, 'adjustment', null, $wh);

        self::assertSame([], $this->scanner->levelDrift($this->context));
        self::assertSame([], $this->scanner->orphanLevels($this->context));
        self::assertSame([], $this->scanner->stockOnArchivedLocations($this->context));
        self::assertSame([], $this->scanner->tenantsWithoutDefault($this->context));
    }

    public function testEmptyDatabaseReportsNothing(): void
    {
        self::assertSame([], $this->scanner->levelDrift($this->context));
        self::assertSame([], $this->scanner->orphanLevels($this->context));
        self::assertSame([], $this->scanner->stockOnArchivedLocations($this->context));
        self::assertSame([], $this->scanner->tenantsWithoutDefault($this->context));
    }

    public function testLevelDriftReportsTotalThatDiffersFromLevelSum(): void
    {
        $this->seedTracked(self::A, 10);
        $this->seedTracked(self::B, 4);
        $this->connection->table('commerce_stock')
            ->where('variant_uuid', '=', self::A)
            ->update(['quantity' => 13]);

        self::assertSame(
            [['tenant_uuid' => '', 'variant_uuid' => self::A, 'total' => 13, 'levels_sum' => 10]],
            $this->scanner->levelDrift($this->context)
        );
    }

    public function testTrackedVariantWithNoLevelRowsIsNotYetAdoptedNotDrift(): void
    {
        $this->connection->table('commerce_stock')->insert([
            'uuid' => 'rawscanstock',
            'tenant_uuid' => '',
            'variant_uuid' => self::A,
            'quantity' => 7,
            'tracked' => true,
        ]);

        self::assertSame([], $this->scanner->levelDrift($this->context));
    }

    public function testUntrackedVariantIsNeverDrift(): void
    {
        $this->stock->ensureRow($this->context, '', self::A, false);
        $this->connection->table('commerce_stock')
            ->where('variant_uuid', '=', self::A)
            ->update(['quantity' => 9]);
        $this->insertLevel('', self::A, $this->resolver->defaultFor($this->context, ''), 1);

        self::assertSame([], $this->scanner->levelDrift($this->context));
    }

    public function testOrphanLevelReportsLevelWithoutMatchingLocationForSameTenant(): void
    {
        $this->seedTracked(self::A, 10);
        $this->insertLevel('', self::A, 'ghostlocat01', 3);
        // A location with the same uuid under ANOTHER tenant does not rescue the level.
        $this->insertLocation('tenantOther1', 'otherlocat01', 'MAIN', 1);
        $this->insertLevel('', self::B, 'otherlocat01', 2);

        $rows = $this->scanner->orphanLevels($this->context);

        self::assertCount(2, $rows);
        self::assertSame('', $rows[0]['tenant_uuid']);
        self::assertSame(self::A, $rows[0]['variant_uuid']);
        self::assertSame('ghostlocat01', $rows[0]['location_uuid']);
        self::assertSame(3, $rows[0]['quantity']);
        self::assertSame(self::B, $rows[1]['variant_uuid']);
        self::assertSame('otherlocat01', $rows[1]['location_uuid']);
    }

    public function testStockOnArchivedLocationReportsOnlyNonZeroQuantities(): void
    {
        $this->seedTracked(self::A, 10);
        $this->seedTracked(self::B, 0);
        $wh = $this->createLocation('WH1');
        $this->inventory->adjustAt($this->context, self::A, 2, 'adjustment', null, $wh);
        $this->inventory->adjustAt($this->context, self::B, 1, 'adjustment', null, $wh);
        $this->inventory->adjustAt($this->context, self::B, -1, 'adjustment', null, $wh);
        $this->connection->table('commerce_stock_locations')
            ->where('uuid', '=', $wh)
            ->update(['status' => 'archived']);

        $rows = $this->scanner->stockOnArchivedLocations($this->context);

        self::assertSame(
            [['tenant_uuid' => '', 'variant_uuid' => self::A, 'location_uuid' => $wh, 'quantity' => 2]],
            $rows
        );
    }

    public function testTenantsWithoutDefaultReportsTrackedTenantsLackingDefaultMarker(): void
    {
        $this->seedTracked(self::A, 3);
        // Tenant X: tracked stock, no location at all.
        $this->insertStock('tenantXXXX01', self::A, 5, true);
        // Tenant Y: untracked stock only -- not reported.
        $this->insertStock('tenantYYYY01', self::A, 0, false);
        // Tenant Z: tracked stock, a location but no default marker.
        $this->insertStock('tenantZZZZ01', self::A, 1, true);
        $this->insertLocation('tenantZZZZ01', 'zlocation001', 'WH', null);

        self::assertSame(['tenantXXXX01', 'tenantZZZZ01'], $this->scanner->tenantsWithoutDefault($this->context));
    }

    public function testScansNeverCreateADefaultLocation(): void
    {
        $this->insertStock('tenantXXXX01', self::A, 5, true);

        $this->scanner->levelDrift($this->context);
        $this->scanner->orphanLevels($this->context);
        $this->scanner->stockOnArchivedLocations($this->context);
        $this->scanner->tenantsWithoutDefault($this->context);

        self::assertSame(0, $this->connection->table('commerce_stock_locations')->count());
    }

    public function testDiagnosticsReportExposesStockLocationsSection(): void
    {
        $clean = DiagnosticsReport::build($this->context);
        self::assertSame(
            [
                'level_drift' => [],
                'orphan_levels' => [],
                'stock_on_archived_locations' => [],
                'tenants_without_default' => [],
            ],
            $clean['stock_locations']
        );

        $this->insertStock('tenantXXXX01', self::A, 5, true);
        $dirty = DiagnosticsReport::build($this->context);
        self::assertSame(['tenantXXXX01'], $dirty['stock_locations']['tenants_without_default']);
        self::assertSame(0, $this->connection->table('commerce_stock_locations')->count());
    }

    public function testPostgresLaneRunsEveryScan(): void
    {
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires the PostgreSQL test lane.');
        }

        $connection = new Connection([
            'engine' => 'pgsql',
            'pgsql' => [
                'host' => getenv('DB_PGSQL_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('DB_PGSQL_PORT') ?: 5432),
                'db' => getenv('DB_PGSQL_DATABASE') ?: 'glueful_test',
                'user' => getenv('DB_PGSQL_USERNAME') ?: 'postgres',
                'pass' => getenv('DB_PGSQL_PASSWORD') ?: '',
                'schema' => getenv('DB_PGSQL_SCHEMA') ?: 'public',
            ],
            'pooling' => ['enabled' => false],
        ]);
        $schema = $connection->getSchemaBuilder();
        foreach (static::MIGRATIONS as $migration) {
            (new $migration())->up($schema);
        }
        $context = $this->pgsqlContext($connection);
        $tenant = 'scanpgtenant';
        $this->purgePgsql($connection, $tenant);

        try {
            $connection->table('commerce_stock')->insert([
                'uuid' => 'scanpgstock1', 'tenant_uuid' => $tenant, 'variant_uuid' => self::A,
                'quantity' => 9, 'tracked' => true,
            ]);
            $connection->table('commerce_stock_locations')->insert([
                'uuid' => 'scanpgloc001', 'tenant_uuid' => $tenant, 'name' => 'Arch', 'code' => 'ARCH',
                'kind' => 'other', 'status' => 'archived', 'default_marker' => null, 'revision' => 0,
            ]);
            $connection->table('commerce_stock_levels')->insert([
                'uuid' => 'scanpglev001', 'tenant_uuid' => $tenant, 'variant_uuid' => self::A,
                'location_uuid' => 'scanpgloc001', 'quantity' => 4,
            ]);
            $connection->table('commerce_stock_levels')->insert([
                'uuid' => 'scanpglev002', 'tenant_uuid' => $tenant, 'variant_uuid' => self::A,
                'location_uuid' => 'scanpgghost1', 'quantity' => 1,
            ]);

            $scanner = new StockIntegrityScanner();
            $drift = array_values(array_filter(
                $scanner->levelDrift($context),
                static fn (array $r): bool => $r['tenant_uuid'] === $tenant
            ));
            self::assertSame(
                [['tenant_uuid' => $tenant, 'variant_uuid' => self::A, 'total' => 9, 'levels_sum' => 5]],
                $drift
            );
            $orphans = array_values(array_filter(
                $scanner->orphanLevels($context),
                static fn (array $r): bool => $r['tenant_uuid'] === $tenant
            ));
            self::assertCount(1, $orphans);
            self::assertSame('scanpgghost1', $orphans[0]['location_uuid']);
            $archived = array_values(array_filter(
                $scanner->stockOnArchivedLocations($context),
                static fn (array $r): bool => $r['tenant_uuid'] === $tenant
            ));
            self::assertCount(1, $archived);
            self::assertSame(4, $archived[0]['quantity']);
            self::assertContains($tenant, $scanner->tenantsWithoutDefault($context));
        } finally {
            $this->purgePgsql($connection, $tenant);
        }
    }

    private function seedTracked(string $variant, int $quantity): void
    {
        $this->stock->ensureRow($this->context, '', $variant, true);
        if ($quantity > 0) {
            $this->stock->increment($this->context, '', $variant, $quantity);
        }
    }

    private function createLocation(string $code): string
    {
        return (string) $this->locations->create($this->context, ['name' => $code, 'code' => $code])['uuid'];
    }

    private function insertStock(string $tenant, string $variant, int $quantity, bool $tracked): void
    {
        $this->connection->table('commerce_stock')->insert([
            'uuid' => 'st' . substr(md5($tenant . $variant), 0, 10),
            'tenant_uuid' => $tenant,
            'variant_uuid' => $variant,
            'quantity' => $quantity,
            'tracked' => $tracked,
        ]);
    }

    private function insertLevel(string $tenant, string $variant, string $location, int $quantity): void
    {
        $this->connection->table('commerce_stock_levels')->insert([
            'uuid' => 'lv' . substr(md5($tenant . $variant . $location), 0, 10),
            'tenant_uuid' => $tenant,
            'variant_uuid' => $variant,
            'location_uuid' => $location,
            'quantity' => $quantity,
        ]);
    }

    private function insertLocation(string $tenant, string $uuid, string $code, ?int $defaultMarker): void
    {
        $this->connection->table('commerce_stock_locations')->insert([
            'uuid' => $uuid,
            'tenant_uuid' => $tenant,
            'name' => $code,
            'code' => $code,
            'kind' => 'store',
            'status' => 'active',
            'default_marker' => $defaultMarker,
            'revision' => 0,
        ]);
    }

    private function pgsqlContext(Connection $connection): ApplicationContext
    {
        $container = new class ($connection) implements ContainerInterface {
            public function __construct(private Connection $connection)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === 'database' || $id === Connection::class) {
                    return $this->connection;
                }

                throw new \RuntimeException("Unknown service: {$id}");
            }

            public function has(string $id): bool
            {
                return $id === 'database' || $id === Connection::class;
            }
        };

        $context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
        $context->setContainer($container);
        $context->mergeConfigDefaults('commerce', require __DIR__ . '/../../../config/commerce.php');

        return $context;
    }

    private function purgePgsql(Connection $connection, string $tenant): void
    {
        foreach (['commerce_stock_levels', 'commerce_stock', 'commerce_stock_locations'] as $table) {
            $connection->table($table)->where('tenant_uuid', '=', $tenant)->delete();
        }
    }
}
