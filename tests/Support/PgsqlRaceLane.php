<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Psr\Container\ContainerInterface;

/**
 * The real-PostgreSQL race lane, copied from DraftFinalizationTest's pgsql
 * block (pgConfig, migratedConnection, pgsqlContext, launchRaceChild,
 * collectRaceChild, purge) so the stock-location race tests can share it
 * without refactoring that test.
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
trait PgsqlRaceLane
{
    /**
     * Same retry config as StockWriteScopeTest (Task 2): the framework default
     * attempts, without the 500ms backoff so a replay starts at once.
     *
     * @return array<string,mixed>
     */
    private function pgConfig(): array
    {
        return [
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
            'retry' => ['max_attempts' => 3, 'backoff_base_ms' => 0],
        ];
    }

    /** @param array<string,mixed> $pgConfig */
    private function migratedConnection(array $pgConfig): Connection
    {
        $connection = new Connection($pgConfig);
        $schema = $connection->getSchemaBuilder();
        foreach (CommerceTestCase::MIGRATIONS as $migration) {
            (new $migration())->up($schema);
        }

        return $connection;
    }

    private function pgsqlContext(Connection $connection): ApplicationContext
    {
        $container = new class ($connection) implements ContainerInterface {
            public function __construct(private Connection $connection)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === 'database' || $id === Connection::class) {
                    return $this->connection;
                }

                throw new \RuntimeException("Unknown service: {$id}");
            }

            public function has(string $id): bool
            {
                return $id === 'database' || $id === Connection::class;
            }
        };

        $context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
        $context->setContainer($container);
        $context->mergeConfigDefaults('commerce', require __DIR__ . '/../../config/commerce.php');

        return $context;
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
     * @param array<string,mixed> $pgConfig
     * @param array<string,mixed> $args
     * @return array{0: resource, 1: array<int,resource>}
     */
    private function launchRaceChild(string $fixture, array $pgConfig, string $action, array $args): array
    {
        $process = proc_open(
            [
                PHP_BINARY,
                $fixture,
                json_encode($pgConfig, JSON_THROW_ON_ERROR),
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
