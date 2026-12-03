<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Database\Connection;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Database\Schema\Builders\SchemaBuilder;
use Glueful\Database\Schema\Generators\MySQLSqlGenerator;
use Glueful\Database\Schema\Generators\PostgreSQLSqlGenerator;
use Glueful\Database\Schema\Interfaces\SqlGeneratorInterface;
use Glueful\Extensions\Commerce\Database\Migrations\CreateStockLocations;
use Glueful\Extensions\Commerce\Schema\CommerceSchemaVerifier;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;

/**
 * Migration 024 (stock locations, design spec §6/§9): schema shape, the per-tenant default
 * backfill, idempotency, `down()`, the default-marker unique index and the verifier arm.
 *
 * setUp() has already run every migration (024 included) against an empty database; each
 * backfill test rolls 024 back, seeds a pre-024 install, and runs 024 again -- the exact
 * upgrade path.
 */
final class StockLocationsMigrationTest extends CommerceTestCase
{
    private function seedPre024Install(): void
    {
        $this->seedPre024On($this->connection, '', 'ten00000001', '00000000');
    }

    /**
     * Rolls 024 back on $c, seeds a pre-024 install for two tenants, and re-runs 024.
     * `$tag` (8 chars) keeps every seeded uuid unique on a shared database.
     */
    private function seedPre024On(Connection $c, string $tenantA, string $tenantB, string $tag): void
    {
        $schema = $c->getSchemaBuilder();
        (new CreateStockLocations())->down($schema);

        $pdo = $c->getPDO();
        $stock = $pdo->prepare(
            'INSERT INTO commerce_stock (uuid, tenant_uuid, variant_uuid, quantity, tracked) VALUES (?, ?, ?, ?, ?)'
        );
        foreach (
            [
                ['stk' . $tag . '1', $tenantA, 'var' . $tag . '1', 7, true],
                ['stk' . $tag . '2', $tenantA, 'var' . $tag . '2', 5, false],
                ['stk' . $tag . '3', $tenantB, 'var' . $tag . '3', 4, true],
            ] as [$uuid, $tenant, $variant, $quantity, $tracked]
        ) {
            $stock->bindValue(1, $uuid);
            $stock->bindValue(2, $tenant);
            $stock->bindValue(3, $variant);
            $stock->bindValue(4, $quantity, \PDO::PARAM_INT);
            $stock->bindValue(5, $tracked, \PDO::PARAM_BOOL);
            $stock->execute();
        }

        $c->table('commerce_stock_movements')->insert([
            'uuid' => 'mov' . $tag . '1', 'tenant_uuid' => $tenantA, 'variant_uuid' => 'var' . $tag . '1',
            'delta' => 7, 'reason' => 'restock',
        ]);
        $c->table('commerce_stock_movements')->insert([
            'uuid' => 'mov' . $tag . '2', 'tenant_uuid' => $tenantB, 'variant_uuid' => 'var' . $tag . '3',
            'delta' => 4, 'reason' => 'restock',
        ]);

        foreach ([['ord' . $tag . '1', $tenantA], ['ord' . $tag . '2', $tenantB]] as [$order, $tenant]) {
            $c->table('commerce_orders')->insert([
                'uuid' => $order, 'tenant_uuid' => $tenant, 'order_number' => 'N-' . $order,
                'email' => 'a@example.com', 'guest_token_hash' => str_repeat('a', 64),
                'currency' => 'USD', 'subtotal' => 100, 'grand_total' => 100,
            ]);
            $c->table('commerce_order_lines')->insert([
                'uuid' => 'lin' . substr($order, 3), 'order_uuid' => $order,
                'variant_uuid' => 'var' . $tag . '1', 'product_name' => 'P', 'sku' => 'S',
                'option_values' => '{}', 'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
            ]);
        }

        // A pre-024 draft (no number) with a line: must stay unstamped (ruling R13).
        $c->table('commerce_orders')->insert([
            'uuid' => 'drf' . $tag . '1', 'tenant_uuid' => $tenantA, 'order_number' => null,
            'status' => 'draft', 'email' => 'd@example.com', 'guest_token_hash' => str_repeat('d', 64),
            'currency' => 'USD', 'subtotal' => 100, 'grand_total' => 100,
        ]);
        $c->table('commerce_order_lines')->insert([
            'uuid' => 'dln' . $tag . '1', 'order_uuid' => 'drf' . $tag . '1',
            'variant_uuid' => 'var' . $tag . '1', 'product_name' => 'P', 'sku' => 'S',
            'option_values' => '{}', 'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
        ]);

        (new CreateStockLocations())->up($schema);
    }

