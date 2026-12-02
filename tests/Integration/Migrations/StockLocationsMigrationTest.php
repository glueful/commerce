<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Database\Connection;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Extensions\Commerce\Database\Migrations\CreateStockLocations;
use Glueful\Extensions\Commerce\Schema\CommerceSchemaVerifier;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;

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
            self::assertSame(12, strlen((string) $level['uuid']));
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
        foreach ($c->table('commerce_orders')->whereIn('tenant_uuid', $tenants)->get() as $row) {
            $orderTenant[(string) $row['uuid']] = (string) $row['tenant_uuid'];
            self::assertSame($defaults[(string) $row['tenant_uuid']], $row['stock_location_uuid']);
        }
        self::assertCount(2, $orderTenant);
        $lines = $c->table('commerce_order_lines')->whereIn('order_uuid', array_keys($orderTenant))->get();
        self::assertCount(2, $lines);
        foreach ($lines as $row) {
            self::assertSame($defaults[$orderTenant[(string) $row['order_uuid']]], $row['stock_location_uuid']);
        }
    }

    public function testBackfillCreatesDefaultsLevelsAndStampsOnSqlite(): void
    {
        $this->seedPre024Install();

        $this->assertBackfilled($this->connection, '', 'ten00000001', '00000000');
        // The untracked variant never gets a level row.
        self::assertCount(2, $this->connection->table('commerce_stock_levels')->get());
    }

    public function testUpIsIdempotentAndDownDropsEverything(): void
    {
        $this->seedPre024Install();
        $schema = $this->connection->getSchemaBuilder();
        $counts = fn (): array => array_map(
            fn (string $t): int => count($this->connection->table($t)->get()),
            ['commerce_stock_locations', 'commerce_stock_levels', 'commerce_stock_movements']
        );
        $before = $counts();
        $defaultsBefore = $this->defaults();

        (new CreateStockLocations())->up($schema);

        self::assertSame($before, $counts());
        self::assertSame($defaultsBefore, $this->defaults());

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

    public function testBackfillOnPostgresql(): void
    {
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

        $c = new Connection([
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
        $schema = $c->getSchemaBuilder();
        foreach (static::MIGRATIONS as $migration) {
            (new $migration())->up($schema);
        }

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
            $this->assertBackfilled($c, $tenants[0], $tenants[1], $tag);

            // Re-running 024 converges: no duplicate locations or levels.
            (new CreateStockLocations())->up($schema);
            $this->assertBackfilled($c, $tenants[0], $tenants[1], $tag);
        } finally {
            // Leave the shared database migrated through 024 with none of this test's rows.
            (new CreateStockLocations())->up($schema);
            $purge();
        }
    }
}
