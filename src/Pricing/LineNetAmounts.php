<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Pricing;

use Glueful\Extensions\Commerce\Support\LargestRemainder;

/**
 * Each order line's net sales and charged amount, worked out once when the order is placed
 * and stored on the line (`commerce_order_lines.net_amount` / `charged_amount`), like cost.
 *
 * - `net_amount`: the line's extended price, less its share of every merchandise discount,
 *   less the tax it contains. Net sales excluding tax, after discounts.
 * - `charged_amount`: what the customer paid for the line, shipping excluded: the discounted
 *   price plus its tax on an exclusive order, the discounted price itself on an inclusive one.
 *
 * So `charged_amount = net_amount + the line's tax` in both tax modes, and a refund line's net
 * part is its amount scaled by `net_amount / charged_amount` (see the products report).
 *
 * The line's tax comes from the quote's {@see TaxBreakdown} when the calculator worked tax out
 * per line. An aggregate calculator returns one figure covering merchandise and shipping, so it
 * is split by largest remainder over each line's discounted amount and the shipping total.
 *
 * These are reporting figures only. Marketplace attribution keeps its own `discount_amount` /
 * `tax_amount` inputs, and nothing here changes them.
 */
final class LineNetAmounts
{
    /** The shipping share's weight key; a colon never appears in a line uuid. */
    private const SHIPPING_KEY = ':shipping';

    /**
     * @param list<array<string,mixed>> $lines priced lines (`line_uuid`, `unit_price`, `quantity`)
     * @param array<string,int> $lineDiscounts line_uuid => the line's whole merchandise discount
     * @param bool $inclusive the order's `prices_include_tax`
     * @return array<string,array{net_amount:int, charged_amount:int}> keyed by line_uuid
     */
    public static function compute(
        array $lines,
        array $lineDiscounts,
        TaxQuote $tax,
        Totals $totals,
        bool $inclusive
    ): array {
        $discounted = [];
        foreach ($lines as $line) {
            $lineUuid = (string) $line['line_uuid'];
            $extended = (int) $line['unit_price'] * (int) $line['quantity'];
            $discounted[$lineUuid] = max(0, $extended - ($lineDiscounts[$lineUuid] ?? 0));
        }

        $taxByLine = self::taxByLine($discounted, $tax, $totals);

        $amounts = [];
        foreach ($discounted as $lineUuid => $amount) {
            $lineTax = $taxByLine[$lineUuid] ?? 0;
            $amounts[$lineUuid] = $inclusive
                ? ['net_amount' => $amount - $lineTax, 'charged_amount' => $amount]
                : ['net_amount' => $amount, 'charged_amount' => $amount + $lineTax];
        }

        return $amounts;
    }

    /**
     * @param array<string,int> $discounted line_uuid => discounted extended amount
     * @return array<string,int> line_uuid => the line's tax
     */
    private static function taxByLine(array $discounted, TaxQuote $tax, Totals $totals): array
    {
        if ($tax->breakdown !== null) {
            return $tax->breakdown->taxByLine();
        }
        if ($totals->taxTotal <= 0 || $discounted === []) {
            return [];
        }

        $shares = LargestRemainder::distribute(
            $discounted + [self::SHIPPING_KEY => max(0, $totals->shippingTotal)],
            $totals->taxTotal
        );
        unset($shares[self::SHIPPING_KEY]);

        return $shares;
    }
}
