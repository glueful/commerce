<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Catalog;

use Glueful\Validation\ValidationException;

/**
 * Validation and normalisation for a variant's `cost_price` and `barcode` (design spec §5.1,
 * §5.6), shared by every write path (admin and seller create, add-variant, PATCH) so they
 * cannot drift.
 */
final class VariantFieldRules
{
    /** Printable ASCII with no whitespace, 1-64 characters. */
    private const BARCODE_PATTERN = '/^[\x21-\x7E]{1,64}$/';

    /**
     * An integer `>= 0` in minor units, or null (unknown cost). Never coerced: a string, float
     * or negative value is a 422 on `$field`, because a silently-wrong cost corrupts margins.
     */
    public static function costPrice(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value < 0) {
            throw ValidationException::forField(
                $field,
                'Cost price must be a non-negative integer (minor units) or null.'
            );
        }

        return $value;
    }

    /**
     * Trimmed; `''` (or null) clears to null. Any printable code up to 64 characters is
     * accepted -- GTIN check digits are not enforced, so in-store codes work (spec §10,
     * decision 2).
     */
    public static function barcode(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw ValidationException::forField($field, 'Barcode must be a string or null.');
        }

        $barcode = trim($value);
        if ($barcode === '') {
            return null;
        }
        if (preg_match(self::BARCODE_PATTERN, $barcode) !== 1) {
            throw ValidationException::forField(
                $field,
                'Barcode must be 1-64 printable characters with no spaces.'
            );
        }

        return $barcode;
    }
}
