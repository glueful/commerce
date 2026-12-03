<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Database\Connection;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Extensions\Commerce\Database\Migrations\AddManualDraftDiscounts;
use Glueful\Extensions\Commerce\Schema\CommerceSchemaVerifier;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;

/**
 * Migration 027 (manual draft discounts design §5): five nullable `manual_discount_*` columns
 * on `commerce_orders` and on `commerce_order_lines`, so every existing row reads as "no
 * manual discount".
 *
 * setUp() has already run every migration (027 included) against an empty SQLite database.
 */
final class ManualDraftDiscountsMigrationTest extends CommerceTestCase
{
    private const BASENAME = '027_AddManualDraftDiscounts.php';
    private const TABLES = ['commerce_orders', 'commerce_order_lines'];

    public function testExistingRowsReadAsNoManualDiscount(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        (new AddManualDraftDiscounts())->down($schema);
        $this->assertColumns($schema, false);
        $this->connection->table('commerce_orders')->insert($this->orderRow('ord027000001'));

        (new AddManualDraftDiscounts())->up($schema);

        $row = $this->connection->table('commerce_orders')->where('uuid', '=', 'ord027000001')->first();
        self::assertIsArray($row);
        foreach (AddManualDraftDiscounts::columns() as $column) {
            self::assertArrayHasKey($column, $row);
            self::assertNull($row[$column]);
        }
    }

    public function testUpIsIdempotentAndDownConvergesBack(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        (new AddManualDraftDiscounts())->up($schema);
        $this->assertColumns($schema, true);

        (new AddManualDraftDiscounts())->down($schema);
        (new AddManualDraftDiscounts())->down($schema);
        $this->assertColumns($schema, false);

        (new AddManualDraftDiscounts())->up($schema);
        $this->assertColumns($schema, true);
    }

    public function testVerifierProofFlipsWithTheMigration(): void
    {
        $verifier = new CommerceSchemaVerifier();

        self::assertContains(self::BASENAME, $verifier->migrationBasenames());
        self::assertTrue($verifier->verify($this->connection, self::BASENAME));

        (new AddManualDraftDiscounts())->down($this->connection->getSchemaBuilder());
        self::assertFalse($verifier->verify($this->connection, self::BASENAME));
    }

    public function testUpDownAndUpAgainOnTheServerLane(): void
    {
        ServerLane::requireDriver();
        $connection = new Connection(ServerLane::config(false));
        $schema = $connection->getSchemaBuilder();
        foreach (static::MIGRATIONS as $migration) {
            (new $migration())->up($schema);
        }
        $this->assertColumns($schema, true);

        (new AddManualDraftDiscounts())->down($schema);
        $this->assertColumns($schema, false);
        // The server-lane database outlives the run: clear this test's row first and last.
        $connection->table('commerce_orders')->where('uuid', '=', 'ord027srv001')->delete();
        $connection->table('commerce_orders')->insert($this->orderRow('ord027srv001'));

        (new AddManualDraftDiscounts())->up($schema);
        (new AddManualDraftDiscounts())->up($schema);
        $row = $connection->table('commerce_orders')->where('uuid', '=', 'ord027srv001')->first();
        self::assertIsArray($row);
        self::assertNull($row['manual_discount_type']);
        self::assertTrue((new CommerceSchemaVerifier())->verify($connection, self::BASENAME));
        $connection->table('commerce_orders')->where('uuid', '=', 'ord027srv001')->delete();
    }

    private function assertColumns(SchemaBuilderInterface $schema, bool $present): void
    {
        foreach (self::TABLES as $table) {
            foreach (AddManualDraftDiscounts::columns() as $column) {
                self::assertSame($present, $schema->hasColumn($table, $column), "{$table}.{$column}");
            }
        }
    }

    /** @return array<string,mixed> */
    private function orderRow(string $uuid): array
    {
        return [
            'uuid' => $uuid,
            'tenant_uuid' => '',
            'order_number' => 'N-' . $uuid,
            'status' => 'pending_payment',
            'email' => 'buyer@example.com',
            'currency' => 'USD',
            'subtotal' => 1000,
            'discount_total' => 0,
            'shipping_total' => 0,
            'tax_total' => 100,
            'grand_total' => 1100,
        ];
    }
}
