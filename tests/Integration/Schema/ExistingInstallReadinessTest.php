<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Schema;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Migrations\MigrationManager;
use Glueful\Extensions\PackageManifest;
use Glueful\Extensions\Schema\DescriptorInventory;
use Glueful\Extensions\Schema\MigrationDescriptor;
use Glueful\Extensions\Schema\ReadinessState;
use Glueful\Extensions\Schema\SchemaReadiness;
use Glueful\Extensions\Commerce\Tests\Support\ReleasedMigrations;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Services\FileFinder;
use PHPUnit\Framework\TestCase;

/**
 * Upgrading an existing install must leave Commerce schema-ready under the framework's own
 * checksum-driven readiness ({@see SchemaReadiness}), the check behind `migrate:verify` and
 * `extensions:enable`'s verify-readiness step.
 *
 * The descriptor comes from the extension's real composer manifest (a temporary host whose
 * installed.json points at this checkout), and migrations run through the framework's real
 * runner, which writes the receipts. An existing install is simulated exactly: the released
 * migrations (001-023) are applied, and their receipts are set to the checksums the release
 * shipped ({@see ReleasedMigrations}), which is what every v1.14.0 install's ledger holds.
 * Then the current checkout's pending migrations run, as `migrate:run` / `extensions:enable`
 * would run them.
 *
 * Runs on every engine. The server lanes (`COMMERCE_TEST_DB_DRIVER=pgsql|mysql`) use their own
 * scratch database, {@see self::SCRATCH_DB}, created on demand and emptied before and after each
 * test, so the shared `glueful_test` tables are never touched. On MySQL a v1.14.0 install never
 * got past 005 (its index name is too long), so the MySQL "existing install" is one stuck at
 * that failure, which recovers on upgrade.
 */
final class ExistingInstallReadinessTest extends TestCase
{
    private const SOURCE = 'glueful/commerce';
    private const SCRATCH_DB = 'glueful_test_readiness';

    private string $base;
    private Connection $connection;
    private DescriptorInventory $inventory;
    private MigrationDescriptor $descriptor;
    private MigrationManager $manager;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        $this->base = sys_get_temp_dir() . '/commerce-readiness-' . uniqid('', true);
        mkdir($this->base . '/vendor/composer', 0777, true);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
        file_put_contents($this->base . '/vendor/composer/installed.json', json_encode(['packages' => [[
            'name' => self::SOURCE,
            'type' => 'glueful-extension',
            'install-path' => $root,
            'extra' => $composer['extra'],
        ]]], JSON_UNESCAPED_SLASHES));

        $this->inventory = DescriptorInventory::fromManifest(
            new PackageManifest(new ApplicationContext($this->base)),
            (string) realpath($root . '/vendor/glueful/framework'),
            new FileFinder()
        );
        $this->descriptor = $this->inventory->bySource(self::SOURCE);

