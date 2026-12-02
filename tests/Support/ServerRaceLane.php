<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;

/**
 * The real-server race lane (PostgreSQL or MySQL, see {@see ServerLane}),
 * first copied from DraftFinalizationTest's pgsql block so the
 * stock-location race tests could share it without refactoring that test.
 *
 * Use it only from a {@see CommerceTestCase}: it migrates with
 * `CommerceTestCase::MIGRATIONS` (the full live list, migration 024
 * included). Every connection, the parent's and each child's (the children
 * receive this same config as argv), has the framework's transaction retry
 * enabled, so a deadlock victim is replayed by its OUTERMOST
 * `Connection::transaction()` (stock locations spec §7.0, §7.6).
 *
 * The lane runs against a shared database: every fixture lives under its
 * own tenant and {@see self::purgeStockTenant()} is scoped to it.
 */
trait ServerRaceLane
{
    /**
     * The lane's config with the framework default attempts and no backoff
     * (same as StockWriteScopeTest). Skips the test when no server lane is set.
     *
     * @return array<string,mixed>
     */
    private function laneConfig(): array
    {
        return ServerLane::config();
    }

    /** @param array<string,mixed> $config */
    private function migratedConnection(array $config): Connection
    {
        $connection = new Connection($config);
        $schema = $connection->getSchemaBuilder();
        foreach (CommerceTestCase::MIGRATIONS as $migration) {
            (new $migration())->up($schema);
        }

        return $connection;
    }

    private function laneContext(Connection $connection): ApplicationContext
    {
        return ServerLane::context($connection);
    }

    /** Removes every stock-location fixture row of `$tenant`. */
    private function purgeStockTenant(Connection $connection, string $tenant): void
    {
        foreach (
            [
                'commerce_stock_transfers',
                'commerce_stock_movements',
                'commerce_stock_levels',
                'commerce_stock',
                'commerce_stock_locations',
            ] as $table
        ) {
            $connection->table($table)->where('tenant_uuid', '=', $tenant)->delete();
        }
    }

    /**
     * @param array<string,mixed> $config
     * @param array<string,mixed> $args
     * @return array{0: resource, 1: array<int,resource>}
     */
    private function launchRaceChild(string $fixture, array $config, string $action, array $args): array
    {
        $process = proc_open(
            [
                PHP_BINARY,
                $fixture,
                json_encode($config, JSON_THROW_ON_ERROR),
                $action,
                json_encode($args, JSON_THROW_ON_ERROR),
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * @param array{0: resource, 1: array<int,resource>} $handle
     * @return array<string,mixed>
     */
    private function collectRaceChild(array $handle): array
    {
        [$process, $pipes] = $handle;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $result = json_decode(trim((string) $stdout), true);
        self::assertIsArray($result, "subprocess produced no parseable result. stderr: {$stderr}");

        return $result;
    }
}
