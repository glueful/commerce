<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * `POST /commerce/admin/stock/transfers` (stock locations spec §6.3, §8).
 * Envelope shape only: `lines` (`[{variant_uuid, quantity}]`) and `from`/`to`
 * are validated by {@see \Glueful\Extensions\Commerce\Inventory\InventoryService::transfer()},
 * which owns line normalisation (duplicates, positive quantities) and location
 * checks. `idempotency_key` and `reference` fit the ledger's `string(64)` columns.
 */
final class StockTransferData implements RequestData
{
    /** @param array<mixed> $lines */
    public function __construct(
        #[Rule('required|string')]
        public readonly string $from = '',
        #[Rule('required|string')]
        public readonly string $to = '',
        #[Rule('required|string|max:64')]
        public readonly string $idempotency_key = '',
        #[Rule('required|array')]
        public readonly array $lines = [],
        #[Rule('nullable|string|max:64')]
        public readonly ?string $reference = null,
    ) {
    }
}
