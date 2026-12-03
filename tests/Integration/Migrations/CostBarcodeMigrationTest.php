<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Database\Migrations\AddCostBarcodeAndMovementDetail;
use Glueful\Extensions\Commerce\Schema\CommerceSchemaVerifier;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;

/**
 * Migration 025 (cost price, barcode and movement detail; design spec §6): five nullable
 * columns and the `(tenant_uuid, barcode)` lookup index. No backfill: an unknown cost is NULL,
 * never 0.
 *
 * setUp() has already run every migration (025 included) against an empty SQLite database.
 */
final class CostBarcodeMigrationTest extends CommerceTestCase
{
    private const INDEX = 'idx_commerce_variants_tenant_barcode';

    /** @var list<array{0: string, 1: string}> */
    private const COLUMNS = [
        ['commerce_variants', 'cost_price'],
        ['commerce_variants', 'barcode'],
        ['commerce_order_lines', 'unit_cost'],
        ['commerce_stock_movements', 'unit_cost'],
        ['commerce_stock_movements', 'note'],
    ];

    public function testUpAddsTheFiveColumnsAndTheBarcodeIndex(): void
    {
        $this->assertShape($this->connection, true);
        self::assertSame(['tenant_uuid', 'barcode'], $this->sqliteIndexColumns(self::INDEX));
    }

    public function testExistingRowsKeepNullsNoBackfill(): void
    {
        (new AddCostBarcodeAndMovementDetail())->down($this->connection->getSchemaBuilder());
        $pdo = $this->connection->getPDO();
        $pdo->exec(
            "INSERT INTO commerce_variants (uuid, tenant_uuid, product_uuid, sku, option_values, price, currency)
             VALUES ('var025000001', '', 'prd025000001', 'SKU-025', '{}', 1000, 'USD')"
        );
        $pdo->exec(
            "INSERT INTO commerce_order_lines (uuid, order_uuid, variant_uuid, sku, product_name,
                 unit_price, quantity, line_total)
             VALUES ('lin025000001', 'ord025000001', 'var025000001', 'SKU-025', 'P', 1000, 1, 1000)"
        );
        $pdo->exec(
            "INSERT INTO commerce_stock_movements (uuid, tenant_uuid, variant_uuid, delta, reason)
             VALUES ('mov025000001', '', 'var025000001', 5, 'received')"
        );

        (new AddCostBarcodeAndMovementDetail())->up($this->connection->getSchemaBuilder());

        $variant = $this->connection->table('commerce_variants')->where('uuid', '=', 'var025000001')->first();
        $line = $this->connection->table('commerce_order_lines')->where('uuid', '=', 'lin025000001')->first();
        $movement = $this->connection->table('commerce_stock_movements')->where('uuid', '=', 'mov025000001')->first();
        self::assertIsArray($variant);
        self::assertIsArray($line);
        self::assertIsArray($movement);
        self::assertNull($variant['cost_price']);
        self::assertNull($variant['barcode']);
        self::assertNull($line['unit_cost']);
        self::assertNull($movement['unit_cost']);
        self::assertNull($movement['note']);
    }

    public function testUpIsIdempotent(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        (new AddCostBarcodeAndMovementDetail())->up($schema);
        (new AddCostBarcodeAndMovementDetail())->up($schema);

        $this->assertShape($this->connection, true);
        self::assertSame(['tenant_uuid', 'barcode'], $this->sqliteIndexColumns(self::INDEX));
    }

    public function testDownRemovesColumnsAndIndexAndUpConvergesAgain(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        (new AddCostBarcodeAndMovementDetail())->down($schema);

        $this->assertShape($this->connection, false);
        self::assertSame([], $this->sqliteIndexColumns(self::INDEX));

        (new AddCostBarcodeAndMovementDetail())->down($schema);
        (new AddCostBarcodeAndMovementDetail())->up($schema);
        $this->assertShape($this->connection, true);
    }

    public function testVerifierRecognisesMigration025(): void
    {
        $verifier = new CommerceSchemaVerifier();
        $basename = '025_AddCostBarcodeAndMovementDetail.php';

        self::assertContains($basename, $verifier->migrationBasenames());
        self::assertTrue($verifier->verify($this->connection, $basename));

        (new AddCostBarcodeAndMovementDetail())->down($this->connection->getSchemaBuilder());
        self::assertFalse($verifier->verify($this->connection, $basename));
    }

    public function testUpDownAndUpAgainOnTheServerLane(): void
    {
        $driver = ServerLane::requireDriver();
        $connection = new Connection(ServerLane::config(false));
        $schema = $connection->getSchemaBuilder();
        foreach (static::MIGRATIONS as $migration) {
            (new $migration())->up($schema);
        }

        $this->assertShape($connection, true);
        self::assertTrue($this->serverIndexExists($connection, $driver), 'barcode index after up');

        (new AddCostBarcodeAndMovementDetail())->down($schema);
        $this->assertShape($connection, false);
        self::assertFalse($this->serverIndexExists($connection, $driver), 'barcode index after down');

        (new AddCostBarcodeAndMovementDetail())->up($schema);
        (new AddCostBarcodeAndMovementDetail())->up($schema);
        $this->assertShape($connection, true);
        self::assertTrue($this->serverIndexExists($connection, $driver), 'barcode index after re-up');
        self::assertTrue((new CommerceSchemaVerifier())->verify($connection, '025_AddCostBarcodeAndMovementDetail.php'));
    }

    private function assertShape(Connection $connection, bool $present): void
    {
        $schema = $connection->getSchemaBuilder();
        foreach (self::COLUMNS as [$table, $column]) {
            self::assertSame($present, $schema->hasColumn($table, $column), "{$table}.{$column}");
        }
    }

    /** @return list<string> the index's columns in order, or [] when it does not exist */
    private function sqliteIndexColumns(string $index): array
    {
        $pdo = $this->connection->getPDO();
        $list = $pdo->query("PRAGMA index_list('commerce_variants')");
        self::assertNotFalse($list);
        if (!in_array($index, array_column($list->fetchAll(\PDO::FETCH_ASSOC), 'name'), true)) {
            return [];
        }
        $info = $pdo->query(sprintf("PRAGMA index_info('%s')", $index));
        self::assertNotFalse($info);

        return array_column($info->fetchAll(\PDO::FETCH_ASSOC), 'name');
    }

    private function serverIndexExists(Connection $connection, string $driver): bool
    {
        $pdo = $connection->getPDO();
        $stmt = $driver === 'pgsql'
            ? $pdo->prepare('SELECT 1 FROM pg_indexes WHERE tablename = ? AND indexname = ?')
            : $pdo->prepare(
                'SELECT 1 FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
            );
        $stmt->execute(['commerce_variants', self::INDEX]);

        return $stmt->fetchColumn() !== false;
    }
}
