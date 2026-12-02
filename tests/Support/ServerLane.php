<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;

/**
 * The real-server test lane (`COMMERCE_TEST_DB_DRIVER=pgsql` or `=mysql`),
 * shared by every server-lane test of the stock-locations feature so one test
 * body runs on PostgreSQL and on MySQL.
 *
 * Configuration (the framework's Connection keys: host, port, db, user, pass,
 * plus `schema` on pgsql):
 * - pgsql: `DB_PGSQL_HOST` (127.0.0.1), `DB_PGSQL_PORT` (5432),
 *   `DB_PGSQL_DATABASE` (glueful_test), `DB_PGSQL_USERNAME` (postgres),
 *   `DB_PGSQL_PASSWORD` (empty), `DB_PGSQL_SCHEMA` (public);
 * - mysql: `DB_MYSQL_HOST` (127.0.0.1), `DB_MYSQL_PORT` (3306),
 *   `DB_MYSQL_DATABASE` (glueful_test), `DB_MYSQL_USERNAME` (root),
 *   `DB_MYSQL_PASSWORD` (empty).
 *
 * The database is shared: every fixture lives under its own tenant and is
 * purged by tenant.
 */
final class ServerLane
{
    /** The lane's driver, or null when no server lane is selected. */
    public static function driver(): ?string
    {
        $driver = getenv('COMMERCE_TEST_DB_DRIVER');

        return in_array($driver, ['pgsql', 'mysql'], true) ? $driver : null;
    }

    /** The lane's driver; skips the calling test when no server lane is selected. */
    public static function requireDriver(): string
    {
        return self::driver()
            ?? Assert::markTestSkipped('Requires a server test lane (COMMERCE_TEST_DB_DRIVER=pgsql or mysql).');
    }

    /**
     * Connection config for the lane. `$retry`: the framework's default retry
     * attempts without the 500ms backoff, so a deadlock victim's outermost
     * `Connection::transaction()` replays at once (spec §7.0, §7.6).
     *
     * @return array<string,mixed>
     */
    public static function config(bool $retry = true): array
    {
        $driver = self::requireDriver();

        $config = [
            'engine' => $driver,
            $driver => $driver === 'pgsql'
                ? [
                    'host' => getenv('DB_PGSQL_HOST') ?: '127.0.0.1',
                    'port' => (int) (getenv('DB_PGSQL_PORT') ?: 5432),
                    'db' => getenv('DB_PGSQL_DATABASE') ?: 'glueful_test',
                    'user' => getenv('DB_PGSQL_USERNAME') ?: 'postgres',
                    'pass' => getenv('DB_PGSQL_PASSWORD') ?: '',
                    'schema' => getenv('DB_PGSQL_SCHEMA') ?: 'public',
                ]
                : [
                    'host' => getenv('DB_MYSQL_HOST') ?: '127.0.0.1',
                    'port' => (int) (getenv('DB_MYSQL_PORT') ?: 3306),
                    'db' => getenv('DB_MYSQL_DATABASE') ?: 'glueful_test',
                    'user' => getenv('DB_MYSQL_USERNAME') ?: 'root',
                    'pass' => getenv('DB_MYSQL_PASSWORD') ?: '',
                ],
            'pooling' => ['enabled' => false],
        ];
        if ($retry) {
            $config['retry'] = ['max_attempts' => 3, 'backoff_base_ms' => 0];
        }

        return $config;
    }

    /** A fresh session (its own PDO) to the lane's database. */
    public static function connection(bool $retry = true): Connection
    {
        return new Connection(self::config($retry));
    }

    /** A fresh session with every migration in `CommerceTestCase::MIGRATIONS` applied (idempotent). */
    public static function migratedConnection(bool $retry = true): Connection
    {
        $connection = self::connection($retry);
        $schema = $connection->getSchemaBuilder();
        foreach (self::migrations() as $migration) {
            (new $migration())->up($schema);
        }

        return $connection;
    }

