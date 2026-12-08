<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\FromQuery;
use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * `GET /commerce/admin/stock/write-offs`: write-off totals. `variant_uuid`/`location_uuid` are
 * exact matches; `from`/`to` are inclusive `Y-m-d` day bounds on `created_at` (UTC), the same
 * convention as {@see StockMovementListQuery}. All optional: no bounds totals all time.
 */
final class WriteOffSummaryQuery implements RequestData
{
    public function __construct(
        #[FromQuery(description: 'Filter by variant uuid.')]
        #[Rule('string')]
        public readonly ?string $variant_uuid = null,
        #[FromQuery(description: 'Filter by stock location uuid.')]
        #[Rule('string')]
        public readonly ?string $location_uuid = null,
        #[FromQuery(description: 'Only write-offs on/after this date (Y-m-d, UTC), inclusive.')]
        #[Rule('date:Y-m-d')]
        public readonly ?string $from = null,
        #[FromQuery(description: 'Only write-offs on/before this date (Y-m-d, UTC), inclusive.')]
        #[Rule('date:Y-m-d')]
        public readonly ?string $to = null,
    ) {
    }
}
