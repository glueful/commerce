<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tax;

use Glueful\Extensions\Commerce\Contracts\InclusiveTaxCalculator;

/**
 * Prices include tax, but the bound tax calculator can only add tax
 * (it does not implement {@see InclusiveTaxCalculator}).
 * Pricing fails closed rather than overcharging; the diagnostics report flags it up front.
 */
final class TaxConfigurationException extends \LogicException
{
    public static function inclusiveUnsupported(object $calculator): self
    {
        return new self(sprintf(
            'commerce.tax.prices_include_tax is on, but the tax calculator %s cannot extract tax from '
            . 'tax-inclusive prices. Implement %s on it, or turn the setting off.',
            $calculator::class,
            InclusiveTaxCalculator::class
        ));
    }
}
