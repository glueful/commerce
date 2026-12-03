<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Pricing;

use Glueful\Extensions\Commerce\Pricing\ManualDiscount;
use Glueful\Extensions\Commerce\Pricing\ManualDiscounts;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\ShippingQuote;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Tax\DiscountAllocation;
use Glueful\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * Manual draft discounts design §4 and §9 D1: line discounts, then the code on what is left,
 * then the order discount on what remains; nothing below zero; and with no manual discount,
 * exactly today's code-only pricing and tax allocation.
 */
final class ManualDiscountsTest extends TestCase
{
    /**
     * @param array<string,ManualDiscount|null> $manual line_uuid => discount
     * @return list<array<string,mixed>>
     */
    private function lines(array $manual = []): array
    {
        $lines = [
            ['line_uuid' => 'l1', 'product_uuid' => 'p1', 'unit_price' => 1500, 'quantity' => 2],
            ['line_uuid' => 'l2', 'product_uuid' => 'p2', 'unit_price' => 999, 'quantity' => 1],
            ['line_uuid' => 'l3', 'product_uuid' => 'p3', 'unit_price' => 333, 'quantity' => 3],
        ];
        foreach ($lines as $i => $line) {
            $lines[$i]['manual_discount'] = $manual[$line['line_uuid']] ?? null;
        }

        return $lines;
    }

    /** @return iterable<string, array{0: array<string,mixed>|null}> */
    public static function codes(): iterable
    {
        yield 'no code' => [null];
        yield 'percentage' => [['type' => 'percentage', 'value' => 1250, 'product_scope' => null]];
        yield 'percentage, scoped' => [['type' => 'percentage', 'value' => 3333, 'product_scope' => ['p1', 'p3']]];
        yield 'fixed' => [['type' => 'fixed', 'value' => 777, 'product_scope' => null]];
        yield 'fixed over the base' => [['type' => 'fixed', 'value' => 999999, 'product_scope' => ['p2']]];
        yield 'free shipping' => [['type' => 'free_shipping', 'value' => 0, 'product_scope' => null]];
    }

    /**
     * @dataProvider codes
     * @param array<string,mixed>|null $code
     */
    public function testWithNoManualDiscountTheResultIsTodaysCodeOnlyPricing(?array $code): void
    {
        $engine = new PricingEngine();
        $shipping = new ShippingQuote('std', 'Standard', 600);
        $lines = $this->lines();

        $plan = ManualDiscounts::plan($lines, $code, null, $shipping);
        $expected = $engine->price($lines, $code, $shipping, new TaxQuote(123));

        self::assertEquals($expected, $engine->priceWithPlan($lines, $plan, $shipping, new TaxQuote(123)));
        self::assertEquals(
            $engine->price($lines, $code, $shipping, new TaxQuote(123), true),
            $engine->priceWithPlan($lines, $plan, $shipping, new TaxQuote(123), true)
        );

        $discountTotal = $engine->price($lines, $code, $shipping, null)->discountTotal;
        self::assertSame(DiscountAllocation::allocate($lines, $code, $discountTotal), $plan->taxAllocations());
        self::assertSame(
            DiscountAllocation::taxableLines($lines, $code, $discountTotal),
            DiscountAllocation::taxableLinesFor($lines, $plan->taxAllocations())
        );
        self::assertSame(0, $plan->manualTotal());
    }

    public function testALineDiscountIsClampedToItsExtendedPrice(): void
    {
        $plan = ManualDiscounts::plan($this->lines([
            'l1' => new ManualDiscount('amount', 5000),
            'l2' => new ManualDiscount('percentage', 1000),
        ]), null, null, null);

        self::assertSame(3000, $plan->lineManual['l1'], 'never more than the line');
        self::assertSame(100, $plan->lineManual['l2'], '10% of 999 rounds half up');
        self::assertSame(['l1' => 3000, 'l2' => 100, 'l3' => 0], $plan->lineDiscounts);
        self::assertSame(3100, $plan->manualTotal());
    }

    public function testTheCodeIsTakenOffWhatTheLinesHaveLeft(): void
    {
        $plan = ManualDiscounts::plan(
            $this->lines(['l1' => new ManualDiscount('amount', 1000)]),
            ['type' => 'percentage', 'value' => 1000, 'product_scope' => null],
            null,
            null
        );

        // Remaining 2000 + 999 + 999 = 3998; 10% = 400, spread 200 / 100 / 100 by remaining amount.
        self::assertSame(400, $plan->codeAmount);
        self::assertSame(['l1' => 1200, 'l2' => 100, 'l3' => 100], $plan->lineDiscounts);
    }

