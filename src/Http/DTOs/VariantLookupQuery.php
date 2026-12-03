<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\DTOs;

use Glueful\Validation\Attributes\FromQuery;
use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;
use Glueful\Validation\ValidationException;

/**
 * Admin scan lookup input (design spec §5.6): the scanned `code`, required, 1-64 characters
 * once trimmed. Whitespace-only is a 422 (the `\S` rule), and the stored value is trimmed so a
 * scanner's stray padding still matches the normalised barcode column. The 64-character limit
 * is checked after trimming, so padding around a full-length code is not a 422.
 */
final class VariantLookupQuery implements RequestData
{
    public const MAX_LENGTH = 64;

    public readonly string $code;

    /** @throws ValidationException 422 on `code` when the trimmed code is longer than 64 characters */
    public function __construct(
        #[FromQuery(description: 'The scanned code: matched exactly against barcode, then SKU. '
            . 'At most 64 characters once trimmed.')]
        #[Rule('required|string|regex:/\S/')]
        string $code,
    ) {
        $code = trim($code);
        if (mb_strlen($code) > self::MAX_LENGTH) {
            throw ValidationException::forField('code', 'The code may not be longer than 64 characters.');
        }
        $this->code = $code;
    }
}
