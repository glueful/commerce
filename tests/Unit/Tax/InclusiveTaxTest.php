<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Tax;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Contracts\InclusiveTaxCalculator;
use Glueful\Extensions\Commerce\Contracts\LineTaxCalculator;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Pricing\TaxBreakdown;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Pricing\Totals;
use Glueful\Extensions\Commerce\Tax\DbTaxCalculator;
use Glueful\Extensions\Commerce\Tax\DelegatingTaxCalculator;
use Glueful\Extensions\Commerce\Tax\FlatRateTaxCalculator;
use Glueful\Extensions\Commerce\Tax\InclusiveTax;
use Glueful\Extensions\Commerce\Tax\TaxConfigurationException;
use Glueful\Extensions\Commerce\Tax\TaxRateOverflowException;
use Glueful\Extensions\Commerce\Tax\TaxRateRepository;
use Glueful\Extensions\Commerce\Tax\TaxResolver;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;

/**
 * Tax-inclusive prices (design §4, §5, §8): extraction arithmetic, the built-in calculators'
 * inclusive methods at their existing granularity (D1), and TaxResolver's dispatch table,
 * including failing closed for a calculator that cannot extract (D4).
 */
final class InclusiveTaxTest extends CommerceTestCase
{
    // -----------------------------------------------------------------
    // InclusiveTax::extract()
    // -----------------------------------------------------------------

    public function testTwentyPercentOfTwelveHundredGrossIsTwoHundred(): void
    {
        self::assertSame(200, InclusiveTax::extract(1200, 2000));
    }

    public function testZeroAndTinyAmountsAndZeroRate(): void
    {
        self::assertSame(0, InclusiveTax::extract(0, 2000));
        self::assertSame(0, InclusiveTax::extract(-5, 2000));
        self::assertSame(0, InclusiveTax::extract(1200, 0));
        // 1 × 2000 / 12000 = 0.17 -> 0; 3 × 2000 / 12000 = 0.5 -> 1 (half-up).
        self::assertSame(0, InclusiveTax::extract(1, 2000));
        self::assertSame(1, InclusiveTax::extract(3, 2000));
    }

    public function testLargeAmount(): void
    {
        // 1,000,000,000.00 at 15% contains 130,434,782.61 -> 13043478261 minor units.
        self::assertSame(13043478261, InclusiveTax::extract(100000000000, 1500));
    }

    public function testRoundTripNetPlusTaxIsGross(): void
    {
        foreach ([1, 99, 1199, 1200, 1201, 9999, 123457] as $gross) {
            foreach ([500, 825, 1500, 2000, 2500] as $bps) {
                $tax = InclusiveTax::extract($gross, $bps);
                $net = $gross - $tax;
                self::assertSame($gross, $net + $tax);
                // The extracted tax is the exclusive tax on the net, to within one minor unit.
                $exclusiveOnNet = intdiv($net * $bps + 5000, 10000);
                self::assertLessThanOrEqual(1, abs($exclusiveOnNet - $tax), "gross {$gross} at {$bps} bps");
            }
        }
    }

    public function testOverflowThrows(): void
    {
        $this->expectException(TaxRateOverflowException::class);
        InclusiveTax::extract(PHP_INT_MAX, 2000);
    }

    // -----------------------------------------------------------------
    // FlatRateTaxCalculator
    // -----------------------------------------------------------------

    public function testFlatRateExtractsOnTheAggregate(): void
    {
        $this->context->mergeConfigDefaults('commerce', ['tax' => ['flat_rate_bps' => 2000]]);

        $quote = (new FlatRateTaxCalculator())->quoteInclusive($this->context, 1200, []);

        self::assertSame(200, $quote->amount);
    }

    public function testFlatRateDetailedSumsLinesAndShippingThenExtractsOnceWithoutBreakdown(): void
    {
        $this->context->mergeConfigDefaults('commerce', ['tax' => ['flat_rate_bps' => 2000]]);

        $quote = (new FlatRateTaxCalculator())->quoteDetailedInclusive(
            $this->context,
            [$this->taxableLine(599, 'standard', 'a'), $this->taxableLine(601, 'standard', 'b')],
            600,
            []
        );

        // One extraction on 1800 (300), not 100 + 100 + 100 per part.
        self::assertSame(300, $quote->amount);
        self::assertNull($quote->breakdown);
    }

