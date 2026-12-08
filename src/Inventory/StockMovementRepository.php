<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Bootstrap\ApplicationContext;

/**
 * Read-only history over `commerce_stock_movements` (stock locations spec §8,
 * `GET /stock/movements`). Writes stay with {@see StockRepository::recordMovement()}.
 *
 * Tenant-scoped; `variant_uuid`/`location_uuid`/`reason` are exact matches and
 * `from`/`to` are HALF-OPEN `[from 00:00:00, to+1day 00:00:00)` UTC bounds on
 * `created_at` -- inclusive whole days, the same shape as
 * {@see \Glueful\Extensions\Commerce\Orders\Refunds\RefundRepository::paginatedForTenant()}.
 * Newest first: `created_at DESC, id DESC` (the id tie-break keeps rows written
 * in the same second -- a transfer's out/in pair -- in insertion order, reversed).
 *
 * Rows carry the movement's `unit_cost` snapshot (null when unknown, never 0) and
 * its `note` (cost/barcode/write-off spec §5.3/§5.4). `write_off = true` narrows to
 * the effective write-off set from {@see StockReasons}, ANDed with the other filters.
 * The set is resolved only when that filter is asked for, so an invalid reason config
 * fails the write-off read (closed) and leaves the plain history readable.
 *
 * Each row also names what moved: `product_uuid`, `product_name` and `sku`, read from the
 * variant and its product (a soft-deleted product still names its rows). All three are null
 * when the variant row no longer exists.
 *
 * {@see writeOffSummary()} totals the write-off movements over the same filters.
 */
final class StockMovementRepository
{
    private const TABLE = 'commerce_stock_movements';

