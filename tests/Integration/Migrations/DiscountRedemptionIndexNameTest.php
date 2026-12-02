<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceDiscountTables;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use PHPUnit\Framework\TestCase;

/**
 * R23: migration 005 is released, so only MySQL (where the generated 72-character
 * name made 005 fail, so no install has it) gets the explicit short name for the
 * redemption buyer unique index. PostgreSQL keeps the generated name its existing
 * installs have, truncated to 63 characters. SQLite stores no name for it at all
 * (the builder inlines the constraint as `UNIQUE (...)` in CREATE TABLE), so this
 * runs on the server lanes only.
 *
 * It drops and recreates `commerce_discount_redemptions` in the lane's test
 * database, so a lane database migrated before R23 is repaired too.
 */
final class DiscountRedemptionIndexNameTest extends TestCase
{
    private const TABLE = 'commerce_discount_redemptions';
    private const EXPLICIT = 'commerce_discount_redemptions_buyer_unique';
    private const GENERATED = 'commerce_discount_redemptions_tenant_uuid_discount_uuid_buyer_key_unique';

    public function testBuyerUniqueIndexIsNamedExplicitlyOnlyOnMysql(): void
    {
        $driver = ServerLane::requireDriver();
        $connection = ServerLane::migratedConnection();
        $schema = $connection->getSchemaBuilder();
        $schema->dropTableIfExists(self::TABLE);
        (new CreateCommerceDiscountTables())->up($schema);

        $names = $this->indexNames($connection->getPDO(), $driver);

        if ($driver === 'mysql') {
            self::assertContains(self::EXPLICIT, $names);
            self::assertNotContains(self::GENERATED, $names);

            return;
        }

        self::assertNotContains(self::EXPLICIT, $names);
        self::assertContains(substr(self::GENERATED, 0, 63), $names);
    }

    /** @return list<string> */
    private function indexNames(\PDO $pdo, string $driver): array
    {
        $statement = $pdo->prepare($driver === 'pgsql'
            ? 'SELECT indexname FROM pg_indexes WHERE tablename = ?'
            : 'SELECT DISTINCT index_name FROM information_schema.statistics '
                . 'WHERE table_schema = DATABASE() AND table_name = ?');
        $statement->execute([self::TABLE]);

        return array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }
}
