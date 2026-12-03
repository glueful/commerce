<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use ArrayObject;
use Glueful\Database\Execution\QueryExecutor;
use PDO;

/**
 * Statement-level test hooks on `commerce_stock_locations` (D2): the
 * framework's pre-execution query interceptors stand in for subclassing the
 * (final) StockLocationRepository. Each hook runs BEFORE the matching
 * statement executes and may throw to stand in for a database failure, or
 * write through the raw PDO (which bypasses the interceptors) to stand in for
 * a concurrent writer. Interceptors are process-wide: CommerceTestCase clears
 * them after every test; a test that does not extend it clears them itself.
 *
 * Hooks that must run AFTER a statement (on the default read) go through
 * {@see HookedStatement} on one connection's PDO instead.
 */
final class LocationStatements
{
    /** A read of one location by uuid, with or without a locking clause. */
    private const UUID_READ = '/^SELECT \* FROM commerce_stock_locations WHERE tenant_uuid = \? AND uuid = \?/';

    /** A read of the tenant default, with or without a locking clause. */
    public const DEFAULT_READ =
        '/^SELECT \* FROM commerce_stock_locations WHERE tenant_uuid = \? AND default_marker = \?/';

    /** The PLAIN (non-locking) read of the tenant default (identical to a locked one on SQLite). */
    public const PLAIN_DEFAULT_READ =
        '/^SELECT \* FROM commerce_stock_locations WHERE tenant_uuid = \? AND default_marker = \?$/';

    /** An insert of a location row. */
    private const INSERT = '/^INSERT INTO\W+commerce_stock_locations\W/i';

    /** An update of location rows. */
    private const UPDATE = '/^UPDATE\W+commerce_stock_locations\W/i';

    /** @param callable(string): void $observer receives the uuid each by-uuid read looks up */
    public static function onUuidRead(callable $observer): void
    {
        self::on(self::UUID_READ, static function (string $sql, array $bindings) use ($observer): void {
            $observer((string) $bindings[1]);
        });
    }

    /**
     * The first default read on `$pdo` after this call answers "no default",
     * as a read that ran just before a concurrent default committed would;
     * later reads answer from the database. Returns the uuid each default read
     * answered with (`null` for the missed one), in order.
     *
     * @return ArrayObject<int, string|null>
     */
    public static function missFirstDefaultRead(PDO $pdo): ArrayObject
    {
        /** @var ArrayObject<int, string|null> $answers */
        $answers = new ArrayObject();
        HookedStatement::install($pdo);
        HookedStatement::afterFetchAll(self::DEFAULT_READ, static function (array $rows) use ($answers): array {
            if (count($answers) === 0) {
                $rows = [];
            }
            $answers[] = isset($rows[0]['uuid']) ? (string) $rows[0]['uuid'] : null;

            return $rows;
        });

        return $answers;
    }

    /** @param callable(string, array<mixed>): void $hook */
    public static function beforeInsert(callable $hook): void
    {
        self::on(self::INSERT, $hook);
    }

    /** @param callable(string, array<mixed>): void $hook */
    public static function beforeUpdate(callable $hook): void
    {
        self::on(self::UPDATE, $hook);
    }

    /** @param callable(string, array<mixed>): void $hook */
    private static function on(string $pattern, callable $hook): void
    {
        QueryExecutor::addQueryInterceptorCallback(
            static function (string $sql, array $bindings) use ($pattern, $hook): void {
                if (preg_match($pattern, trim($sql)) === 1) {
                    $hook($sql, $bindings);
                }
            }
        );
    }
}
