<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * Body of the admin and seller stock-adjust endpoints. The reason, direction,
 * receipt-cost (`unit_cost`, only with `received`) and note (at most 255 characters once
 * trimmed) rules are enforced in
 * {@see InventoryService::adjustAt()}
 * (cost/barcode/write-off spec §5.4), so the CLI gets them too.
 */
final class StockAdjustmentData implements RequestData
{
    public function __construct(
        #[Rule('required|integer')]
        public readonly int $delta,
        #[Rule('string|max:24')]
        public readonly string $reason = 'adjustment',
        #[Rule('string')]
        public readonly ?string $reference_uuid = null,
        #[Rule('string')]
        public readonly ?string $location_uuid = null,
        // No `max` here: the 255-character limit applies to the TRIMMED note, in adjustAt().
        #[Rule('string')]
        public readonly ?string $note = null,
        #[Rule('integer')]
        public readonly ?int $unit_cost = null,
    ) {
    }
}
