<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Storefront;

use Glueful\Extensions\Commerce\Cart\AddonSnapshot;

/**
 * The storefront wire shape of a cart and of its priced lines -- closed allowlists, never a row
 * spread.
 *
 * `CartService::pricedLines()` returns the full internal snapshot because checkout persists it
 * verbatim: the raw addon snapshot (`addon_uuid`, `choice_key`) and the product's marketplace
 * commission override (`commission_kind`, `commission_bps`, `commission_fixed`). The cart row
 * carries `id`, `tenant_uuid` and the token's lookup hash. None of that is storefront data, so
 * every storefront response that shows a cart or its lines (the cart endpoints and the checkout
 * quote) goes through here.
 */
final class StorefrontCartProjection
{
    /** `commerce_carts` columns exposed to the storefront, in table order. */
    public const CART_FIELDS = [
        'uuid',
        'user_uuid',
        'discount_code',
        'status',
        'expires_at',
        'created_at',
        'updated_at',
    ];

    /** Priced-line keys exposed to the storefront, in `pricedLines()` order. */
    public const LINE_FIELDS = [
        'line_uuid',
        'product_uuid',
        'variant_uuid',
        'unit_price',
        'currency',
        'quantity',
        'sku',
        'product_name',
        'option_values',
        'type',
        'addons',
        'shipping_class',
        'tax_class',
    ];

    /**
     * @param array<string,mixed> $cart
     * @return array<string,mixed>
     */
    public static function cart(array $cart): array
    {
        return array_intersect_key($cart, array_flip(self::CART_FIELDS));
    }

    /**
     * @param array<string,mixed> $line
     * @return array<string,mixed>
     */
    public static function line(array $line): array
    {
        $public = array_intersect_key($line, array_flip(self::LINE_FIELDS));
        if (array_key_exists('addons', $public)) {
            $public['addons'] = AddonSnapshot::sanitize(is_array($line['addons']) ? $line['addons'] : []);
        }

        return $public;
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    public static function lines(array $lines): array
    {
        return array_map(self::line(...), $lines);
    }
}
