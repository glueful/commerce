<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Extensions\Commerce\Support\RowLockSql;
use Glueful\Helpers\Utils;

/**
 * Per-location level storage (`commerce_stock_levels`) for
 * {@see StockRepository}, split out of it unchanged (batch D, D1): the guarded
 * level claim, the add-or-create of a level row with its savepoint-guarded
 * insert, the level reads used by adoption and moves, and the per-location
 * breakdown readers. It holds no policy: which location, when to adopt, the
 * tenant total, lock order and transaction boundaries all stay with
 * {@see StockRepository}, the single write chokepoint, which is its only
 * writer. The writes here run inside the caller's
 * {@see StockWriteScope::run()} exactly as they did as private methods there.
 *
 * @internal
 */
final class StockLevelStore
{
    /**
     * Per-location breakdown of one variant, ordered by location code.
     *
     * @return list<array{location_uuid: string, quantity: int}>
     */
    public function levels(ApplicationContext $context, string $tenant, string $variantUuid): array
    {
        return $this->levelsForVariants($context, $tenant, [$variantUuid])[$variantUuid];
    }

    /**
     * Batched {@see self::levels()}: one query for a page of variants. Every
     * requested variant is a key; one without level rows (untracked, or not
     * yet adopted) maps to an empty list. A level whose location row is
     * missing is still listed (after the coded ones) rather than hidden.
     *
     * @param list<string> $variantUuids
     * @return array<string,list<array{location_uuid: string, quantity: int}>>
     */
    public function levelsForVariants(ApplicationContext $context, string $tenant, array $variantUuids): array
    {
        if ($variantUuids === []) {
            return [];
        }

        $grouped = array_fill_keys($variantUuids, []);
        $placeholders = implode(', ', array_fill(0, count($grouped), '?'));

        $rows = db($context)->table('commerce_stock_levels')->executeRaw(
            <<<SQL
SELECT l.variant_uuid AS variant_uuid, l.location_uuid AS location_uuid, l.quantity AS quantity
FROM commerce_stock_levels l
LEFT JOIN commerce_stock_locations loc ON loc.tenant_uuid = l.tenant_uuid AND loc.uuid = l.location_uuid
WHERE l.tenant_uuid = ? AND l.variant_uuid IN ({$placeholders})
ORDER BY l.variant_uuid ASC, CASE WHEN loc.code IS NULL THEN 1 ELSE 0 END ASC, loc.code ASC, l.location_uuid ASC
SQL,
            [$tenant, ...array_map('strval', array_keys($grouped))]
        );

        foreach ($rows as $row) {
            $grouped[(string) $row['variant_uuid']][] = [
                'location_uuid' => (string) $row['location_uuid'],
                'quantity' => (int) $row['quantity'],
            ];
        }

        return $grouped;
    }

    /** Guarded level claim; returns the affected row count (0 = location short or no row). */
    public function takeFromLevel(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        string $locationUuid,
        int $quantity
    ): int {
        return db($context)->table('commerce_stock_levels')->executeModification(
            <<<'SQL'
UPDATE commerce_stock_levels
SET quantity = quantity - ?, updated_at = ?
WHERE tenant_uuid = ? AND variant_uuid = ? AND location_uuid = ? AND quantity >= ?
SQL,
            [$quantity, $this->now($context), $tenant, $variantUuid, $locationUuid, $quantity]
        );
    }

    /** Adds to the level, creating the row at `$quantity` when the location has none yet. */
    public function addToLevel(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        string $locationUuid,
        int $quantity
    ): void {
        $sql = <<<'SQL'
UPDATE commerce_stock_levels
SET quantity = quantity + ?, updated_at = ?
WHERE tenant_uuid = ? AND variant_uuid = ? AND location_uuid = ?
SQL;
        $bindings = [$quantity, $this->now($context), $tenant, $variantUuid, $locationUuid];

        if (db($context)->table('commerce_stock_levels')->executeModification($sql, $bindings) > 0) {
            return;
        }
        if ($this->createLevel($context, $tenant, $variantUuid, $locationUuid, $quantity)) {
            return;
        }
        // A concurrent writer created the row first; it now exists and is locked by us.
        if (db($context)->table('commerce_stock_levels')->executeModification($sql, $bindings) === 0) {
            throw new \LogicException('Stock level row is missing after it was created.');
        }
    }

    /**
     * Savepoint-guarded level insert (spec §7.0 duplicate handling). Returns
     * false when a concurrent writer already holds the row, re-read with a
     * locking read; rethrows a violation that is not that duplicate.
     *
     * Two scopes: the insert runs in an inner `run()`, so a duplicate is undone
     * at the inner savepoint and caught inside the outer `run()`, where the
     * re-read happens. Standalone, the outer `run()`'s framework transaction
     * therefore commits normally instead of logging "Transaction failed", and
     * the re-read runs inside it.
     */
    public function createLevel(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        string $locationUuid,
        int $quantity
    ): bool {
        $now = $this->now($context);

        return (bool) StockWriteScope::run($context, function () use (
            $context,
            $tenant,
            $variantUuid,
            $locationUuid,
            $quantity,
            $now
        ): bool {
            try {
                StockWriteScope::run($context, function () use (
                    $context,
                    $tenant,
                    $variantUuid,
                    $locationUuid,
                    $quantity,
                    $now
                ): void {
                    db($context)->table('commerce_stock_levels')->insert([
                        'uuid' => Utils::generateNanoID(),
                        'tenant_uuid' => $tenant,
                        'variant_uuid' => $variantUuid,
                        'location_uuid' => $locationUuid,
                        'quantity' => $quantity,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                });

                return true;
            } catch (ConstraintViolationException $violation) {
                // Parent class on purpose: SQLite reports a duplicate as the bare
                // constraint code (see DraftAttemptRepository). The inner savepoint is
                // already rolled back.
                if ($this->levelRow($context, $tenant, $variantUuid, $locationUuid, true) === null) {
                    throw $violation;
                }

                return false;
            }
        });
    }

    /**
     * @return array<string,mixed>|null
     */
    public function levelRow(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        string $locationUuid,
        bool $forUpdate
    ): ?array {
        $lock = $forUpdate ? $this->lockClause($context) : '';

        return db($context)->table('commerce_stock_levels')->executeRawFirst(
            'SELECT quantity FROM commerce_stock_levels '
                . "WHERE tenant_uuid = ? AND variant_uuid = ? AND location_uuid = ?{$lock}",
            [$tenant, $variantUuid, $locationUuid]
        );
    }

    public function hasLevels(ApplicationContext $context, string $tenant, string $variantUuid, bool $forUpdate): bool
    {
        $lock = $forUpdate ? $this->lockClause($context) : '';

        return db($context)->table('commerce_stock_levels')->executeRawFirst(
            'SELECT location_uuid FROM commerce_stock_levels '
                . "WHERE tenant_uuid = ? AND variant_uuid = ? LIMIT 1{$lock}",
            [$tenant, $variantUuid]
        ) !== null;
    }

    private function now(ApplicationContext $context): string
    {
        return db($context)->getDriver()->formatDateTime();
    }

    /** ` FOR UPDATE` on pgsql/mysql; SQLite already serializes writers. */
    private function lockClause(ApplicationContext $context): string
    {
        return RowLockSql::forUpdate(db($context)->getDriverName());
    }
}
