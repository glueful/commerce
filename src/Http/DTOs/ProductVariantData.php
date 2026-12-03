<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

final class ProductVariantData implements RequestData
{
    /** @param array<string,mixed> $option_values */
    public function __construct(
        #[Rule('required|string')]
        public readonly string $sku,
        #[Rule('array')]
        public readonly array $option_values = [],
        #[Rule('required|integer')]
        public readonly int $price = 0,
        #[Rule('integer')]
        public readonly ?int $compare_at_price = null,
        #[Rule('required|string')]
        public readonly string $currency = '',
        #[Rule('string')]
        public readonly ?string $status = null,
        #[Rule('string')]
        public readonly ?string $shipping_class_uuid = null,
        /** Private unit cost in minor units (admin/seller only; never shown to shoppers). */
        #[Rule('integer')]
        public readonly ?int $cost_price = null,
        /** Scannable code (GTIN/UPC/EAN or an in-store code); public product data. */
        #[Rule('string')]
        public readonly ?string $barcode = null,
    ) {
    }
}
