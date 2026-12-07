<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Pricing;

use Glueful\Extensions\Commerce\Pricing\LineNetAmounts;
use Glueful\Extensions\Commerce\Pricing\TaxBreakdown;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Pricing\Totals;
use PHPUnit\Framework\TestCase;

/**
 * Net sales (price less discounts, excluding tax) and the charged amount, per line, in both tax
 * modes and for both a line-detailed and an aggregate tax quote.
 */
final class LineNetAmountsTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private function lines(): array
    {
        return [
            ['line_uuid' => 'lineA', 'unit_price' => 1000, 'quantity' => 2],
            ['line_uuid' => 'lineB', 'unit_price' => 500, 'quantity' => 1],
        ];
    }

    public function testExclusiveWithLineDetailedTaxSubtractsTheDiscountAndAddsTaxToTheCharge(): void
    {
        $tax = new TaxQuote(270, 'Tax', new TaxBreakdown(['lineA' => 180, 'lineB' => 40], 50, ['lineA', 'lineB']));
        $totals = new Totals(2500, 300, 500, 270, 2970);

        $amounts = LineNetAmounts::compute($this->lines(), ['lineA' => 200, 'lineB' => 100], $tax, $totals, false);

        self::assertSame(['net_amount' => 1800, 'charged_amount' => 1980], $amounts['lineA']);
        self::assertSame(['net_amount' => 400, 'charged_amount' => 440], $amounts['lineB']);
    }

    public function testInclusiveWithLineDetailedTaxTakesTheContainedTaxOutOfNet(): void
    {
        $tax = new TaxQuote(300, 'Tax', new TaxBreakdown(['lineA' => 300, 'lineB' => 0], 0, ['lineA', 'lineB']));
        $totals = new Totals(2500, 0, 0, 300, 2500);

        $amounts = LineNetAmounts::compute($this->lines(), [], $tax, $totals, true);

        self::assertSame(['net_amount' => 1700, 'charged_amount' => 2000], $amounts['lineA']);
        self::assertSame(['net_amount' => 500, 'charged_amount' => 500], $amounts['lineB']);
    }

    public function testAnAggregateQuoteIsSplitOverDiscountedLinesAndShipping(): void
    {
        // 2000 + 500 merchandise and 500 shipping share 300 of tax pro rata: 200 / 50 / 50.
        $totals = new Totals(2500, 0, 500, 300, 3000);

        $amounts = LineNetAmounts::compute($this->lines(), [], new TaxQuote(300), $totals, true);

        self::assertSame(['net_amount' => 1800, 'charged_amount' => 2000], $amounts['lineA']);
        self::assertSame(['net_amount' => 450, 'charged_amount' => 500], $amounts['lineB']);
    }

    public function testAnAggregateExclusiveQuoteAddsEachLinesShareToTheCharge(): void
    {
        $totals = new Totals(2500, 500, 0, 200, 2200);

        $amounts = LineNetAmounts::compute($this->lines(), ['lineA' => 500], new TaxQuote(200), $totals, false);

        // Discounted 1500 / 500 share 200 of tax: 150 / 50.
        self::assertSame(['net_amount' => 1500, 'charged_amount' => 1650], $amounts['lineA']);
        self::assertSame(['net_amount' => 500, 'charged_amount' => 550], $amounts['lineB']);
    }

    public function testNoTaxLeavesNetEqualToTheDiscountedPrice(): void
    {
        $amounts = LineNetAmounts::compute($this->lines(), [], new TaxQuote(0), new Totals(2500, 0, 0, 0, 2500), true);

        self::assertSame(['net_amount' => 2000, 'charged_amount' => 2000], $amounts['lineA']);
        self::assertSame(['net_amount' => 500, 'charged_amount' => 500], $amounts['lineB']);
    }
}
