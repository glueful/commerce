<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Database\Migrations\AddOrderPricesIncludeTax;
use Glueful\Extensions\Commerce\Schema\CommerceSchemaVerifier;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;

/**
 * Migration 026 (tax-inclusive prices design §6): `commerce_orders.prices_include_tax`,
 * NOT NULL default false, so every order placed before it reads as tax-exclusive.
 *
 * setUp() has already run every migration (026 included) against an empty SQLite database.
 */
final class OrderPricesIncludeTaxMigrationTest extends CommerceTestCase
{
    private const BASENAME = '026_AddOrderPricesIncludeTax.php';

    public function testExistingOrdersReadAsExclusive(): void
    {
        (new AddOrderPricesIncludeTax())->down($this->connection->getSchemaBuilder());
        self::assertFalse($this->connection->getSchemaBuilder()->hasColumn('commerce_orders', 'prices_include_tax'));
        $this->connection->table('commerce_orders')->insert($this->orderRow('ord026000001'));

        (new AddOrderPricesIncludeTax())->up($this->connection->getSchemaBuilder());

        $row = $this->connection->table('commerce_orders')->where('uuid', '=', 'ord026000001')->first();
        self::assertIsArray($row);
        self::assertFalse((bool) $row['prices_include_tax']);
    }

    public function testUpIsIdempotentAndDownConvergesBack(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        (new AddOrderPricesIncludeTax())->up($schema);
        self::assertTrue($schema->hasColumn('commerce_orders', 'prices_include_tax'));

        (new AddOrderPricesIncludeTax())->down($schema);
        (new AddOrderPricesIncludeTax())->down($schema);
        self::assertFalse($schema->hasColumn('commerce_orders', 'prices_include_tax'));

        (new AddOrderPricesIncludeTax())->up($schema);
        self::assertTrue($schema->hasColumn('commerce_orders', 'prices_include_tax'));
    }

    public function testVerifierProofFlipsWithTheMigration(): void
    {
        $verifier = new CommerceSchemaVerifier();

        self::assertContains(self::BASENAME, $verifier->migrationBasenames());
        self::assertTrue($verifier->verify($this->connection, self::BASENAME));

        (new AddOrderPricesIncludeTax())->down($this->connection->getSchemaBuilder());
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
        self::assertTrue($schema->hasColumn('commerce_orders', 'prices_include_tax'));

        (new AddOrderPricesIncludeTax())->down($schema);
        self::assertFalse($schema->hasColumn('commerce_orders', 'prices_include_tax'));
        // The server-lane database outlives the run: clear this test's row first and last.
        $connection->table('commerce_orders')->where('uuid', '=', 'ord026srv001')->delete();
        $connection->table('commerce_orders')->insert($this->orderRow('ord026srv001'));

        (new AddOrderPricesIncludeTax())->up($schema);
        (new AddOrderPricesIncludeTax())->up($schema);
        $row = $connection->table('commerce_orders')->where('uuid', '=', 'ord026srv001')->first();
        self::assertIsArray($row);
        self::assertFalse((bool) $row['prices_include_tax'], 'the default backfills existing rows');
        self::assertTrue((new CommerceSchemaVerifier())->verify($connection, self::BASENAME));
        $connection->table('commerce_orders')->where('uuid', '=', 'ord026srv001')->delete();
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
