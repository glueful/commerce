<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Contracts;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;

/**
 * Optional contract for tax-inclusive prices (tax-inclusive prices design §4): the amounts a
 * calculator is given are GROSS, and it returns the tax they CONTAIN rather than tax to add.
 *
 * Commerce calls it only while `commerce.tax.prices_include_tax` is on. A calculator that does not
 * implement it cannot price an inclusive shop: pricing then fails closed with
 * {@see \Glueful\Extensions\Commerce\Tax\TaxConfigurationException} instead of adding tax on top
 * of a gross price. {@see TaxCalculator} and {@see LineTaxCalculator} are unchanged.
 *
 * The built-in calculators extract with the same half-up house rounding they add with:
 * `tax = intdiv(gross × bps + intdiv(10000 + bps, 2), 10000 + bps)`.
 */
interface InclusiveTaxCalculator
{
    /**
     * The tax contained in `$grossAmount`.
     *
     * @param array<string,mixed> $shippingAddress
     */
    public function quoteInclusive(ApplicationContext $context, int $grossAmount, array $shippingAddress): TaxQuote;

    /**
     * {@see LineTaxCalculator::quoteDetailed()}'s input and `TaxBreakdown` rules, except that every
     * `taxable_amount` and `$shippingAmount` is gross: returns the tax contained in them.
     *
     * @param list<array{taxable_amount:int, tax_class:string, quantity:int, line_uuid:string}> $taxableLines
     * @param array<string,mixed> $shippingAddress
     */
    public function quoteDetailedInclusive(
        ApplicationContext $context,
        array $taxableLines,
        int $shippingAmount,
        array $shippingAddress
    ): TaxQuote;
}
