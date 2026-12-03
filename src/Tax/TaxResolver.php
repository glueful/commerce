<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tax;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Contracts\InclusiveTaxCalculator;
use Glueful\Extensions\Commerce\Contracts\LineTaxCalculator;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Pricing\Totals;

/**
 * The one place a pricing path asks the bound calculator for tax (tax-inclusive prices
 * design §5). Checkout quote and placement, draft re-pricing and draft finalization all call it,
 * so the four paths can never disagree.
 *
 * Optional-contract dispatch:
 * - exclusive, `LineTaxCalculator`: `quoteDetailed()` over per-line post-discount extended
 *   amounts ({@see DiscountAllocation}, each line's tax class) and `$preTax->shippingTotal` -- the
 *   EFFECTIVE post-discount shipping ({@see PricingEngine::price()} already zeroes it for a
 *   `free_shipping` discount), never the selected quote's raw amount;
 * - exclusive, anything else: the aggregate `quote()` on the pre-tax grand total;
 * - inclusive (`$inclusive`, from `CommerceSettings::pricesIncludeTax()`): the same two shapes
 *   through {@see InclusiveTaxCalculator}, on the same (now gross) amounts. A calculator that
 *   cannot extract fails closed with {@see TaxConfigurationException}.
 */
final class TaxResolver
{
    /**
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed>|null $discount
     * @param array<string,mixed> $shippingAddress
     * @param array<string,int>|null $lineDiscounts precomputed line_uuid => discount amount
     *   (manual draft discounts design §4, `DiscountPlan::taxAllocations()`); when given it
     *   replaces the allocation of `$discount`
     * @throws TaxConfigurationException when `$inclusive` and the calculator cannot extract
     */
    public static function resolve(
        TaxCalculator $calculator,
        ApplicationContext $context,
        array $lines,
        ?array $discount,
        Totals $preTax,
        array $shippingAddress,
        bool $inclusive = false,
        ?array $lineDiscounts = null,
    ): TaxQuote {
        $taxable = static fn (): array => $lineDiscounts === null
            ? DiscountAllocation::taxableLines($lines, $discount, $preTax->discountTotal)
            : DiscountAllocation::taxableLinesFor($lines, $lineDiscounts);

        if ($inclusive) {
            if (!$calculator instanceof InclusiveTaxCalculator) {
                throw TaxConfigurationException::inclusiveUnsupported($calculator);
            }
            if (!$calculator instanceof LineTaxCalculator) {
                return $calculator->quoteInclusive($context, $preTax->grandTotal, $shippingAddress);
            }

            return $calculator->quoteDetailedInclusive(
                $context,
                $taxable(),
                $preTax->shippingTotal,
                $shippingAddress
            );
        }

        if (!$calculator instanceof LineTaxCalculator) {
            return $calculator->quote($context, $preTax->grandTotal, $shippingAddress);
        }

        return $calculator->quoteDetailed(
            $context,
            $taxable(),
            $preTax->shippingTotal,
            $shippingAddress
        );
    }
}