    // -----------------------------------------------------------------
    // DbTaxCalculator
    // -----------------------------------------------------------------

    public function testDbExtractsPerLineWithABreakdownThatSumsToTheTotal(): void
    {
        $this->insertRate(['rate_bps' => 2000, 'label' => 'VAT', 'shipping_taxable' => true]);
        $this->insertRate(['rate_bps' => 500, 'label' => 'Reduced VAT', 'class' => 'reduced']);

        $quote = $this->db()->quoteDetailedInclusive(
            $this->context,
            [$this->taxableLine(1200, 'standard', 'line-a'), $this->taxableLine(1050, 'reduced', 'line-b')],
            600,
            ['country' => 'GB']
        );

        self::assertInstanceOf(TaxBreakdown::class, $quote->breakdown);
        self::assertSame(['line-a' => 200, 'line-b' => 50], $quote->breakdown->taxByLine());
        self::assertSame(100, $quote->breakdown->shippingTaxTotal());
        self::assertSame(350, $quote->amount);
        self::assertSame($quote->amount, $quote->breakdown->total());
    }

    public function testDbLeavesShippingUntaxedWithoutAShippingTaxableRate(): void
    {
        $this->insertRate(['rate_bps' => 2000, 'label' => 'VAT', 'shipping_taxable' => false]);

        $quote = $this->db()->quoteDetailedInclusive(
            $this->context,
            [$this->taxableLine(1200, 'standard', 'line-a')],
            600,
            ['country' => 'GB']
        );

        self::assertSame(200, $quote->amount);
        self::assertNotNull($quote->breakdown);
        self::assertSame(0, $quote->breakdown->shippingTaxTotal());
    }

    public function testDbAggregateQuoteInclusive(): void
    {
        $this->insertRate(['rate_bps' => 2000, 'label' => 'VAT']);

        $quote = $this->db()->quoteInclusive($this->context, 1200, ['country' => 'GB']);

        self::assertSame(200, $quote->amount);
        self::assertSame('VAT', $quote->label);
    }

    public function testDelegatorPicksDbWhenRatesExistElseFlat(): void
    {
        $this->context->mergeConfigDefaults('commerce', ['tax' => ['flat_rate_bps' => 1000]]);
        $delegator = new DelegatingTaxCalculator($this->db(), new FlatRateTaxCalculator());

        // No rate rows: flat 10% on 1100 gross contains 100, no breakdown.
        $flat = $delegator->quoteDetailedInclusive($this->context, [$this->taxableLine(1100, 'standard')], 0, []);
        self::assertSame(100, $flat->amount);
        self::assertNull($flat->breakdown);

        $this->insertRate(['rate_bps' => 2000, 'label' => 'VAT']);
        $db = $delegator->quoteDetailedInclusive(
            $this->context,
            [$this->taxableLine(1200, 'standard')],
            0,
            ['country' => 'GB']
        );
        self::assertSame(200, $db->amount);
        self::assertNotNull($db->breakdown);
        self::assertSame(200, $delegator->quoteInclusive($this->context, 1200, ['country' => 'GB'])->amount);
    }

    // -----------------------------------------------------------------
    // TaxResolver dispatch (design §5 table)
    // -----------------------------------------------------------------

    public function testResolverExclusiveIsUnchanged(): void
    {
        $this->insertRate(['rate_bps' => 2000, 'label' => 'VAT']);

        $quote = TaxResolver::resolve(
            $this->db(),
            $this->context,
            [$this->pricedLine('line-a', 1200)],
            null,
            new Totals(1200, 0, 0, 0, 1200),
            ['country' => 'GB']
        );

        self::assertSame(240, $quote->amount);
    }