        $this->connection = $this->openConnection();
        $this->manager = $this->freshManager();
    }

    /**
     * A new framework runner on a new session over the same database, as a later `migrate:run`
     * process would have. (The session matters: the connection caches its schema builder.)
     */
    private function freshManager(): MigrationManager
    {
        $this->connection = $this->openConnection(false);
        $manager = new MigrationManager(
            $this->base . '/app-migrations',
            new FileFinder(),
            null,
            $this->connection
        );
        $manager->registerDescriptor($this->descriptor, $this->inventory->pathOf($this->descriptor));
        $manager->setGlobalSourcePolicy(static fn(): array => [self::SOURCE]);

        return $manager;
    }

    private function openConnection(bool $empty = true): Connection
    {
        $driver = ServerLane::driver();
        if ($driver === null) {
            return new Connection([
                'engine' => 'sqlite',
                'sqlite' => ['primary' => $this->base . '/db.sqlite'],
                'pooling' => ['enabled' => false],
            ]);
        }

        $config = ServerLane::config(false);
        $this->createScratchDatabase($driver, $config[$driver]);
        $config[$driver]['db'] = self::SCRATCH_DB;
        $connection = new Connection($config);
        if ($empty) {
            $this->emptyScratchDatabase($connection);
        }

        return $connection;
    }

    /** @param array<string,mixed> $server */
    private function createScratchDatabase(string $driver, array $server): void
    {
        // pgsql connects to the maintenance database to create the scratch one.
        $dsn = $driver === 'pgsql'
            ? "pgsql:host={$server['host']};port={$server['port']};dbname=postgres"
            : "mysql:host={$server['host']};port={$server['port']}";
        $pdo = new \PDO($dsn, (string) $server['user'], (string) $server['pass'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        if ($driver === 'pgsql') {
            $exists = $pdo->query("SELECT 1 FROM pg_database WHERE datname = '" . self::SCRATCH_DB . "'");
            if ($exists !== false && $exists->fetchColumn() === false) {
                $pdo->exec('CREATE DATABASE ' . self::SCRATCH_DB);
            }
        } else {
            $pdo->exec('CREATE DATABASE IF NOT EXISTS ' . self::SCRATCH_DB);
        }
    }

    /** Drops every table of the scratch database (and only of it). */
    private function emptyScratchDatabase(Connection $connection): void
    {
        $pdo = $connection->getPDO();
        if ($connection->getDriverName() === 'pgsql') {
            $schema = ServerLane::config(false)['pgsql']['schema'];
            self::assertSame(self::SCRATCH_DB, $pdo->query('SELECT current_database()')->fetchColumn());
            $pdo->exec("DROP SCHEMA IF EXISTS \"{$schema}\" CASCADE");
            $pdo->exec("CREATE SCHEMA \"{$schema}\"");

            return;
        }

        self::assertSame(self::SCRATCH_DB, $pdo->query('SELECT DATABASE()')->fetchColumn());
        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    protected function tearDown(): void
    {
        if (ServerLane::driver() !== null) {
            $this->emptyScratchDatabase($this->connection);
        }
        @unlink($this->base . '/db.sqlite');
        @unlink($this->base . '/vendor/composer/installed.json');
        @rmdir($this->base . '/vendor/composer');
        @rmdir($this->base . '/vendor');
        @rmdir($this->base);
    }

    public function testAnUpgradedV114InstallIsSchemaReady(): void
    {
        if (ServerLane::driver() === 'mysql') {
            self::markTestSkipped('A v1.14.0 MySQL install never applied 005; see the stuck-install test.');
        }
        foreach (array_keys(ReleasedMigrations::SHA256) as $basename) {
            $result = $this->manager->migrate(ReleasedMigrations::directory() . '/' . $basename);
            self::assertSame([], $result['failed'], "released migration {$basename} applies");
        }
        // The ledger a v1.14.0 install holds: the released files' checksums.
        $receipt = $this->connection->getPDO()->prepare(
            'UPDATE migrations SET checksum = ? WHERE migration = ? AND source = ?'
        );
        foreach (ReleasedMigrations::SHA256 as $basename => $released) {
            $receipt->execute([$released, $basename, self::SOURCE]);
            self::assertSame(1, $receipt->rowCount(), "{$basename} has a receipt under " . self::SOURCE);
        }

        $report = $this->manager->migrateSources([self::SOURCE]);
        $applied = array_map(static fn(array $o): string => basename($o['file']), $report->outcomes);
        self::assertSame($this->newSinceRelease(), $applied, 'the upgrade applies exactly the new ones, in order');
        foreach ($report->outcomes as $outcome) {
            self::assertSame('applied', $outcome['status'], basename($outcome['file']) . ': ' . $outcome['error']);
        }

        $readiness = new SchemaReadiness($this->connection, $this->inventory);
        self::assertSame([], $readiness->explain($this->descriptor), 'no divergence after the upgrade');
        self::assertSame(ReadinessState::Ready, $readiness->classify($this->descriptor));
    }

    /**
     * v1.14.0 on MySQL: 001-004 applied, 005 failed (index name too long) and left no receipt,
     * and nothing after it ran. Upgrading runs the new 004_Precreate migration, then 005 (its
     * table guard skips), then the rest, and the install is Ready. A new manager per step, as
     * separate `migrate:run` processes would have: the framework's cached schema builder keeps a
     * failed migration's queued operations, which a later migration in the same process re-runs.
     */
    public function testAMysqlInstallStuckAtTheOldFailureRecoversOnUpgrade(): void
    {
        if (ServerLane::driver() !== 'mysql') {
            self::markTestSkipped('The 005 failure is MySQL only (identifier length).');
        }

        $released = array_keys(ReleasedMigrations::SHA256);
        $stuck = array_slice($released, 0, 5);
        $failed = [];
        foreach ($stuck as $basename) {
            $result = $this->freshManager()->migrate(ReleasedMigrations::directory() . '/' . $basename);
            $failed = [...$failed, ...array_map('basename', $result['failed'])];
        }
        self::assertCount(1, $failed, 'only the released 005 fails on MySQL');
        self::assertStringContainsString('005_', $failed[0]);
        self::assertSame(4, (int) $this->connection->getPDO()->query(
            "SELECT COUNT(*) FROM migrations WHERE source = '" . self::SOURCE . "'"
        )->fetchColumn(), '001-004 have receipts, 005 has none');

        $report = $this->freshManager()->migrateSources([self::SOURCE]);
        foreach ($report->outcomes as $outcome) {
            self::assertSame('applied', $outcome['status'], basename($outcome['file']) . ': ' . $outcome['error']);
        }
        $applied = array_map(static fn(array $o): string => basename($o['file']), $report->outcomes);
        self::assertSame(
            array_values(array_diff($this->shipped(), array_slice($released, 0, 4))),
            $applied,
            'the upgrade applies everything not yet applied, 004_Precreate first, then 005'
        );

        $readiness = new SchemaReadiness($this->connection, $this->inventory);
        self::assertSame([], $readiness->explain($this->descriptor));
        self::assertSame(ReadinessState::Ready, $readiness->classify($this->descriptor));
    }

    public function testAFreshInstallIsSchemaReady(): void
    {
        $report = $this->manager->migrateSources([self::SOURCE]);
        $applied = array_map(static fn(array $o): string => basename($o['file']), $report->outcomes);
        self::assertSame($this->shipped(), $applied, 'every shipped migration applies, in basename order');
        foreach ($report->outcomes as $outcome) {
            self::assertSame('applied', $outcome['status'], basename($outcome['file']) . ': ' . $outcome['error']);
        }

        $readiness = new SchemaReadiness($this->connection, $this->inventory);
        self::assertSame([], $readiness->explain($this->descriptor));
        self::assertSame(ReadinessState::Ready, $readiness->classify($this->descriptor));
    }

    /** @return list<string> every shipped migration basename, in the framework's discovery order */
    private function shipped(): array
    {
        return array_map('basename', $this->inventory->filesOf($this->descriptor));
    }

    /** @return list<string> */
    private function newSinceRelease(): array
    {
        return array_values(array_diff($this->shipped(), array_keys(ReleasedMigrations::SHA256)));
    }
}
