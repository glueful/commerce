<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Database\Connection;
use Glueful\Database\Schema\Builders\SchemaBuilder;
use Glueful\Database\Schema\Interfaces\TableBuilderInterface;
use Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceDiscountTables;
use Glueful\Extensions\Commerce\Database\Migrations\PrecreateDiscountRedemptionsOnMysql;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use PHPUnit\Framework\TestCase;

/**
 * R23 / final review C1: migration 005 is released and ships byte for byte as
 * released, so it still lets the builder generate the redemption buyer unique
 * index's 72-character name. On MySQL (where that name is over the limit, so 005
 * failed and no install has it) migration 004_PrecreateDiscountRedemptionsOnMysql
 * creates the table first with the explicit short name, and 005's `hasTable`
 * guard skips it. PostgreSQL keeps the generated name its existing installs have,
 * truncated to 63 characters. SQLite stores no name for it at all (the builder
 * inlines the constraint as `UNIQUE (...)` in CREATE TABLE), so this runs on the
 * server lanes only.
 *
 * It never drops or recreates the shared `commerce_discount_redemptions` (R5):
 * another suite may be using the lane database. Instead it
 * - runs 004_Precreate... then 005, in their migration order, against a recording
 *   schema builder (the lane connection's own SQL generator, nothing executed;
 *   a table counts as existing once a recorded migration created it) and checks
 *   the CREATE TABLE they would send, so a regression is caught even on a
 *   long-lived lane; and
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
        self::assertSame(1, substr_count($ddl, 'CREATE TABLE'), 'exactly one of the two creates the table');
        self::assertStringContainsString(self::TABLE, $ddl);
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
     * The DDL that 004_Precreate... and then 005 would send for the redemptions
     * table on `$connection`'s engine on a fresh database, recorded by a schema
     * builder that executes nothing: a table exists only once a recorded
     * migration created it. 005's discounts table is left out (not this test's
     * concern).
     *
     * @return list<string>
     */
    private function recordedDdl(Connection $connection): array
    {
        $recorder = new class ($connection, $connection->getSchemaBuilder()->getSqlGenerator()) extends SchemaBuilder {
            /** @var list<string> */
            public array $recorded = [];
            /** @var array<string, true> */
            private array $created = [];
            private ?string $creating = null;

            public function hasTable(string $table): bool
            {
                return isset($this->created[$table]);
            }

            public function createTable(string $name, ?callable $callback = null): TableBuilderInterface|SchemaBuilder
            {
                $this->created[$name] = true;
                $this->creating = $name;

                return parent::createTable($name, $callback);
            }

            public function execute(): array
            {
                if ($this->creating === 'commerce_discount_redemptions') {
                    array_push($this->recorded, ...array_values($this->preview()));
                }
                $this->creating = null;
                $this->reset();

                return [];
            }
        };
        (new PrecreateDiscountRedemptionsOnMysql())->up($recorder);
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
