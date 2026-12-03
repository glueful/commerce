<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\FromQuery;
use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;

/**
 * Admin scan lookup input (design spec §5.6): the scanned `code`, required, 1-64 characters
 * once trimmed. Whitespace-only is a 422 (the `\S` rule), and the stored value is trimmed so a
 * scanner's stray padding still matches the normalised barcode column.
 */
final class VariantLookupQuery implements RequestData
{
    public readonly string $code;

    public function __construct(
        #[FromQuery(description: 'The scanned code: matched exactly against barcode, then SKU.')]
        #[Rule('required|string|max:64|regex:/\S/')]
        string $code,
    ) {
        $this->code = trim($code);
    }
}
