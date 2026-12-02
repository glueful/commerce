<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Locking-read SQL per driver (stock locations A10). MySQL's ` FOR SHARE`
 * needs 8.0+, so the shared lock is ` LOCK IN SHARE MODE` there (MySQL 5.7,
 * 8.x and MariaDB); pgsql keeps ` FOR SHARE`; SQLite takes no suffix.
 *
 * No MySQL server is available to the suite, so the repository's real reads
 * run against SQLite through a connection that REPORTS another driver name:
 * a recording PDO captures the exact SQL the repository prepared, then strips
 * the suffix SQLite cannot parse before executing it.
 */
final class StockLocationLockSuffixTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, string}> */
    public static function suffixes(): iterable
    {
        yield 'pgsql update' => ['pgsql', StockLocationRepository::LOCK_UPDATE, ' FOR UPDATE'];
        yield 'pgsql share' => ['pgsql', StockLocationRepository::LOCK_SHARE, ' FOR SHARE'];
        yield 'mysql update' => ['mysql', StockLocationRepository::LOCK_UPDATE, ' FOR UPDATE'];
        yield 'mysql share' => ['mysql', StockLocationRepository::LOCK_SHARE, ' LOCK IN SHARE MODE'];
        yield 'sqlite update' => ['sqlite', StockLocationRepository::LOCK_UPDATE, ''];
        yield 'sqlite share' => ['sqlite', StockLocationRepository::LOCK_SHARE, ''];
        yield 'pgsql plain' => ['pgsql', null, ''];
        yield 'mysql plain' => ['mysql', null, ''];
    }

    /** @dataProvider suffixes */
    public function testLockSuffixPerDriver(string $driver, ?string $mode, string $expected): void
    {
        self::assertSame($expected, StockLocationRepository::lockSuffix($driver, $mode));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function drivers(): iterable
    {
        yield 'mysql' => ['mysql', ['share' => ' LOCK IN SHARE MODE', 'update' => ' FOR UPDATE']];
        yield 'pgsql' => ['pgsql', ['share' => ' FOR SHARE', 'update' => ' FOR UPDATE']];
        yield 'sqlite' => ['sqlite', ['share' => '', 'update' => '']];
    }

    /**
     * @dataProvider drivers
     * @param array<string, string> $expected
     */
    public function testRepositoryReadsCarryTheDriversLockSuffix(string $driver, array $expected): void
    {
        $connection = new class ($driver) extends Connection {
            private ?RecordingSqlitePdo $recording = null;

            public function __construct(private string $reportedDriver)
            {
                parent::__construct([
                    'engine' => 'sqlite',
                    'sqlite' => ['primary' => ':memory:'],
                    'pooling' => ['enabled' => false],
                ]);
            }

            public function getDriverName(): string
            {
                return $this->reportedDriver;
            }

            public function getPDO(): \PDO
            {
                return $this->recording ??= new RecordingSqlitePdo();
            }
        };
        $pdo = $connection->getPDO();
        self::assertInstanceOf(RecordingSqlitePdo::class, $pdo);
        $pdo->exec(
            'CREATE TABLE commerce_stock_locations (uuid TEXT, tenant_uuid TEXT, code TEXT, status TEXT, '
                . 'default_marker INTEGER, revision INTEGER, address TEXT)'
        );
        $pdo->exec(
            "INSERT INTO commerce_stock_locations VALUES ('loc1', 't', 'MAIN', 'active', 1, 0, NULL)"
        );

        $context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
        $context->setContainer(new class ($connection) implements ContainerInterface {
            public function __construct(private Connection $connection)
            {
            }

            public function get(string $id): mixed
            {
                return $this->connection;
            }

            public function has(string $id): bool
            {
                return $id === 'database' || $id === Connection::class;
            }
        });

        $repository = new StockLocationRepository();
        $reads = [
            'find' => [fn (): ?array => $repository->find($context, 't', 'loc1'), ''],
            'findForShare' => [fn (): ?array => $repository->findForShare($context, 't', 'loc1'), $expected['share']],
            'findDefaultForShare' => [
                fn (): ?array => $repository->findDefaultForShare($context, 't'),
                $expected['share'],
            ],
            'findForUpdate' => [
                fn (): ?array => $repository->findForUpdate($context, 't', 'loc1'),
                $expected['update'],
            ],
            'findDefault(forUpdate)' => [
                fn (): ?array => $repository->findDefault($context, 't', forUpdate: true),
                $expected['update'],
            ],
        ];

        foreach ($reads as $label => [$read, $suffix]) {
            $pdo->prepared = [];
            $row = $read();

            self::assertSame('loc1', $row['uuid'] ?? null, "{$label} returned the row");
            self::assertCount(1, $pdo->prepared, "{$label} prepared one statement");
            self::assertStringStartsWith('SELECT * FROM commerce_stock_locations WHERE ', $pdo->prepared[0]);
            if ($suffix === '') {
                self::assertStringEndsWith('?', $pdo->prepared[0], "{$label} has no lock suffix");
            } else {
                self::assertStringEndsWith('?' . $suffix, $pdo->prepared[0], "{$label} on {$driver}");
            }
        }
    }
}

/**
 * SQLite PDO that records every prepared statement, then removes the
 * pgsql/mysql locking suffixes SQLite cannot parse.
 */
final class RecordingSqlitePdo extends \PDO
{
    /** @var list<string> */
    public array $prepared = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->prepared[] = $query;

        return parent::prepare(
            str_replace([' LOCK IN SHARE MODE', ' FOR SHARE', ' FOR UPDATE'], '', $query),
            $options
        );
    }
}
