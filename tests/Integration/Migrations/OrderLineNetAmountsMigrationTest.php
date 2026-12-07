<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Extensions\Commerce\Database\Migrations\AddOrderLineNetAmounts;
use Glueful\Extensions\Commerce\Schema\CommerceSchemaVerifier;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;

/**
 * Migration 028: `commerce_order_lines.net_amount` and `charged_amount`, both nullable.
 *
 * setUp() has already run every migration (028 included) against an empty SQLite database.
 */
final class OrderLineNetAmountsMigrationTest extends CommerceTestCase
{
    private const BASENAME = '028_AddOrderLineNetAmounts.php';

    public function testUpIsIdempotentAndDownConvergesBack(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        (new AddOrderLineNetAmounts())->up($schema);
        foreach (AddOrderLineNetAmounts::columns() as $column) {
            self::assertTrue($schema->hasColumn('commerce_order_lines', $column), $column);
        }

        (new AddOrderLineNetAmounts())->down($schema);
        (new AddOrderLineNetAmounts())->down($schema);
        foreach (AddOrderLineNetAmounts::columns() as $column) {
            self::assertFalse($schema->hasColumn('commerce_order_lines', $column), $column);
        }

        (new AddOrderLineNetAmounts())->up($schema);
        foreach (AddOrderLineNetAmounts::columns() as $column) {
            self::assertTrue($schema->hasColumn('commerce_order_lines', $column), $column);
        }
    }

    public function testVerifierProofFlipsWithTheMigration(): void
    {
        $verifier = new CommerceSchemaVerifier();

        self::assertContains(self::BASENAME, $verifier->migrationBasenames());
        self::assertTrue($verifier->verify($this->connection, self::BASENAME));

        (new AddOrderLineNetAmounts())->down($this->connection->getSchemaBuilder());
        self::assertFalse($verifier->verify($this->connection, self::BASENAME));
    }
}
