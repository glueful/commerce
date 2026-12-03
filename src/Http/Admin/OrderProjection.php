<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Admin;

use Glueful\Extensions\Commerce\Pricing\ManualDiscount;

/**
 * Response-boundary whitelist for `commerce_orders` rows on the ADMIN wire
 * (orders index/show, cancel/mark-paid/fulfill responses, and the customer
 * detail's embedded recent orders).
 *
 * The repositories intentionally return full rows -- internal logic needs the
 * dropped columns (`marketplace_partitioned` keys the seller_orders embed and
 * cancellation fan-out, `guest_token_hash` backs the storefront access check,
 * the `*_revision` counters back CAS) and event payloads carry the RAW row for
 * listeners/webhook fan-out. Only the HTTP response projects. Fail-closed: a
 * column added to the table stays off the admin wire until named here.
 *
 * Admin-order-creation cycle 2, Task 6 (design spec §2.6/§2.9): the five
 * finalized walk-in fields (`customer_name`, `phone_normalized`,
 * `phone_display`, `fulfillment_mode`, `origin`) are added here so a
 * finalized walk-in order stays fully operable on the ordinary admin order
 * surface. `draft_revision` and every `commerce_order_draft_attempts` field
 * stay OFF this projection on purpose -- draft state belongs to the
 * dedicated draft projection (a later task), not the finalized-order wire.
 */
final class OrderProjection
{
    /**
     * Every business-facing `commerce_orders` column, in table order. Excluded
     * internals: `id`, `tenant_uuid`, `guest_token_hash`,
     * `marketplace_partitioned`, `fulfillment_revision`, `refund_revision`,
     * `draft_revision`.
     */
    public const FIELDS = [
        'uuid',
        'order_number',
        'status',
        'fulfillment_status',
        'tracking_ref',
        'email',
        'user_uuid',
        'currency',
        'subtotal',
        'discount_total',
        'shipping_total',
        'tax_total',
        'grand_total',
        // Tax-inclusive prices design §6: which formula produced the totals above. When true,
        // tax_total is contained in grand_total rather than added to it.
        'prices_include_tax',
        'refunded_total',
        'discount_code',
        'shipping_method',
        'addresses',
        'metadata',
        'placed_at',
        'created_at',
        'updated_at',
        'customer_name',
        'phone_normalized',
        'phone_display',
        'fulfillment_mode',
        'origin',
        'stock_location_uuid',
    ];

    /**
     * Wire keys {@see self::forAdmin()} derives rather than copies from a column (manual draft
     * discounts design §6). Every admin order response carries them.
     *
     * @var list<string>
     */
    public const DERIVED_FIELDS = ['manual_discount'];

    /**
     * `manual_discount` (manual draft discounts design §6) is derived from the five
     * `manual_discount_*` columns: `{type, value, reason, actor_uuid, at}`, or null.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function forAdmin(array $row): array
    {
        $projected = array_intersect_key($row, array_flip(self::FIELDS));
        if (array_key_exists('prices_include_tax', $projected)) {
            // Drivers return a boolean column as 0/1, '0'/'1' or true/false; publish a bool.
            $projected['prices_include_tax'] = in_array($projected['prices_include_tax'], [true, 1, '1', 't'], true);
        }
        $projected['manual_discount'] = ManualDiscount::project($row);

        return $projected;
    }
}
