<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * Documentation-only schema for `PATCH /commerce/admin/locations/{uuid}` (see
 * {@see UpdateShippingClassData}): the controller reads the RAW body because the
 * update is presence-sensitive -- an explicit `address: null` clears the address,
 * an absent key leaves it unchanged. `revision` is the caller's last-seen
 * revision; a stale one is a 409.
 */
final class UpdateStockLocationData implements RequestData
{
    /** @param array<string,mixed>|null $address */
    public function __construct(
        #[Rule('required|integer')]
        public readonly int $revision = 0,
        #[Rule('string|max:120')]
        public readonly ?string $name = null,
        #[Rule('string|max:32')]
        public readonly ?string $code = null,
        #[Rule('string|in:store,warehouse,other')]
        public readonly ?string $kind = null,
        #[Rule('nullable|array')]
        public readonly ?array $address = null,
    ) {
    }
}
