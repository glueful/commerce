<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * `POST /commerce/admin/locations` (stock locations spec §6.1, §8). Shape and
 * length only; {@see \Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService::create()}
 * trims, upper-cases and pattern-checks `code` and owns code uniqueness (422).
 */
final class CreateStockLocationData implements RequestData
{
    /** @param array<string,mixed>|null $address */
    public function __construct(
        #[Rule('required|string|max:120')]
        public readonly string $name = '',
        #[Rule('required|string|max:32')]
        public readonly string $code = '',
        #[Rule('string|in:store,warehouse,other')]
        public readonly string $kind = 'store',
        #[Rule('nullable|array')]
        public readonly ?array $address = null,
    ) {
    }
}
