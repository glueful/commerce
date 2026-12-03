<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * Documentation-only schema for `PATCH /seller/{sellerUuid}/variants/{variantUuid}` (design
 * spec §5.1): the controller reads the raw body so an explicit `null` (clear) differs from an
 * omitted key (keep). These two properties are the complete set of accepted keys; any other key
 * is a 422 naming it.
 *
 * The platform operator can read the cost a seller enters (it feeds margin reports). Shoppers
 * never see it.
 */
final class SellerUpdateVariantData implements RequestData
{
    public function __construct(
        /** Private unit cost in minor units, >= 0; null clears. */
        #[Rule('integer')]
        public readonly ?int $cost_price = null,
        /** Scannable code (GTIN/UPC/EAN or an in-store code), trimmed; '' or null clears. */
        #[Rule('string')]
        public readonly ?string $barcode = null,
    ) {
    }
}
