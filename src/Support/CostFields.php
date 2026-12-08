<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Support;

/**
 * The ONE list of cost-class field keys Commerce emits or accepts on its admin API -- a cost,
 * or a figure derived from cost (margin, cost-coverage counts). Every enforcement point
 * ({@see \Glueful\Extensions\Commerce\Http\Middleware\CostAccessMiddleware}) reads this list,
 * so a host never maintains its own copy and cannot fail open when Commerce adds a field.
 *
 * Matching is by exact key at any depth of a JSON payload. Adding a cost-bearing column or
 * report key without listing it here fails CostFieldsGuardTest.
 *
 * Sales figures (revenue, net sales, refunds) are NOT cost and are deliberately absent.
 */
final class CostFields
{
    public const KEYS = [
        // Variant cost price (catalog).
        'cost_price',
        // Cost snapshot on order lines and stock movements; receipt cost on stock adjustments.
        'unit_cost',
        // Products report.
        'cost_minor',
        'gross_margin_minor',
        'sold_quantity_without_cost',
        'refunded_quantity_without_cost',
        // Write-off totals (`GET /stock/write-offs`; `cost_minor` above is shared).
        'quantity_without_cost',
        // Products report internal aggregates (never exposed today; listed so they cannot leak).
        'sold_cost_minor',
        'refunded_cost_minor',
    ];

    public static function isCostField(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }

    /** True when $payload carries any cost-class key at any depth (keys only, never values). */
    public static function containsAny(mixed $payload): bool
    {
        if (!is_array($payload) && !is_object($payload)) {
            return false;
        }

        foreach ((array) $payload as $key => $value) {
            if (is_string($key) && self::isCostField($key)) {
                return true;
            }
            if (self::containsAny($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove every cost-class key at any depth. Objects (decoded JSON `stdClass`) stay objects
     * and lists stay lists, so `{}` vs `[]` survives a decode/strip/encode round trip.
     */
    public static function strip(mixed $payload): mixed
    {
        if ($payload instanceof \stdClass) {
            $out = new \stdClass();
            foreach (get_object_vars($payload) as $key => $value) {
                if (self::isCostField((string) $key)) {
                    continue;
                }
                $out->{$key} = self::strip($value);
            }

            return $out;
        }

        if (is_array($payload)) {
            $isList = array_is_list($payload);
            $out = [];
            foreach ($payload as $key => $value) {
                if (is_string($key) && self::isCostField($key)) {
                    continue;
                }
                $out[$key] = self::strip($value);
            }

            return $isList ? array_values($out) : $out;
        }

        return $payload;
    }
}
