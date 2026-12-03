<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Pricing;

use Glueful\Extensions\Commerce\Support\LargestRemainder;
use Glueful\Validation\ValidationException;

/**
 * The one place a draft's discounts are stacked (manual draft discounts design §4, §9 D1), used
 * by draft repricing and draft finalization:
 *
 * 1. each line's own manual discount, clamped to its extended price;
 * 2. the discount code, on what the eligible lines have left, spread over them by largest
 *    remainder (a `free_shipping` code waives shipping instead);
 * 3. the order's manual discount, on what every line has left, spread the same way.
 *
 * Nothing goes below zero. With no manual discount, the code's amount and its spread are exactly
 * {@see PricingEngine::price()}'s and `DiscountAllocation::allocate()`'s.
 */
final class ManualDiscounts
{
    /**
     * @param list<array<string,mixed>> $lines priced lines (`line_uuid`, `product_uuid`,
     *   `unit_price`, `quantity`, optional `manual_discount` => ?ManualDiscount)
     * @param array<string,mixed>|null $code the resolved discount code row
     */
    public static function plan(
        array $lines,
        ?array $code,
        ?ManualDiscount $orderDiscount,
        ?ShippingQuote $shipping,
    ): DiscountPlan {
        $remaining = [];
        $lineManual = [];
        foreach ($lines as $line) {
            $uuid = (string) $line['line_uuid'];
            $extended = (int) $line['unit_price'] * (int) $line['quantity'];
            $manual = $line['manual_discount'] ?? null;
            $lineManual[$uuid] = $manual instanceof ManualDiscount ? $manual->amountOn($extended) : 0;
            $remaining[$uuid] = $extended - $lineManual[$uuid];
        }
        $discounts = $lineManual;

        $codeAmount = 0;
        $waiver = 0;
        if ($code !== null) {
            $type = (string) ($code['type'] ?? '');
            if ($type === 'free_shipping') {
                $waiver = $shipping?->amount ?? 0;
            } elseif ($type === 'percentage' || $type === 'fixed') {
                $eligible = self::eligible($lines, $remaining, $code['product_scope'] ?? null);
                $base = array_sum($eligible);
                $computed = $type === 'percentage'
                    ? intdiv($base * (int) $code['value'] + 5000, 10000)
                    : (int) $code['value'];
                $codeAmount = max(0, min($computed, $base));
                self::spread($eligible, $codeAmount, $discounts, $remaining);
            }
        }

        $orderAmount = 0;
        if ($orderDiscount !== null) {
            $weights = $remaining;
            $orderAmount = $orderDiscount->amountOn(array_sum($weights));
            self::spread($weights, $orderAmount, $discounts, $remaining);
        }

        return new DiscountPlan($discounts, $lineManual, $codeAmount, $waiver, $orderAmount);
    }

    /**
     * The operator cap (design §9 D2): manual discounts, line and order together, may take at
     * most `$maxBps` basis points of the merchandise subtotal. 10000 is no cap.
     *
     * @throws ValidationException a 422 on `manual_discount`
     */
    public static function assertWithinCap(DiscountPlan $plan, int $subtotal, int $maxBps): void
    {
        if ($maxBps >= 10000 || $plan->manualTotal() * 10000 <= $subtotal * $maxBps) {
            return;
        }

        throw ValidationException::forField(
            'manual_discount',
            sprintf(
                'Manual discounts may take at most %s%% of the merchandise on this order.',
                rtrim(rtrim(number_format($maxBps / 100, 2, '.', ''), '0'), '.')
            )
        );
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @param array<string,int> $remaining
     * @return array<string,int> line_uuid => remaining amount, eligible lines only
     */
    private static function eligible(array $lines, array $remaining, mixed $scope): array
    {
        $allowed = is_array($scope) ? array_fill_keys(array_map('strval', $scope), true) : null;
        $eligible = [];
        foreach ($lines as $line) {
            if ($allowed !== null && !isset($allowed[(string) $line['product_uuid']])) {
                continue;
            }
            $uuid = (string) $line['line_uuid'];
            $eligible[$uuid] = $remaining[$uuid];
        }

        return $eligible;
    }

    /**
     * Spread `$amount` over `$weights` by largest remainder (ties by ascending line uuid) and
     * book it on each line.
     *
     * @param array<string,int> $weights
     * @param array<string,int> $discounts
     * @param array<string,int> $remaining
     */
    private static function spread(array $weights, int $amount, array &$discounts, array &$remaining): void
    {
        if ($amount <= 0 || array_sum($weights) <= 0) {
            return;
        }
        foreach (LargestRemainder::distribute($weights, $amount) as $uuid => $share) {
            $discounts[$uuid] += $share;
            $remaining[$uuid] -= $share;
        }
    }
}
