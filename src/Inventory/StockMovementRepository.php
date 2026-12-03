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

        return [
            'items' => array_map(static fn (array $row): array => [
                'uuid' => (string) $row['uuid'],
                'variant_uuid' => (string) $row['variant_uuid'],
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
