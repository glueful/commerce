<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Admin;

/**
 * Response-boundary whitelists for the stock location surface (stock locations
 * spec §6.1, §6.3, §8). Fail-closed: a column added to either table stays off the
 * admin wire until named here.
 *
 * Locations: `default_marker` (a uniqueness device, `1` or NULL) is projected as
 * the boolean `is_default`; `id` and `tenant_uuid` stay internal. Transfers:
 * `request_hash` (the idempotency fingerprint) stays internal.
 */
final class StockLocationProjection
{
    /**
     * @param array<string,mixed> $row a decoded `commerce_stock_locations` row
     * @return array<string,mixed>
     */
    public static function location(array $row): array
    {
        return [
            'uuid' => (string) $row['uuid'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'kind' => (string) $row['kind'],
            'address' => is_array($row['address'] ?? null) ? $row['address'] : null,
            'status' => (string) $row['status'],
            'is_default' => (int) ($row['default_marker'] ?? 0) === 1,
            'revision' => (int) $row['revision'],
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * @param array<string,mixed> $row a decoded `commerce_stock_transfers` row
     * @return array<string,mixed>
     */
    public static function transfer(array $row): array
    {
        return [
            'uuid' => (string) $row['uuid'],
            'from_location_uuid' => (string) $row['from_location_uuid'],
            'to_location_uuid' => (string) $row['to_location_uuid'],
            'lines' => array_values(array_map(
                static fn (array $line): array => [
                    'variant_uuid' => (string) $line['variant_uuid'],
                    'quantity' => (int) $line['quantity'],
                ],
                is_array($row['lines'] ?? null) ? $row['lines'] : []
            )),
            'reference' => $row['reference'] ?? null,
            'idempotency_key' => (string) $row['idempotency_key'],
            'created_at' => $row['created_at'] ?? null,
        ];
    }
}