    public function testResolverInclusiveUsesTheDetailedExtractionForALineCalculator(): void
    {
        $this->insertRate(['rate_bps' => 2000, 'label' => 'VAT']);

        $quote = TaxResolver::resolve(
            $this->db(),
            $this->context,
            [$this->pricedLine('line-a', 1200)],
            null,
            new Totals(1200, 0, 0, 0, 1200),
            ['country' => 'GB'],
            true
        );

        self::assertSame(200, $quote->amount);
        self::assertNotNull($quote->breakdown);
        self::assertSame(['line-a' => 200], $quote->breakdown->taxByLine());
    }

    public function testResolverInclusiveUsesTheAggregateExtractionForAnAggregateCalculator(): void
    {
        $calculator = new class implements TaxCalculator, InclusiveTaxCalculator {
            public ?int $grossSeen = null;

            public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
            {
                throw new \LogicException('exclusive quote must not be called in inclusive mode');
            }

            public function quoteInclusive(ApplicationContext $context, int $grossAmount, array $address): TaxQuote
            {
                $this->grossSeen = $grossAmount;

                return new TaxQuote(InclusiveTax::extract($grossAmount, 2000));
            }

            public function quoteDetailedInclusive(
                ApplicationContext $context,
                array $taxableLines,
                int $shippingAmount,
                array $shippingAddress
            ): TaxQuote {
                throw new \LogicException('not a LineTaxCalculator: the aggregate call is expected');
            }
        };

        $quote = TaxResolver::resolve(
            $calculator,
            $this->context,
            [$this->pricedLine('line-a', 1000)],
            null,
            new Totals(1000, 0, 200, 0, 1200),
            [],
            true
        );

        self::assertSame(1200, $calculator->grossSeen, 'the pre-tax grand total (merchandise + shipping)');
        self::assertSame(200, $quote->amount);
    }

    public function testResolverFailsClosedForACalculatorThatCannotExtract(): void
    {
        $exclusiveOnly = new class implements TaxCalculator, LineTaxCalculator {
            public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
            {
                return new TaxQuote(0);
            }

            public function quoteDetailed(
                ApplicationContext $context,
                array $taxableLines,
                int $shippingAmount,
                array $shippingAddress
            ): TaxQuote {
                return new TaxQuote(0);
            }
        };

        $this->expectException(TaxConfigurationException::class);
        TaxResolver::resolve(
            $exclusiveOnly,
            $this->context,
            [$this->pricedLine('line-a', 1200)],
            null,
            new Totals(1200, 0, 0, 0, 1200),
            [],
            true
        );
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function db(): DbTaxCalculator
    {
        return new DbTaxCalculator(new TaxRateRepository(), new SentinelTenantResolver());
    }

    private static int $lineCounter = 0;

    /** @return array{taxable_amount:int, tax_class:string, quantity:int, line_uuid:string} */
    private function taxableLine(int $amount, string $class, ?string $lineUuid = null): array
    {
        return [
            'taxable_amount' => $amount,
            'tax_class' => $class,
            'quantity' => 1,
            'line_uuid' => $lineUuid ?? 'line-' . (++self::$lineCounter),
        ];
    }

    /** @return array<string,mixed> a priced cart line, as PricingEngine and DiscountAllocation read it */
    private function pricedLine(string $lineUuid, int $unitPrice): array
    {
        return [
            'line_uuid' => $lineUuid,
            'product_uuid' => 'prd-' . $lineUuid,
            'unit_price' => $unitPrice,
            'quantity' => 1,
            'tax_class' => 'standard',
        ];
    }

    /** @param array<string,mixed> $overrides */
    private function insertRate(array $overrides): void
    {
        $this->connection->table('commerce_tax_rates')->insert(array_merge([
            'uuid' => 'rate' . substr(md5((string) random_int(0, PHP_INT_MAX)), 0, 8),
            'tenant_uuid' => '',
            'country' => 'GB',
            'state' => null,
            'postcode_pattern' => null,
            'rate_bps' => 0,
            'label' => 'Tax',
            'priority' => 0,
            'shipping_taxable' => false,
            'class' => 'standard',
        ], $overrides));
    }
}