    /**
     * @param array{
     *     variant_uuid?: ?string,
     *     location_uuid?: ?string,
     *     reason?: ?string,
     *     from?: ?string,
     *     to?: ?string,
     *     write_off?: ?bool
     * } $filters `from`/`to` are `Y-m-d` strings already validated at the DTO boundary
     * @return array{items: list<array<string,mixed>>, total: int}
     */
    public function paginate(
        ApplicationContext $context,
        string $tenant,
        array $filters,
        int $page,
        int $perPage
    ): array {
        $count = db($context)->table(self::TABLE)->where('tenant_uuid', '=', $tenant);
        $rows = db($context)->table(self::TABLE)->where('tenant_uuid', '=', $tenant);

        foreach (['variant_uuid', 'location_uuid', 'reason'] as $column) {
            $value = $filters[$column] ?? null;
            if ($value !== null && $value !== '') {
                $count->where($column, '=', $value);
                $rows->where($column, '=', $value);
            }
        }
        if (($filters['write_off'] ?? null) === true) {
            $writeOff = $this->stockReasons($context)->writeOffReasons();
            // An empty list compiles to an always-false condition, never an error.
            $count->whereIn('reason', $writeOff);
            $rows->whereIn('reason', $writeOff);
        }
        if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
            $from = self::parseYmd($filters['from'])->format('Y-m-d H:i:s');
            $count->where('created_at', '>=', $from);
            $rows->where('created_at', '>=', $from);
        }
        if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
            $toExclusive = self::parseYmd($filters['to'])->modify('+1 day')->format('Y-m-d H:i:s');
            $count->where('created_at', '<', $toExclusive);
            $rows->where('created_at', '<', $toExclusive);
        }

        $items = $rows
            ->select([
                'uuid', 'variant_uuid', 'location_uuid', 'delta', 'reason', 'reference_uuid', 'unit_cost', 'note',
                'created_at',
            ])
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($perPage)
            ->offset(max(0, $page - 1) * $perPage)
            ->get();

        $names = $this->namesFor($context, $tenant, array_column($items, 'variant_uuid'));

        return [
            'items' => array_map(static fn (array $row): array => [
                'uuid' => (string) $row['uuid'],
                'variant_uuid' => (string) $row['variant_uuid'],
                'product_uuid' => $names[(string) $row['variant_uuid']]['product_uuid'] ?? null,
                'product_name' => $names[(string) $row['variant_uuid']]['product_name'] ?? null,
                'sku' => $names[(string) $row['variant_uuid']]['sku'] ?? null,
                'location_uuid' => $row['location_uuid'] === null ? null : (string) $row['location_uuid'],
                'delta' => (int) $row['delta'],
                'reason' => (string) $row['reason'],
                'reference_uuid' => $row['reference_uuid'] === null ? null : (string) $row['reference_uuid'],
                'unit_cost' => $row['unit_cost'] === null ? null : (int) $row['unit_cost'],
                'note' => $row['note'] === null ? null : (string) $row['note'],
                'created_at' => (string) $row['created_at'],
            ], array_values($items)),
            'total' => (int) $count->count(),
        ];
    }

    /**
     * Write-off totals over the effective write-off reasons, one entry per reason (in
     * {@see StockReasons::writeOffReasons()} order, zeros included so the shape is stable)
     * plus the grand total. `quantity` is units written off (a positive count);
     * `cost_minor` values each movement at its `unit_cost` snapshot and
     * `quantity_without_cost` counts the units whose snapshot is unknown, which
     * `cost_minor` therefore leaves out. Both are cost-class keys
     * ({@see \Glueful\Extensions\Commerce\Support\CostFields}).
     *
     * Filters are `variant_uuid`, `location_uuid` and the half-open `from`/`to` day bounds,
     * as in {@see paginate()}. An invalid reason config throws, as the `write_off` filter does.
     *
     * @param array{variant_uuid?: ?string, location_uuid?: ?string, from?: ?string, to?: ?string} $filters
     * @return array{
     *     reasons: list<array{reason: string, movement_count: int, quantity: int, cost_minor: int,
     *         quantity_without_cost: int}>,
     *     totals: array{movement_count: int, quantity: int, cost_minor: int, quantity_without_cost: int}
     * }
     */
    public function writeOffSummary(ApplicationContext $context, string $tenant, array $filters): array
    {
        $reasons = $this->stockReasons($context)->writeOffReasons();
        $byReason = [];
        foreach ($reasons as $reason) {
            $byReason[$reason] = self::zeroTotals();
        }

        if ($reasons !== []) {
            $where = ['tenant_uuid = ?', 'reason IN (' . implode(', ', array_fill(0, count($reasons), '?')) . ')'];
            $bindings = [$tenant, ...$reasons];
            foreach (['variant_uuid', 'location_uuid'] as $column) {
                $value = $filters[$column] ?? null;
                if ($value !== null && $value !== '') {
                    $where[] = "{$column} = ?";
                    $bindings[] = $value;
                }
            }
            if (($filters['from'] ?? null) !== null && $filters['from'] !== '') {
                $where[] = 'created_at >= ?';
                $bindings[] = self::parseYmd($filters['from'])->format('Y-m-d H:i:s');
            }
            if (($filters['to'] ?? null) !== null && $filters['to'] !== '') {
                $where[] = 'created_at < ?';
                $bindings[] = self::parseYmd($filters['to'])->modify('+1 day')->format('Y-m-d H:i:s');
            }

            // Write-off reasons only ever decrease stock, so units written off are -delta.
            $rows = db($context)->table(self::TABLE)->executeRaw(
                'SELECT reason, COUNT(*) AS movement_count, SUM(0 - delta) AS quantity, '
                    . 'SUM(CASE WHEN unit_cost IS NULL THEN 0 ELSE (0 - delta) * unit_cost END) AS cost_minor, '
                    . 'SUM(CASE WHEN unit_cost IS NULL THEN 0 - delta ELSE 0 END) AS quantity_without_cost '
                    . 'FROM ' . self::TABLE . ' WHERE ' . implode(' AND ', $where) . ' GROUP BY reason',
                $bindings
            );
            foreach ($rows as $row) {
                $byReason[(string) $row['reason']] = [
                    'movement_count' => (int) $row['movement_count'],
                    'quantity' => (int) $row['quantity'],
                    'cost_minor' => (int) $row['cost_minor'],
                    'quantity_without_cost' => (int) $row['quantity_without_cost'],
                ];
            }
        }

        $totals = self::zeroTotals();
        $list = [];
        foreach ($byReason as $reason => $figures) {
            $list[] = ['reason' => (string) $reason, ...$figures];
            foreach ($figures as $key => $value) {
                $totals[$key] += $value;
            }
        }

        return ['reasons' => $list, 'totals' => $totals];
    }

    /** @return array{movement_count: int, quantity: int, cost_minor: int, quantity_without_cost: int} */
    private static function zeroTotals(): array
    {
        return ['movement_count' => 0, 'quantity' => 0, 'cost_minor' => 0, 'quantity_without_cost' => 0];
    }

    /**
     * Product uuid, product name and SKU for each variant on a page, in two batched reads.
     *
     * @param array<mixed> $variantUuids
     * @return array<string, array{product_uuid: string, product_name: ?string, sku: string}>
     */
    private function namesFor(ApplicationContext $context, string $tenant, array $variantUuids): array
    {
        $variantUuids = array_values(array_unique(array_map('strval', $variantUuids)));
        if ($variantUuids === []) {
            return [];
        }

        $variants = db($context)->table('commerce_variants')
            ->select(['uuid', 'product_uuid', 'sku'])
            ->where('tenant_uuid', '=', $tenant)
            ->whereIn('uuid', $variantUuids)
            ->get();
        $productUuids = array_values(array_unique(array_map(
            static fn (array $variant): string => (string) $variant['product_uuid'],
            $variants
        )));
        $products = [];
        if ($productUuids !== []) {
            foreach (
                // withTrashed: a soft-deleted product still names its history.
                db($context)->table('commerce_products')
                    ->withTrashed()
                    ->select(['uuid', 'name'])
                    ->where('tenant_uuid', '=', $tenant)
                    ->whereIn('uuid', $productUuids)
                    ->get() as $product
            ) {
                $products[(string) $product['uuid']] = (string) $product['name'];
            }
        }

        $names = [];
        foreach ($variants as $variant) {
            $productUuid = (string) $variant['product_uuid'];
            $names[(string) $variant['uuid']] = [
                'product_uuid' => $productUuid,
                'product_name' => $products[$productUuid] ?? null,
                'sku' => (string) $variant['sku'],
            ];
        }

        return $names;
    }

    /**
     * The registered {@see StockReasons} when the container has one, else built from
     * config -- the same resolution as {@see InventoryService}. Never cached here, and
     * not a constructor dependency, so an invalid config cannot break this shared
     * repository (or the controller holding it) for reads that never ask for it.
     */
    private function stockReasons(ApplicationContext $context): StockReasons
    {
        $container = container($context);
        if ($container->has(StockReasons::class)) {
            $reasons = $container->get(StockReasons::class);
            if ($reasons instanceof StockReasons) {
                return $reasons;
            }
        }

        return StockReasons::fromContext($context);
    }

    private static function parseYmd(string $ymd): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));
        if ($date === false) {
            throw new \InvalidArgumentException("Invalid date: {$ymd}");
        }

        return $date;
    }
}
