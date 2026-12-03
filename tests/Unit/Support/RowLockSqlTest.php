<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Support;

use Glueful\Extensions\Commerce\Support\RowLockSql;
use PHPUnit\Framework\TestCase;

/**
 * F8: the single locking-read decision every repository now uses. The clauses are exactly the
 * ones each copy used to spell out: ` FOR UPDATE` on pgsql and mysql only, ` FOR SHARE` /
 * ` LOCK IN SHARE MODE` for a shared lock, nothing on SQLite or an unknown driver.
 */
final class RowLockSqlTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, bool}> */
    public static function drivers(): iterable
    {
        yield 'pgsql' => ['pgsql', ' FOR UPDATE', ' FOR SHARE', true];
        yield 'mysql' => ['mysql', ' FOR UPDATE', ' LOCK IN SHARE MODE', true];
        yield 'sqlite' => ['sqlite', '', '', false];
        yield 'unknown driver fails closed' => ['sqlsrv', '', '', false];
    }

    /** @dataProvider drivers */
    public function testClausesPerDriver(string $driver, string $update, string $share, bool $locks): void
    {
        self::assertSame($update, RowLockSql::forUpdate($driver));
        self::assertSame($update, RowLockSql::suffix($driver, RowLockSql::UPDATE));
        self::assertSame($share, RowLockSql::suffix($driver, RowLockSql::SHARE));
        self::assertSame('', RowLockSql::suffix($driver, null));
        self::assertSame($locks, RowLockSql::locksRows($driver));
    }
}
