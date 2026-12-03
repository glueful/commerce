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
 */
final class ExistingInstallReadinessTest extends TestCase
{
    private const SOURCE = 'glueful/commerce';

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

        $this->connection = new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => $this->base . '/db.sqlite'],
            'pooling' => ['enabled' => false],
        ]);
        $this->manager = new MigrationManager(
            $this->base . '/app-migrations',
            new FileFinder(),
            null,
            $this->connection
        );
        $this->manager->registerDescriptor($this->descriptor, $this->inventory->pathOf($this->descriptor));
        $this->manager->setGlobalSourcePolicy(static fn(): array => [self::SOURCE]);
    }

    protected function tearDown(): void
    {
        @unlink($this->base . '/db.sqlite');
        @unlink($this->base . '/vendor/composer/installed.json');
        @rmdir($this->base . '/vendor/composer');
        @rmdir($this->base . '/vendor');
        @rmdir($this->base);
    }

    public function testAnUpgradedV114InstallIsSchemaReady(): void
    {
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