    /** @return array<string,string> tenant => default location uuid (for the named tenants) */
    private function defaults(?Connection $c = null, ?array $tenants = null): array
    {
        $out = [];
        foreach (($c ?? $this->connection)->table('commerce_stock_locations')->get() as $row) {
            if ($tenants === null || in_array((string) $row['tenant_uuid'], $tenants, true)) {
                $out[(string) $row['tenant_uuid']] = (string) $row['uuid'];
            }
        }
        return $out;
    }

    /**
     * Asserts the whole backfill outcome for the two seeded tenants on $c.
     */
    private function assertBackfilled(Connection $c, string $tenantA, string $tenantB, string $tag): void
    {
        $tenants = [$tenantA, $tenantB];
        $locations = array_values(array_filter(
            $c->table('commerce_stock_locations')->get(),
            static fn (array $r): bool => in_array((string) $r['tenant_uuid'], $tenants, true)
        ));
        self::assertCount(2, $locations);
        foreach ($locations as $row) {
            self::assertSame('MAIN', $row['code']);
            self::assertSame('Main', $row['name']);
            self::assertSame('store', $row['kind']);
            self::assertSame('active', $row['status']);
            self::assertSame(1, (int) $row['default_marker']);
            self::assertSame(0, (int) $row['revision']);
            self::assertSame(12, strlen((string) $row['uuid']));
        }
        $defaults = $this->defaults($c, $tenants);
        $seen = array_keys($defaults);
        sort($seen);
        self::assertSame($tenants, $seen);

        $levels = array_values(array_filter(
            $c->table('commerce_stock_levels')->get(),
            static fn (array $r): bool => in_array((string) $r['tenant_uuid'], $tenants, true)
        ));
        $byKey = [];
        foreach ($levels as $level) {
            $byKey[$level['tenant_uuid'] . '|' . $level['variant_uuid'] . '|' . $level['location_uuid']]
                = (int) $level['quantity'];
            self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', (string) $level['uuid']);
        }
        ksort($byKey);
        $expected = [
            $tenantA . '|var' . $tag . '1|' . $defaults[$tenantA] => 7,
            $tenantB . '|var' . $tag . '3|' . $defaults[$tenantB] => 4,
        ];
        ksort($expected);
        self::assertSame($expected, $byKey);
        self::assertCount(2, array_unique(array_column($levels, 'uuid')));

        foreach ($c->table('commerce_stock_movements')->whereIn('tenant_uuid', $tenants)->get() as $row) {
            self::assertSame($defaults[(string) $row['tenant_uuid']], $row['location_uuid']);
        }
        $orderTenant = [];
        $drafts = [];
        foreach ($c->table('commerce_orders')->whereIn('tenant_uuid', $tenants)->get() as $row) {
            if ($row['status'] === 'draft') {
                $drafts[] = (string) $row['uuid'];
                self::assertNull($row['stock_location_uuid'], 'a draft keeps "null = default at finalize"');
                continue;
            }
            $orderTenant[(string) $row['uuid']] = (string) $row['tenant_uuid'];
            self::assertSame($defaults[(string) $row['tenant_uuid']], $row['stock_location_uuid']);
        }
        self::assertCount(2, $orderTenant);
        self::assertSame(['drf' . $tag . '1'], $drafts);
        $lines = $c->table('commerce_order_lines')->whereIn('order_uuid', array_keys($orderTenant))->get();
        self::assertCount(2, $lines);
        foreach ($lines as $row) {
            self::assertSame($defaults[$orderTenant[(string) $row['order_uuid']]], $row['stock_location_uuid']);
        }
        $draftLines = $c->table('commerce_order_lines')->whereIn('order_uuid', $drafts)->get();
        self::assertCount(1, $draftLines);
        self::assertNull($draftLines[0]['stock_location_uuid'], 'a draft line stays unstamped');
    }

