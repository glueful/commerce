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
     *     to?: ?string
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
            ->select(['uuid', 'variant_uuid', 'location_uuid', 'delta', 'reason', 'reference_uuid', 'created_at'])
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
                'created_at' => (string) $row['created_at'],
            ], array_values($items)),
            'total' => (int) $count->count(),
        ];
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
