<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Database\Connection;
use Glueful\Database\Schema\Builders\SchemaBuilder;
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
 * It never drops or recreates the shared `commerce_discount_redemptions` (R5):
 * another suite may be using the lane database. Instead it
 * - runs migration 005 against a recording schema builder (the lane connection's
 *   own SQL generator, nothing executed) and checks the CREATE TABLE it would
 *   send, so a regression in 005 is caught even on a long-lived lane; and
 * - reads the index names of the lane's existing table, so the engine's real
 *   naming (PostgreSQL's 63-character truncation) is checked too. A lane
 *   database migrated by a build between f49d660 and R23 has the explicit name
 *   on PostgreSQL; this check then fails and says so, and that table must be
 *   recreated once by hand.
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

        $ddl = implode("\n", $this->recordedDdl($connection));
        self::assertStringContainsString(self::TABLE, $ddl, 'the recorder saw 005 create the table');
        if ($driver === 'mysql') {
            self::assertStringContainsString(self::EXPLICIT, $ddl);
            self::assertStringNotContainsString(self::GENERATED, $ddl);
        } else {
            self::assertStringNotContainsString(self::EXPLICIT, $ddl);
            self::assertStringContainsString(self::GENERATED, $ddl);
        }

        self::assertTrue(
            $connection->getSchemaBuilder()->hasTable(self::TABLE),
            'migrating the lane creates the table (' . CreateCommerceDiscountTables::class . ')'
        );

        $names = $this->indexNames($connection->getPDO(), $driver);

        if ($driver === 'mysql') {
            self::assertContains(self::EXPLICIT, $names);
            self::assertNotContains(self::GENERATED, $names);

            return;
        }

        self::assertNotContains(
            self::EXPLICIT,
            $names,
            'this lane database was migrated before R23; recreate ' . self::TABLE . ' once'
        );
        self::assertContains(substr(self::GENERATED, 0, 63), $names);
    }

    /**
     * The DDL migration 005 would send on `$connection`'s engine, recorded by a
     * schema builder that reports no table as existing and executes nothing.
     *
     * @return list<string>
     */
    private function recordedDdl(Connection $connection): array
    {
        $recorder = new class ($connection, $connection->getSchemaBuilder()->getSqlGenerator()) extends SchemaBuilder {
            /** @var list<string> */
            public array $recorded = [];

            public function hasTable(string $table): bool
            {
                return false;
            }

            public function execute(): array
            {
                array_push($this->recorded, ...array_values($this->preview()));
                $this->reset();

                return [];
            }
        };
        (new CreateCommerceDiscountTables())->up($recorder);

        return $recorder->recorded;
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