    /**
     * Ruling R13 re-run guard: a variant whose only level row is at a NON-default location
     * (its whole balance was moved off MAIN) must not get a second, total-sized level at
     * MAIN when 024 runs again; a tracked variant with no level row at all still does.
     */
    private function assertRerunSkipsVariantLevelledElsewhere(Connection $c, string $tenant, string $tag): void
    {
        $main = $this->defaults($c, [$tenant])[$tenant];
        $wh1 = 'wh1' . $tag . '0';
        $c->table('commerce_stock_locations')->insert([
            'uuid' => $wh1, 'tenant_uuid' => $tenant, 'name' => 'WH1', 'code' => 'WH1',
            'kind' => 'warehouse', 'status' => 'active', 'default_marker' => null, 'revision' => 0,
        ]);
        // var..1 now lives only at WH1 (7 units, the whole total).
        $c->table('commerce_stock_levels')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', 'var' . $tag . '1')
            ->delete();
        $c->table('commerce_stock_levels')->insert([
            'uuid' => 'lvl' . $tag . '9', 'tenant_uuid' => $tenant, 'variant_uuid' => 'var' . $tag . '1',
            'location_uuid' => $wh1, 'quantity' => 7,
        ]);
        // A tracked variant that has never been levelled (written by pre-1.15 code).
        $stock = $c->getPDO()->prepare(
            'INSERT INTO commerce_stock (uuid, tenant_uuid, variant_uuid, quantity, tracked) VALUES (?, ?, ?, ?, ?)'
        );
        $stock->bindValue(1, 'stk' . $tag . '4');
        $stock->bindValue(2, $tenant);
        $stock->bindValue(3, 'var' . $tag . '4');
        $stock->bindValue(4, 3, \PDO::PARAM_INT);
        $stock->bindValue(5, true, \PDO::PARAM_BOOL);
        $stock->execute();

        (new CreateStockLocations())->up($c->getSchemaBuilder());

        $levels = [];
        foreach ($c->table('commerce_stock_levels')->where('tenant_uuid', '=', $tenant)->get() as $row) {
            $levels[$row['variant_uuid'] . '|' . $row['location_uuid']] = (int) $row['quantity'];
        }
        ksort($levels);
        $expected = [
            'var' . $tag . '1|' . $wh1 => 7,
            'var' . $tag . '4|' . $main => 3,
        ];
        ksort($expected);
        self::assertSame($expected, $levels);
    }

