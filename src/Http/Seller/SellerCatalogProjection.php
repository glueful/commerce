<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Seller;

/**
 * The seller wire shape of a product and its variants: closed allowlists, never a row
 * spread.
 *
 * The catalog service returns raw `commerce_products` / `commerce_variants` rows. They
 * carry row internals (`id`, `tenant_uuid`, `catalog_revision`, `deleted_at`, the
 * `rating_sum` / `rating_count` rollup) and the product's operator-set commission
 * override (`commission_kind`, `commission_bps`, `commission_fixed`), which is
 * operator-only: a seller's commission surface resolves seller → workspace → config and
 * never shows a product-level override. Every seller catalog response goes through here.
 */
final class SellerCatalogProjection
{
    /** `commerce_products` fields a seller sees, in table order. */
    public const PRODUCT_FIELDS = [
        'uuid',
        'seller_uuid',
        'slug',
        'name',
        'description',
        'type',
        'status',
        'options',
        'metadata',
        'tax_class',
        'created_at',
        'updated_at',
    ];

    /** Variant fields a seller sees, in table order, plus the resolved `shipping_class` slug. */
    public const VARIANT_FIELDS = [
        'uuid',
        'product_uuid',
        'sku',
        'option_values',
        'price',
        'compare_at_price',
        'currency',
        'position',
        'status',
        'shipping_class_uuid',
        'created_at',
        'updated_at',
        // The seller's own private cost and the public barcode (spec §5.1): seller reads are
        // already scoped to the seller's products.
        'cost_price',
        'barcode',
        'shipping_class',
    ];

    /**
     * @param array<string,mixed> $product
     * @return array<string,mixed>
     */
    public static function product(array $product): array
    {
        $public = array_intersect_key($product, array_flip(self::PRODUCT_FIELDS));
        if (array_key_exists('variants', $product)) {
            $public['variants'] = self::variants(is_array($product['variants']) ? $product['variants'] : []);
        }

        return $public;
    }

    /**
     * @param list<array<string,mixed>> $products
     * @return list<array<string,mixed>>
     */
    public static function products(array $products): array
    {
        return array_map(self::product(...), $products);
    }

    /**
     * @param array<string,mixed> $variant
     * @return array<string,mixed>
     */
    public static function variant(array $variant): array
    {
        return array_intersect_key($variant, array_flip(self::VARIANT_FIELDS));
    }

    /**
     * @param list<array<string,mixed>> $variants
     * @return list<array<string,mixed>>
     */
    public static function variants(array $variants): array
    {
        return array_map(self::variant(...), $variants);
    }
}
