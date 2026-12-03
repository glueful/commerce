<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\FromQuery;
use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * `GET /commerce/admin/stock/movements` (stock locations spec §8): read-only
 * history. `variant_uuid`/`location_uuid`/`reason` are exact matches; `from`/`to`
 * are inclusive `Y-m-d` day bounds on `created_at` (UTC), the same convention as
 * {@see RefundListQuery}. `write_off=1` narrows to the effective write-off reasons
 * (built-in plus configured), ANDed with the other filters; `0`/absent applies none.
 */
final class StockMovementListQuery implements RequestData
{
    public function __construct(
        #[FromQuery(description: 'Filter by variant uuid.')]
        #[Rule('string')]
        public readonly ?string $variant_uuid = null,
        #[FromQuery(description: 'Filter by stock location uuid.')]
        #[Rule('string')]
        public readonly ?string $location_uuid = null,
        #[FromQuery(description: 'Filter by movement reason, e.g. adjustment, transfer_out, transfer_in.')]
        #[Rule('string')]
        public readonly ?string $reason = null,
        #[FromQuery(description: 'Only movements on/after this date (Y-m-d, UTC), inclusive.')]
        #[Rule('date:Y-m-d')]
        public readonly ?string $from = null,
        #[FromQuery(description: 'Only movements on/before this date (Y-m-d, UTC), inclusive.')]
        #[Rule('date:Y-m-d')]
        public readonly ?string $to = null,
        #[FromQuery(description: 'When true, only write-off movements (built-in plus configured write-off reasons).')]
        #[Rule('boolean')]
        public readonly ?bool $write_off = null,
        #[FromQuery(description: 'Page number.')]
        #[Rule('numeric')]
        public readonly ?int $page = null,
        #[FromQuery(description: 'Items per page, clamped to 100.')]
        #[Rule('numeric')]
        public readonly ?int $per_page = null,
    ) {
    }
}