    /**
     * Many un-levelled tracked variants backfilled by ONE `INSERT ... SELECT`:
     * the per-row uuid expression must be evaluated per row (MySQL `RAND()`,
     * pgsql `random()`), so every minted uuid is 12 lowercase hex characters
     * and no two collide.
     */
    private function assertBulkBackfillMintsDistinctLevelUuids(Connection $c, string $tenant): void
    {
        $stock = $c->getPDO()->prepare(
            'INSERT INTO commerce_stock (uuid, tenant_uuid, variant_uuid, quantity, tracked) VALUES (?, ?, ?, ?, ?)'
        );
        for ($i = 0; $i < 300; $i++) {
            $stock->bindValue(1, sprintf('blk%09d', $i));
            $stock->bindValue(2, $tenant);
            $stock->bindValue(3, sprintf('blv%09d', $i));
            $stock->bindValue(4, $i, \PDO::PARAM_INT);
            $stock->bindValue(5, true, \PDO::PARAM_BOOL);
            $stock->execute();
        }

        (new CreateStockLocations())->up($c->getSchemaBuilder());

        $uuids = array_column(
            $c->table('commerce_stock_levels')->where('tenant_uuid', '=', $tenant)->get(),
            'uuid',
            'variant_uuid'
        );
        $bulk = array_filter(
            $uuids,
            static fn (string $variant): bool => str_starts_with($variant, 'blv'),
            ARRAY_FILTER_USE_KEY
        );
        self::assertCount(300, $bulk, 'every bulk variant got exactly one level');
        foreach ($bulk as $uuid) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', (string) $uuid);
        }
        self::assertCount(count($uuids), array_unique($uuids), 'level uuids are distinct');
    }

    public function testRerunDoesNotAddAMainLevelForAVariantLevelledOnlyElsewhere(): void
    {
        $this->seedPre024Install();

        $this->assertRerunSkipsVariantLevelledElsewhere($this->connection, '', '00000000');
    }

    public function testBackfillCreatesDefaultsLevelsAndStampsOnSqlite(): void
    {
        $this->seedPre024Install();

        $this->assertBackfilled($this->connection, '', 'ten00000001', '00000000');
        // The untracked variant never gets a level row.
        self::assertCount(2, $this->connection->table('commerce_stock_levels')->get());
    }

    /**
     * Clears the levels backfilled by seeding so a re-run (which would legitimately recreate
     * them) cannot trip over the levels guard: it isolates the guard each test is about.
     */
    private function clearLevels(): void
    {
        $this->connection->table('commerce_stock_levels')->whereIn('tenant_uuid', ['', 'ten00000001'])->delete();
    }

    public function testRerunDoesNotDuplicateLocations(): void
    {
        $this->seedPre024Install();
        $this->clearLevels();
        $before = $this->connection->table('commerce_stock_locations')->get();

        (new CreateStockLocations())->up($this->connection->getSchemaBuilder());

        $after = $this->connection->table('commerce_stock_locations')->get();
        self::assertSame(array_column($before, 'uuid'), array_column($after, 'uuid'));
        self::assertCount(2, $after);
    }

    public function testRerunDoesNotDuplicateOrOverwriteLevels(): void
    {
        $this->seedPre024Install();
        // A balance that has since moved on: a re-run must neither re-add nor reset it.
        $this->connection->table('commerce_stock_levels')
            ->where('variant_uuid', '=', 'var000000001')->update(['quantity' => 99]);

        (new CreateStockLocations())->up($this->connection->getSchemaBuilder());

        $levels = $this->connection->table('commerce_stock_levels')
            ->where('variant_uuid', '=', 'var000000001')->get();
        self::assertCount(1, $levels);
        self::assertSame(99, (int) $levels[0]['quantity']);
        self::assertCount(2, $this->connection->table('commerce_stock_levels')->get());
    }

    public function testRerunDoesNotRestampAlreadyStampedMovements(): void
    {
        $this->seedPre024Install();
        $this->clearLevels();
        $this->connection->table('commerce_stock_movements')
            ->where('uuid', '=', 'mov000000001')->update(['location_uuid' => 'elsewhere001']);

        (new CreateStockLocations())->up($this->connection->getSchemaBuilder());

        self::assertSame('elsewhere001', $this->connection->table('commerce_stock_movements')
            ->where('uuid', '=', 'mov000000001')->first()['location_uuid']);
    }

    public function testRerunDoesNotRestampAlreadyStampedOrders(): void
    {
        $this->seedPre024Install();
        $this->clearLevels();
        $this->connection->table('commerce_orders')
            ->where('uuid', '=', 'ord000000001')->update(['stock_location_uuid' => 'elsewhere001']);

        (new CreateStockLocations())->up($this->connection->getSchemaBuilder());

        self::assertSame('elsewhere001', $this->connection->table('commerce_orders')
            ->where('uuid', '=', 'ord000000001')->first()['stock_location_uuid']);
    }

    public function testRerunDoesNotRestampAlreadyStampedOrderLines(): void
    {
        $this->seedPre024Install();
        $this->clearLevels();
        $this->connection->table('commerce_order_lines')
            ->where('uuid', '=', 'lin000000001')->update(['stock_location_uuid' => 'elsewhere001']);

        (new CreateStockLocations())->up($this->connection->getSchemaBuilder());

        self::assertSame('elsewhere001', $this->connection->table('commerce_order_lines')
            ->where('uuid', '=', 'lin000000001')->first()['stock_location_uuid']);
    }

    public function testCanceledDraftsAreNotStamped(): void
    {
        $this->seedPre024Install();
        (new CreateStockLocations())->down($this->connection->getSchemaBuilder());
        // A draft canceled before finalizing: status canceled, never got an order number.
        $this->connection->table('commerce_orders')->insert([
            'uuid' => 'cdr000000001', 'tenant_uuid' => '', 'order_number' => null,
            'status' => 'canceled', 'email' => 'c@example.com', 'guest_token_hash' => str_repeat('c', 64),
            'currency' => 'USD', 'subtotal' => 100, 'grand_total' => 100,
        ]);
        $this->connection->table('commerce_order_lines')->insert([
            'uuid' => 'cdl000000001', 'order_uuid' => 'cdr000000001',
            'variant_uuid' => 'var000000001', 'product_name' => 'P', 'sku' => 'S',
            'option_values' => '{}', 'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
        ]);

        (new CreateStockLocations())->up($this->connection->getSchemaBuilder());

        self::assertNull($this->connection->table('commerce_orders')
            ->where('uuid', '=', 'cdr000000001')->first()['stock_location_uuid']);
        self::assertNull($this->connection->table('commerce_order_lines')
            ->where('uuid', '=', 'cdl000000001')->first()['stock_location_uuid']);
        // A canceled order that was finalized (numbered) is still stamped.
        self::assertNotNull($this->connection->table('commerce_orders')
            ->where('uuid', '=', 'ord000000001')->first()['stock_location_uuid']);
    }

    public function testTenantWithFinalizedOrdersButNoStockRowsGetsADefaultAndStamps(): void
    {
        $this->seedPre024Install();
        (new CreateStockLocations())->down($this->connection->getSchemaBuilder());
        $this->connection->table('commerce_orders')->insert([
            'uuid' => 'oo0000000001', 'tenant_uuid' => 'ordonly00001', 'order_number' => 'N-oo1',
            'status' => 'paid', 'email' => 'o@example.com', 'guest_token_hash' => str_repeat('o', 64),
            'currency' => 'USD', 'subtotal' => 100, 'grand_total' => 100,
        ]);
        $this->connection->table('commerce_order_lines')->insert([
            'uuid' => 'oo0000000002', 'order_uuid' => 'oo0000000001',
            'variant_uuid' => 'var000000001', 'product_name' => 'P', 'sku' => 'S',
            'option_values' => '{}', 'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
        ]);
        $this->connection->table('commerce_stock_movements')->insert([
            'uuid' => 'oo0000000003', 'tenant_uuid' => 'ordonly00001', 'variant_uuid' => 'var000000001',
            'delta' => 1, 'reason' => 'restock',
        ]);

        (new CreateStockLocations())->up($this->connection->getSchemaBuilder());

        $default = $this->defaults($this->connection, ['ordonly00001'])['ordonly00001'] ?? null;
        self::assertNotNull($default, 'a default location exists for the order-only tenant');
        self::assertSame($default, $this->connection->table('commerce_orders')
            ->where('uuid', '=', 'oo0000000001')->first()['stock_location_uuid']);
        self::assertSame($default, $this->connection->table('commerce_order_lines')
            ->where('uuid', '=', 'oo0000000002')->first()['stock_location_uuid']);
        self::assertSame($default, $this->connection->table('commerce_stock_movements')
            ->where('uuid', '=', 'oo0000000003')->first()['location_uuid']);
        self::assertSame(0, $this->connection->table('commerce_stock_levels')
            ->where('tenant_uuid', '=', 'ordonly00001')->count());
    }

    public function testDownDropsEverything(): void
    {
        $this->seedPre024Install();
        $schema = $this->connection->getSchemaBuilder();

        (new CreateStockLocations())->down($schema);

        foreach (['commerce_stock_locations', 'commerce_stock_levels', 'commerce_stock_transfers'] as $table) {
            self::assertFalse($schema->hasTable($table), $table);
        }
        self::assertFalse($schema->hasColumn('commerce_stock_movements', 'location_uuid'));
        self::assertFalse($schema->hasColumn('commerce_orders', 'stock_location_uuid'));
        self::assertFalse($schema->hasColumn('commerce_order_lines', 'stock_location_uuid'));
        // The authoritative totals and the rows the columns lived on survive the rollback.
        self::assertCount(2, $this->connection->table('commerce_stock_movements')->get());
    }

    public function testSecondDefaultForSameTenantIsRejectedByUniqueIndex(): void
    {
        $insert = fn (string $uuid, string $code, ?int $marker) => $this->connection
            ->table('commerce_stock_locations')->insert([
                'uuid' => $uuid, 'tenant_uuid' => '', 'name' => $code, 'code' => $code,
                'kind' => 'store', 'status' => 'active', 'default_marker' => $marker, 'revision' => 0,
            ]);

        $insert('loc000000001', 'A', 1);
        try {
            $insert('loc000000002', 'B', 1);
            self::fail('a second default for one tenant must be rejected');
        } catch (ConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        $insert('loc000000003', 'C', null);
        $insert('loc000000004', 'D', null);
        self::assertCount(3, $this->connection->table('commerce_stock_locations')->get());
    }

    public function testVerifierRecognisesMigration024(): void
    {
        $verifier = new CommerceSchemaVerifier();
        self::assertContains('024_CreateStockLocations.php', $verifier->migrationBasenames());
        self::assertTrue($verifier->verify($this->connection, '024_CreateStockLocations.php'));

        (new CreateStockLocations())->down($this->connection->getSchemaBuilder());
        self::assertFalse($verifier->verify($this->connection, '024_CreateStockLocations.php'));
    }

    /**
     * The upgrade path on the server lane (PostgreSQL or MySQL): the backfill
     * with each driver's level-uuid expression (`random()`/md5 on pgsql,
     * `RAND()`/md5 inside `INSERT ... SELECT` on MySQL), the re-run guards,
     * and level uuids that are well-formed and distinct across many rows.
     */
    public function testBackfillOnServerLane(): void
    {
        $c = ServerLane::migratedConnection(retry: false);
        $schema = $c->getSchemaBuilder();

        $tenants = ['pgloc0000001', 'pgloc0000002'];
        $tag = 'pglane00';
        $purge = function () use ($c, $schema, $tenants): void {
            $orders = array_column($c->table('commerce_orders')->whereIn('tenant_uuid', $tenants)->get(), 'uuid');
            if ($orders !== []) {
                $c->table('commerce_order_lines')->whereIn('order_uuid', $orders)->delete();
            }
            foreach (
                [
                    'commerce_orders', 'commerce_stock_movements', 'commerce_stock',
                    'commerce_stock_levels', 'commerce_stock_locations', 'commerce_stock_transfers',
                ] as $table
            ) {
                if ($schema->hasTable($table)) {
                    $c->table($table)->whereIn('tenant_uuid', $tenants)->delete();
                }
            }
        };

        $purge();
        try {
            $this->seedPre024On($c, $tenants[0], $tenants[1], $tag);
            // seedPre024On rebuilt the tables from this checkout's 024.
            $this->assertDefaultMarkerIsSmallint($c);
            $this->assertBackfilled($c, $tenants[0], $tenants[1], $tag);

            // Re-running 024 converges: no duplicate locations or levels.
            (new CreateStockLocations())->up($schema);
            $this->assertBackfilled($c, $tenants[0], $tenants[1], $tag);

            $this->assertRerunSkipsVariantLevelledElsewhere($c, $tenants[0], $tag);

            $this->assertBulkBackfillMintsDistinctLevelUuids($c, $tenants[1]);
        } finally {
            // Leave the shared database migrated through 024 with none of this test's rows.
            (new CreateStockLocations())->up($schema);
            $purge();
        }
    }

    /**
     * B10: B7 pinned without a server. Migration 024 runs against a recording
     * schema builder that uses the pgsql or mysql SQL generator (nothing is
     * executed; the backfill re-runs, idempotently, on this SQLite database),
     * and the CREATE TABLE it would send declares `default_marker SMALLINT`.
     *
     * @dataProvider serverGenerators
     */
    public function testDefaultMarkerIsGeneratedAsSmallintForTheServerEngines(SqlGeneratorInterface $generator): void
    {
        $recorder = new class ($this->connection, $generator) extends SchemaBuilder {
            /** @var list<string> */
            public array $recorded = [];

            public function hasTable(string $table): bool
            {
                return !in_array(
                    $table,
                    ['commerce_stock_locations', 'commerce_stock_levels', 'commerce_stock_transfers'],
                    true
                );
            }

            public function hasColumn(string $table, string $column): bool
            {
                return true;
            }

            public function execute(): array
            {
                array_push($this->recorded, ...array_values($this->preview()));
                $this->reset();

                return [];
            }
        };

        (new CreateStockLocations())->up($recorder);

        $create = array_values(array_filter(
            $recorder->recorded,
            static fn (string $sql): bool => preg_match('/CREATE TABLE\W+commerce_stock_locations\b/', $sql) === 1
        ));
        self::assertCount(1, $create, 'the recorder saw 024 create the locations table');
        self::assertMatchesRegularExpression('/\Wdefault_marker\W+SMALLINT\b/', $create[0]);
    }

    /** @return array<string,array{SqlGeneratorInterface}> */
    public static function serverGenerators(): array
    {
        return [
            'pgsql' => [new PostgreSQLSqlGenerator()],
            'mysql' => [new MySQLSqlGenerator()],
        ];
    }

    /** B7: the marker holds 1 or NULL, so it is a smallint on the engines that distinguish. */
    private function assertDefaultMarkerIsSmallint(Connection $c): void
    {
        $stmt = $c->getPDO()->prepare(
            'SELECT data_type FROM information_schema.columns '
            . 'WHERE table_name = ? AND column_name = ? AND table_schema = ' . (
                $c->getDriverName() === 'pgsql' ? 'current_schema()' : 'DATABASE()'
            )
        );
        $stmt->execute(['commerce_stock_locations', 'default_marker']);

        self::assertSame('smallint', strtolower((string) $stmt->fetchColumn()));
    }
}
