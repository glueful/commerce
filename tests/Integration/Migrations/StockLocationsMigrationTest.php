<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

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
        $schema = $this->connection->getSchemaBuilder();
        (new CreateStockLocations())->down($schema);

        $pdo = $this->connection->getPDO();
        $stock = $pdo->prepare(
            'INSERT INTO commerce_stock (uuid, tenant_uuid, variant_uuid, quantity, tracked) VALUES (?, ?, ?, ?, ?)'
        );
        foreach (
            [
                ['stk000000001', '', 'var000000001', 7, true],
                ['stk000000002', '', 'var000000002', 5, false],
                ['stk000000003', 'ten00000001', 'var000000003', 4, true],
            ] as [$uuid, $tenant, $variant, $quantity, $tracked]
        ) {
            $stock->bindValue(1, $uuid);
            $stock->bindValue(2, $tenant);
            $stock->bindValue(3, $variant);
            $stock->bindValue(4, $quantity, \PDO::PARAM_INT);
            $stock->bindValue(5, $tracked, \PDO::PARAM_BOOL);
            $stock->execute();
        }

        $this->connection->table('commerce_stock_movements')->insert([
            'uuid' => 'mov000000001', 'tenant_uuid' => '', 'variant_uuid' => 'var000000001',
            'delta' => 7, 'reason' => 'restock',
        ]);
        $this->connection->table('commerce_stock_movements')->insert([
            'uuid' => 'mov000000002', 'tenant_uuid' => 'ten00000001', 'variant_uuid' => 'var000000003',
            'delta' => 4, 'reason' => 'restock',
        ]);

        foreach ([['ord000000001', ''], ['ord000000002', 'ten00000001']] as [$order, $tenant]) {
            $this->connection->table('commerce_orders')->insert([
                'uuid' => $order, 'tenant_uuid' => $tenant, 'order_number' => 'N-' . $order,
                'email' => 'a@example.com', 'guest_token_hash' => str_repeat('a', 64),
                'currency' => 'USD', 'subtotal' => 100, 'grand_total' => 100,
            ]);
            $this->connection->table('commerce_order_lines')->insert([
                'uuid' => 'lin' . substr($order, 3), 'order_uuid' => $order,
                'variant_uuid' => 'var000000001', 'product_name' => 'P', 'sku' => 'S',
                'option_values' => '{}', 'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
            ]);
        }

        (new CreateStockLocations())->up($schema);
    }

    /** @return array<string,string> tenant => default location uuid */
    private function defaults(): array
    {
        $out = [];
        foreach ($this->connection->table('commerce_stock_locations')->get() as $row) {
            $out[(string) $row['tenant_uuid']] = (string) $row['uuid'];
        }
        return $out;
    }

    public function testBackfillCreatesOneDefaultPerTenantWithStock(): void
    {
        $this->seedPre024Install();

        $rows = $this->connection->table('commerce_stock_locations')->get();
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame('MAIN', $row['code']);
            self::assertSame('Main', $row['name']);
            self::assertSame('store', $row['kind']);
            self::assertSame('active', $row['status']);
            self::assertSame(1, (int) $row['default_marker']);
            self::assertSame(0, (int) $row['revision']);
            self::assertSame(12, strlen((string) $row['uuid']));
        }
        self::assertSame(['', 'ten00000001'], array_keys($this->defaults()));
    }

    public function testBackfillCopiesTrackedTotalsIntoDefaultLevels(): void
    {
        $this->seedPre024Install();
        $defaults = $this->defaults();

        $levels = $this->connection->table('commerce_stock_levels')->get();
        $byKey = [];
        foreach ($levels as $level) {
            $byKey[$level['tenant_uuid'] . '|' . $level['variant_uuid'] . '|' . $level['location_uuid']]
                = (int) $level['quantity'];
            self::assertSame(12, strlen((string) $level['uuid']));
        }
        self::assertSame([
            '|var000000001|' . $defaults[''] => 7,
            'ten00000001|var000000003|' . $defaults['ten00000001'] => 4,
        ], $byKey);
        self::assertCount(2, array_unique(array_column($levels, 'uuid')));
    }

    public function testBackfillStampsMovementsOrdersAndLinesWithTheTenantDefault(): void
    {
        $this->seedPre024Install();
        $defaults = $this->defaults();

        foreach ($this->connection->table('commerce_stock_movements')->get() as $row) {
            self::assertSame($defaults[(string) $row['tenant_uuid']], $row['location_uuid']);
        }
        $orderTenant = [];
        foreach ($this->connection->table('commerce_orders')->get() as $row) {
            $orderTenant[(string) $row['uuid']] = (string) $row['tenant_uuid'];
            self::assertSame($defaults[(string) $row['tenant_uuid']], $row['stock_location_uuid']);
        }
        $lines = $this->connection->table('commerce_order_lines')->get();
        self::assertCount(2, $lines);
        foreach ($lines as $row) {
            self::assertSame($defaults[$orderTenant[(string) $row['order_uuid']]], $row['stock_location_uuid']);
        }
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
}
