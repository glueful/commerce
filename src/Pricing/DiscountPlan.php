<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Pricing;

/**
 * Every discount on one priced draft, worked out line by line (manual draft discounts design
 * §4), as {@see ManualDiscounts::plan()} computes it.
 */
final readonly class DiscountPlan
{
    /**
     * @param array<string,int> $lineDiscounts line_uuid => the line's whole `discount_amount`
     *   (its own manual discount + its share of the code + its share of the order discount);
     *   every priced line is present, 0 included
     * @param array<string,int> $lineManual line_uuid => the line's own clamped manual discount
     */
    public function __construct(
        public array $lineDiscounts,
        public array $lineManual,
        public int $codeAmount,
        public int $shippingWaiver,
        public int $orderManualAmount,
    ) {
    }

    /** The merchandise part of `discount_total`: Σ line `discount_amount`. */
    public function merchandiseDiscount(): int
    {
        return array_sum($this->lineDiscounts);
    }

    /** `discount_total`: merchandise discounts plus a `free_shipping` code's waiver. */
    public function discountTotal(): int
    {
        return $this->merchandiseDiscount() + $this->shippingWaiver;
    }

    /** What operators took off by hand: line discounts and the order discount, clamped. */
    public function manualTotal(): int
    {
        return array_sum($this->lineManual) + $this->orderManualAmount;
    }

    /**
     * The line allocations {@see \Glueful\Extensions\Commerce\Tax\TaxResolver} subtracts from
     * each line's extended price; only non-zero entries, like `DiscountAllocation::allocate()`.
     *
     * @return array<string,int>
     */
    public function taxAllocations(): array
    {
        return array_filter($this->lineDiscounts, static fn (int $amount): bool => $amount > 0);
    }
}
