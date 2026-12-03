<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * Documentation-only schema for `shipping_class_uuid` (see
 * {@see UpdateCategoryData}): the controller reads the raw request body
 * directly, so an explicit `null` clears the variant's shipping-class assignment
 * while an omitted key preserves it -- a distinction this typed DTO cannot
 * express, only the raw-body path
 * {@see \Glueful\Extensions\Commerce\Catalog\CatalogService::updateVariant()}
 * actually implements.
 *
 * These properties are the complete set of writable keys: any other key in the
 * body (identity columns such as `tenant_uuid` / `product_uuid`, or an unknown
 * key) is ignored.
 */
final class UpdateVariantData implements RequestData
{
    /** @param array<string,mixed>|null $option_values */
    public function __construct(
        #[Rule('string')]
        public readonly ?string $sku = null,
        #[Rule('array')]
        public readonly ?array $option_values = null,
        #[Rule('integer')]
        public readonly ?int $price = null,
        #[Rule('integer')]
        public readonly ?int $compare_at_price = null,
        #[Rule('string')]
        public readonly ?string $currency = null,
        #[Rule('string')]
        public readonly ?string $status = null,
        #[Rule('string')]
        public readonly ?string $shipping_class_uuid = null,
        /** Private unit cost in minor units, >= 0; explicit null clears (admin/seller only). */
        #[Rule('integer')]
        public readonly ?int $cost_price = null,
        /** Scannable code, trimmed; '' or null clears. */
        #[Rule('string')]
        public readonly ?string $barcode = null,
    ) {
    }
}