    public function testTheOrderDiscountIsTheFinalWordOnWhatRemains(): void
    {
        $engine = new PricingEngine();
        $lines = $this->lines(['l2' => new ManualDiscount('amount', 99)]);
        $plan = ManualDiscounts::plan(
            $lines,
            ['type' => 'fixed', 'value' => 900, 'product_scope' => null],
            // "Call it 2500": what remains is 4998 - 99 - 900 = 3999, so take 1499 off.
            new ManualDiscount('amount', 1499),
            null
        );

        self::assertSame(1499, $plan->orderManualAmount);
        self::assertSame(99 + 900 + 1499, $plan->merchandiseDiscount());
        self::assertSame(2500, $engine->priceWithPlan($lines, $plan, null, null)->grandTotal);
        foreach ($lines as $line) {
            self::assertLessThanOrEqual(
                $line['unit_price'] * $line['quantity'],
                $plan->lineDiscounts[$line['line_uuid']],
                'no line goes below zero'
            );
        }
    }

    public function testNothingGoesBelowZero(): void
    {
        $engine = new PricingEngine();
        $lines = $this->lines(['l1' => new ManualDiscount('percentage', 10000)]);
        $plan = ManualDiscounts::plan(
            $lines,
            ['type' => 'fixed', 'value' => 999999, 'product_scope' => null],
            new ManualDiscount('amount', 999999),
            new ShippingQuote('std', 'Standard', 600)
        );

        self::assertSame(4998, $plan->merchandiseDiscount());
        self::assertSame(0, $plan->orderManualAmount, 'the code already took the rest');
        $totals = $engine->priceWithPlan($lines, $plan, new ShippingQuote('std', 'Standard', 600), null);
        self::assertSame(600, $totals->grandTotal, 'shipping is never reduced by a manual discount');
    }

    public function testAFreeShippingCodeStacksWithAnOrderDiscount(): void
    {
        $shipping = new ShippingQuote('std', 'Standard', 600);
        $lines = $this->lines();
        $plan = ManualDiscounts::plan(
            $lines,
            ['type' => 'free_shipping', 'value' => 0, 'product_scope' => null],
            new ManualDiscount('percentage', 5000),
            $shipping
        );

        self::assertSame(600, $plan->shippingWaiver);
        self::assertSame(2499, $plan->orderManualAmount);
        self::assertSame(2499 + 600, $plan->discountTotal());
        $totals = (new PricingEngine())->priceWithPlan($lines, $plan, $shipping, null);
        self::assertSame(0, $totals->shippingTotal);
        self::assertSame(2499, $totals->grandTotal);
    }

    public function testTheCapCountsLineAndOrderDiscountsTogether(): void
    {
        $plan = ManualDiscounts::plan(
            $this->lines(['l1' => new ManualDiscount('amount', 500)]),
            null,
            new ManualDiscount('amount', 499),
            null
        );

        ManualDiscounts::assertWithinCap($plan, 4998, 2000);
        ManualDiscounts::assertWithinCap($plan, 4998, 10000);

        try {
            ManualDiscounts::assertWithinCap($plan, 4998, 1998);
            self::fail('999 of 4998 is more than 19.98%');
        } catch (ValidationException $e) {
            self::assertStringContainsString('19.98%', (string) $e->firstError('manual_discount'));
        }
    }

    public function testInputValidation(): void
    {
        self::assertNull(ManualDiscount::fromInput(null));
        self::assertEquals(
            new ManualDiscount('percentage', 1000, 'loyal customer'),
            ManualDiscount::fromInput(['type' => 'percentage', 'value' => '1000', 'reason' => '  loyal customer '])
        );

        $bad = [
            'manual_discount' => 'ten percent',
            'manual_discount.type' => ['type' => 'bogus', 'value' => 1, 'reason' => 'r'],
            'manual_discount.value' => ['type' => 'percentage', 'value' => 10001, 'reason' => 'r'],
            'manual_discount.reason' => ['type' => 'amount', 'value' => 50, 'reason' => '  '],
        ];
        foreach ($bad as $field => $input) {
            try {
                ManualDiscount::fromInput($input);
                self::fail("expected a 422 on {$field}");
            } catch (ValidationException $e) {
                self::assertNotNull($e->firstError($field), $field);
            }
        }

        foreach ([0, -5, 1.5, 'x'] as $value) {
            try {
                ManualDiscount::fromInput(['type' => 'amount', 'value' => $value, 'reason' => 'r']);
                self::fail('a non-positive or non-integer amount is refused');
            } catch (ValidationException $e) {
                self::assertNotNull($e->firstError('manual_discount.value'));
            }
        }
    }
}
