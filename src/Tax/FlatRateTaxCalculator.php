<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tax;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Contracts\InclusiveTaxCalculator;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Support\CommerceSettings;

final class FlatRateTaxCalculator implements TaxCalculator, InclusiveTaxCalculator
{
    /** @param array<string,mixed> $shippingAddress */
    public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
    {
        $basisPoints = CommerceSettings::taxFlatRateBps($context);
        if ($basisPoints <= 0 || $taxableAmount <= 0) {
            return new TaxQuote(0);
        }

        return new TaxQuote(intdiv($taxableAmount * $basisPoints + 5000, 10000));
    }

    /** The tax contained in `$grossAmount` at the flat rate, extracted once on the aggregate (D1). */
    public function quoteInclusive(ApplicationContext $context, int $grossAmount, array $shippingAddress): TaxQuote
    {
        return new TaxQuote(InclusiveTax::extract($grossAmount, CommerceSettings::taxFlatRateBps($context)));
    }

    /**
     * The flat rate has no per-line detail: the gross lines and shipping are summed and the tax
     * extracted once, with no breakdown -- the same aggregate shape the delegator's exclusive
     * fallback produces.
     */
    public function quoteDetailedInclusive(
        ApplicationContext $context,
        array $taxableLines,
        int $shippingAmount,
        array $shippingAddress
    ): TaxQuote {
        $gross = $shippingAmount;
        foreach ($taxableLines as $line) {
            $gross += (int) $line['taxable_amount'];
        }

        return $this->quoteInclusive($context, $gross, $shippingAddress);
    }
}
