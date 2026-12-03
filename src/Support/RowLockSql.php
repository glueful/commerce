<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Support;

/**
 * The one place that decides the locking-read clause per driver.
 *
 * PostgreSQL and MySQL take row locks: ` FOR UPDATE` for an exclusive lock, and for a shared
 * one ` FOR SHARE` on PostgreSQL and ` LOCK IN SHARE MODE` on MySQL (MySQL's ` FOR SHARE`
 * needs 8.0+; MySQL 5.7 and 8.x both accept ` LOCK IN SHARE MODE`). Every other driver gets no
 * clause: SQLite has none (appending one is a syntax error) and needs none, because a write
 * transaction holds a database-wide write lock, which is strictly stronger. It is an explicit
 * allowlist rather than a SQLite exclusion, so a future driver fails closed into the correct
 * (merely more contended) unlocked read instead of a syntax error or a silently lost lock.
 */
final class RowLockSql
{
    /** Exclusive locking read. */
    public const UPDATE = 'update';

    /** Shared locking read. */
    public const SHARE = 'share';

    private function __construct()
    {
    }

    /**
     * The clause to append to a SELECT on `$driver` for `$mode` (null: a plain read, no clause).
     *
     * @param string $driver one of the framework's `getDriverName()` values
     * @param self::UPDATE|self::SHARE|null $mode
     */
    public static function suffix(string $driver, ?string $mode): string
    {
        return match (true) {
            $mode === self::UPDATE && self::locksRows($driver) => ' FOR UPDATE',
            $mode === self::SHARE && $driver === 'pgsql' => ' FOR SHARE',
            $mode === self::SHARE && $driver === 'mysql' => ' LOCK IN SHARE MODE',
            default => '',
        };
    }

    /** ` FOR UPDATE` on PostgreSQL and MySQL, otherwise empty. */
    public static function forUpdate(string $driver): string
    {
        return self::suffix($driver, self::UPDATE);
    }

    /** Whether `$driver` takes row locks (PostgreSQL, MySQL), i.e. whether a locking read needs a clause. */
    public static function locksRows(string $driver): bool
    {
        return in_array($driver, ['pgsql', 'mysql'], true);
    }
}
