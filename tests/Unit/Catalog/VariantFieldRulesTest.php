<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Catalog;

use Glueful\Extensions\Commerce\Catalog\VariantFieldRules;
use Glueful\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VariantFieldRulesTest extends TestCase
{
    public function testCostAcceptsZeroAndPositiveIntegersAndNull(): void
    {
        self::assertSame(0, VariantFieldRules::costPrice(0, 'cost_price'));
        self::assertSame(1250, VariantFieldRules::costPrice(1250, 'cost_price'));
        self::assertNull(VariantFieldRules::costPrice(null, 'cost_price'));
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function invalidCosts(): iterable
    {
        yield 'negative' => [-1];
        yield 'float' => [12.5];
        yield 'numeric string' => ['400'];
        yield 'bool' => [true];
        yield 'array' => [[400]];
    }

    #[DataProvider('invalidCosts')]
    public function testCostRejectsNegativeFloatAndString(mixed $value): void
    {
        try {
            VariantFieldRules::costPrice($value, 'variants.1.cost_price');
            self::fail('expected a validation error');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('variants.1.cost_price', $e->firstErrors());
        }
    }

    public function testBarcodeTrimsAndEmptyBecomesNull(): void
    {
        self::assertSame('5012345678900', VariantFieldRules::barcode('  5012345678900 ', 'barcode'));
        self::assertNull(VariantFieldRules::barcode('', 'barcode'));
        self::assertNull(VariantFieldRules::barcode('   ', 'barcode'));
        self::assertNull(VariantFieldRules::barcode(null, 'barcode'));
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function invalidBarcodes(): iterable
    {
        yield 'inner space' => ['501 2345'];
        yield 'tab inside' => ["501\t2345"];
        yield 'non-ascii' => ['5012é'];
        yield 'over 64 chars' => [str_repeat('1', 65)];
        yield 'integer' => [5012345678900];
        yield 'array' => [['5012']];
    }

    #[DataProvider('invalidBarcodes')]
    public function testBarcodeRejectsWhitespaceInsideAndOver64Chars(mixed $value): void
    {
        try {
            VariantFieldRules::barcode($value, 'barcode');
            self::fail('expected a validation error');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('barcode', $e->firstErrors());
        }
    }

    public function testBarcodeAcceptsInternalCodesWithoutCheckDigit(): void
    {
        // No GTIN check-digit enforcement (spec §10, decision 2): in-store codes are valid.
        self::assertSame('2000000000015', VariantFieldRules::barcode('2000000000015', 'barcode'));
        self::assertSame('ABC-123.x', VariantFieldRules::barcode('ABC-123.x', 'barcode'));
        self::assertSame(str_repeat('9', 64), VariantFieldRules::barcode(str_repeat('9', 64), 'barcode'));
    }
}