    /** Removes every stock-location fixture row of `$tenant` (the lane database is shared). */
    public static function purgeStockTenant(Connection $connection, string $tenant): void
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
     * Tries to lock the rows `$select` (a SELECT with no locking clause) reads,
     * from `$other`, without waiting for another session's lock: `NOWAIT`
     * where the engine has it, otherwise a 1 second lock wait (MySQL 5.7 has
     * no NOWAIT, and 8.0 takes none after `LOCK IN SHARE MODE`). True when
     * exactly one row was locked, false when it is held elsewhere. The probe's
     * transaction is rolled back either way.
     *
     * @param list<mixed> $params
     */
    public static function tryLock(Connection $other, string $select, array $params, bool $exclusive = true): bool
    {
        $pdo = $other->getPDO();
        if ($other->getDriverName() === 'pgsql') {
            $clause = $exclusive ? ' FOR UPDATE NOWAIT' : ' FOR SHARE NOWAIT';
        } elseif ($exclusive && !self::isMysql57($other)) {
            $clause = ' FOR UPDATE NOWAIT';
        } else {
            $clause = $exclusive ? ' FOR UPDATE' : ' LOCK IN SHARE MODE';
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        }

        $pdo->beginTransaction();
        try {
            $probe = $pdo->prepare($select . $clause);
            $probe->execute($params);

            return count($probe->fetchAll()) === 1;
        } catch (\PDOException $e) {
            // 55P03 (pgsql NOWAIT), 3572 (MySQL 8.0 NOWAIT), 1205 (MySQL lock wait timeout).
            if (in_array((string) ($e->errorInfo[1] ?? ''), ['3572', '1205'], true) || $e->getCode() === '55P03') {
                return false;
            }

            throw $e;
        } finally {
            $pdo->rollBack();
        }
    }

    /** An application context whose `database` service is `$connection`. */
    public static function context(Connection $connection): ApplicationContext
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

    /**
     * Sessions of this database (other than `$connection`'s own) currently
     * blocked on a row/table lock: `pg_stat_activity` on PostgreSQL,
     * `information_schema.INNODB_TRX` (state `LOCK WAIT`) joined to the
     * processlist on MySQL (5.7 and 8.0; performance_schema is not required).
     */
    public static function sessionsWaitingOnLocks(Connection $connection): int
    {
        $sql = $connection->getDriverName() === 'pgsql'
            ? "SELECT COUNT(*) AS n FROM pg_stat_activity WHERE datname = current_database() "
                . "AND wait_event_type = 'Lock' AND pid <> pg_backend_pid()"
            : "SELECT COUNT(*) AS n FROM information_schema.INNODB_TRX t "
                . "JOIN information_schema.PROCESSLIST p ON p.ID = t.trx_mysql_thread_id "
                . "WHERE t.trx_state = 'LOCK WAIT' AND p.DB = DATABASE() "
                . "AND t.trx_mysql_thread_id <> CONNECTION_ID()";

        $row = $connection->getPDO()->query($sql)->fetch(\PDO::FETCH_ASSOC);

        return (int) ($row['n'] ?? 0);
    }

    /** MySQL before 8.0 (no `NOWAIT`). */
    public static function isMysql57(Connection $connection): bool
    {
        return $connection->getDriverName() === 'mysql'
            && version_compare((string) $connection->getPDO()->getAttribute(\PDO::ATTR_SERVER_VERSION), '8.0.0', '<');
    }

    /**
     * Polls until `$expected` other sessions wait on a lock, up to `$timeoutS`;
     * returns the last count seen. Every 150ms: InnoDB refills its
     * `INNODB_TRX` cache only when it was last read more than 0.1s earlier,
     * so polling faster than that keeps reading the same stale answer.
     */
    public static function awaitWaitingSessions(Connection $connection, int $expected, float $timeoutS = 3.0): int
    {
        $deadline = microtime(true) + $timeoutS;
        do {
            $waiting = self::sessionsWaitingOnLocks($connection);
            if ($waiting >= $expected) {
                return $waiting;
            }
            usleep(150_000);
        } while (microtime(true) < $deadline);

        return $waiting;
    }

    /** @return list<class-string> */
    private static function migrations(): array
    {
        $constant = new \ReflectionClassConstant(CommerceTestCase::class, 'MIGRATIONS');

        /** @var list<class-string> */
        return $constant->getValue();
    }
}
