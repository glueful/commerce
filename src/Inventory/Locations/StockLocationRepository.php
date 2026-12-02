<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory\Locations;

use Glueful\Bootstrap\ApplicationContext;

/**
 * Owns all access to `commerce_stock_locations` (stock locations spec §6.1).
 * Every method is tenant-scoped; `default_marker` is `1` on the tenant's
 * default location and NULL otherwise.
 */
final class StockLocationRepository
{
    /** Exclusive locking read: ` FOR UPDATE` on pgsql and mysql. */
    public const LOCK_UPDATE = 'update';

    /**
     * Shared locking read: ` FOR SHARE` on pgsql, ` LOCK IN SHARE MODE` on mysql
     * (accepted by MySQL 5.7, 8.x and MariaDB; MySQL's ` FOR SHARE` needs 8.0+).
     */
    public const LOCK_SHARE = 'share';

    /**
     * @return array<string,mixed>|null
     */
    public function find(ApplicationContext $context, string $tenant, string $uuid): ?array
    {
        return $this->read($context, 'tenant_uuid = ? AND uuid = ?', [$tenant, $uuid], null);
    }

    /**
     * Locking read (`FOR UPDATE` on pgsql/mysql; SQLite serializes writers).
     *
     * @return array<string,mixed>|null
     */
    public function findForUpdate(ApplicationContext $context, string $tenant, string $uuid): ?array
    {
        return $this->read($context, 'tenant_uuid = ? AND uuid = ?', [$tenant, $uuid], self::LOCK_UPDATE);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function findDefault(ApplicationContext $context, string $tenant, bool $forUpdate = false): ?array
    {
        return $this->read(
            $context,
            'tenant_uuid = ? AND default_marker = ?',
            [$tenant, 1],
            $forUpdate ? self::LOCK_UPDATE : null
        );
    }

    /**
     * The tenant's location holding `$code`, by a SHARED locking read (a current
     * read, so MySQL REPEATABLE READ cannot answer from an older snapshot): used
     * to confirm that a unique violation really was a code collision.
     *
     * @return array<string,mixed>|null
     */
    public function findByCodeForShare(ApplicationContext $context, string $tenant, string $code): ?array
    {
        return $this->read($context, 'tenant_uuid = ? AND code = ?', [$tenant, $code], self::LOCK_SHARE);
    }

    /**
     * Shared locking read of the tenant default ({@see self::LOCK_SHARE}). A
     * current read that holds the row against a concurrent `FOR UPDATE`
     * (makeDefault) until commit, while other shared readers proceed. SQLite
     * serializes writers, so it adds no suffix there.
     *
     * @return array<string,mixed>|null
     */
    public function findDefaultForShare(ApplicationContext $context, string $tenant): ?array
    {
        return $this->read($context, 'tenant_uuid = ? AND default_marker = ?', [$tenant, 1], self::LOCK_SHARE);
    }

    /**
     * Shared locking read of one location ({@see self::LOCK_SHARE}), for a
     * receipt checking its destination is active (spec §7.6): held to commit,
     * so a concurrent archive (`FOR UPDATE`) waits for the receipt, and a
     * receipt that waited on an archive sees the archived row. Shared, so
     * receipts at one location do not block one another.
     *
     * @return array<string,mixed>|null
     */
    public function findForShare(ApplicationContext $context, string $tenant, string $uuid): ?array
    {
        return $this->read($context, 'tenant_uuid = ? AND uuid = ?', [$tenant, $uuid], self::LOCK_SHARE);
    }

    /**
     * The locking-read suffix for `$driver`: empty on SQLite (it serializes
     * writers) and on any other driver; see {@see self::LOCK_UPDATE} and
     * {@see self::LOCK_SHARE} for pgsql/mysql.
     *
     * @param self::LOCK_*|null $mode
     */
    public static function lockSuffix(string $driver, ?string $mode): string
    {
        return match (true) {
            $mode === self::LOCK_UPDATE && in_array($driver, ['pgsql', 'mysql'], true) => ' FOR UPDATE',
            $mode === self::LOCK_SHARE && $driver === 'pgsql' => ' FOR SHARE',
            $mode === self::LOCK_SHARE && $driver === 'mysql' => ' LOCK IN SHARE MODE',
            default => '',
        };
    }

    /**
     * @param array<string,mixed> $row
     */
    public function insert(ApplicationContext $context, array $row): void
    {
        if (isset($row['address']) && is_array($row['address'])) {
            $row['address'] = json_encode($row['address'], JSON_THROW_ON_ERROR);
        }

        db($context)->table('commerce_stock_locations')->insert($row);
    }

    /**
     * Affected-row-checked revision claim: applies `$changes`, bumps the
     * revision and returns false when the revision no longer matches.
     * `$changes` keys are internal column names, never request input.
     *
     * @param array<string,mixed> $changes
     */
    public function updateGuarded(
        ApplicationContext $context,
        string $tenant,
        string $uuid,
        int $revision,
        array $changes,
    ): bool {
        if (isset($changes['address']) && is_array($changes['address'])) {
            $changes['address'] = json_encode($changes['address'], JSON_THROW_ON_ERROR);
        }

        $assignments = [];
        $bindings = [];
        foreach ($changes as $column => $value) {
            $assignments[] = "{$column} = ?";
            $bindings[] = $value;
        }
        $assignments[] = 'revision = revision + 1';
        $assignments[] = 'updated_at = ?';
        $bindings[] = db($context)->getDriver()->formatDateTime();
        array_push($bindings, $tenant, $uuid, $revision);

        $affected = db($context)->table('commerce_stock_locations')->executeModification(
            'UPDATE commerce_stock_locations SET ' . implode(', ', $assignments)
                . ' WHERE tenant_uuid = ? AND uuid = ? AND revision = ?',
            $bindings
        );

        return $affected > 0;
    }

    /**
     * @return array{items: list<array<string,mixed>>, total: int}
     */
    public function paginate(
        ApplicationContext $context,
        string $tenant,
        ?string $status,
        int $page,
        int $perPage,
    ): array {
        $count = db($context)->table('commerce_stock_locations')->where('tenant_uuid', '=', $tenant);
        $rows = db($context)->table('commerce_stock_locations')->where('tenant_uuid', '=', $tenant);

        if ($status !== null) {
            $count->where('status', '=', $status);
            $rows->where('status', '=', $status);
        }

        $items = $rows->orderBy('created_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($perPage)
            ->offset(max(0, $page - 1) * $perPage)
            ->get();

        return [
            'items' => array_map(fn (array $row): array => $this->decode($row), array_values($items)),
            'total' => (int) $count->count(),
        ];
    }

    /** Total units held at the location across every variant. */
    public function unitsHeld(ApplicationContext $context, string $tenant, string $uuid): int
    {
        $row = db($context)->table('commerce_stock_levels')->executeRawFirst(
            'SELECT COALESCE(SUM(quantity), 0) AS held FROM commerce_stock_levels '
                . 'WHERE tenant_uuid = ? AND location_uuid = ?',
            [$tenant, $uuid]
        );

        return (int) ($row['held'] ?? 0);
    }

    /**
     * @param list<mixed> $bindings
     * @param self::LOCK_*|null $lockMode see {@see self::lockSuffix()}
     * @return array<string,mixed>|null
     */
    private function read(ApplicationContext $context, string $where, array $bindings, ?string $lockMode): ?array
    {
        $lock = self::lockSuffix(db($context)->getDriverName(), $lockMode);

        $row = db($context)->table('commerce_stock_locations')->executeRawFirst(
            "SELECT * FROM commerce_stock_locations WHERE {$where}{$lock}",
            $bindings
        );

        return $row === null ? null : $this->decode($row);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function decode(array $row): array
    {
        if (isset($row['address']) && is_string($row['address']) && $row['address'] !== '') {
            $decoded = json_decode($row['address'], true);
            $row['address'] = is_array($decoded) ? $decoded : null;
        }

        return $row;
    }
}
