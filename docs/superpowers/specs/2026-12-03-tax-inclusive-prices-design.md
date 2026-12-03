# Tax-Inclusive Prices — Design

**Status:** approved by owner 2026-12-03 (§9: D1–D4 all as recommended)
**Repo scope:** commerce only. Off by default; an install that never turns it on behaves as today.
**Target release:** 1.18.0 (minor: one new setting, one new optional contract, one additive column,
additive response keys)

## 1. Intent and why

In the UK, the EU, Australia and much of Africa, shelf and catalog prices include VAT/GST. A shop
there enters `unit_price = 1200` meaning "the customer pays 12.00, of which 2.00 is 20% VAT".
Commerce today only adds tax on top: every pricing path computes tax on the post-discount amount
and adds it, so that shop's 12.00 item checks out at 14.40.

The setting has to cover **every pricing path**, not only draft finalization. If storefront checkout
kept adding tax while admin drafts extracted it, the same basket would have two prices in one shop.

It belongs in Commerce because Commerce computes and freezes the totals (`commerce_orders.tax_total`,
`grand_total`, `commerce_order_lines.tax_amount`) in the checkout / finalization transaction, and
the tax calculators are Commerce's contracts. An app cannot post-correct a frozen order.

## 2. Where tax is computed today

Four call sites build a `TaxQuote` the same way, with three copies of `resolveTax()`:

| Path | Where |
|---|---|
| Storefront checkout quote | `CheckoutService::quote()` (`:140`) |
| Storefront order placement | `CheckoutService::placeOrderAttempt()` (`:349`) |
| Admin draft re-pricing | `DraftOrderService` (`:711`) |
| Admin draft finalization | `DraftFinalizationService` (`:326`) |

The pattern is `price(…, tax: null)` to get the pre-tax totals, then `resolveTax()`, then
`price(…, tax)`. `resolveTax()` calls `LineTaxCalculator::quoteDetailed()` (post-discount extended
line amounts plus effective shipping) when the bound calculator implements it. Otherwise it calls
`TaxCalculator::quote()` on the pre-tax grand total.

`PricingEngine::price()` always computes `grand = (subtotal − discount) + shipping + tax`.

The cart (`CartService:365`) prices without shipping or tax and is unaffected.

Both built-in calculators compute **exclusive** tax with house half-up rounding,
`intdiv(amount × bps + 5000, 10000)`:

- `FlatRateTaxCalculator`: once, on the aggregate base;
- `DbTaxCalculator::quoteDetailed()`: per line (rate by tax class and address), plus shipping
  through the first `shipping_taxable` standard rate. It returns a `TaxBreakdown`.

## 3. The setting

`commerce.tax.prices_include_tax` (`COMMERCE_TAX_PRICES_INCLUDE_TAX`, default `false`), read through
`CommerceSettings::pricesIncludeTax($context)`. Like every other store setting, it consults the
host-bound `CommerceSettingsOverride` first, so a host can set it **per business** at runtime.

When it's on, every price Commerce is given is **gross**: variant `unit_price`, fixed-amount
discounts, and shipping rates (§9 D2). Tax is extracted from what the customer pays instead of being
added to it.

## 4. Contract: extraction lives in the calculator

Commerce can't extract tax from outside a calculator, because only the calculator knows the rate
(the database calculator picks it per line from tax class and address). Back-solving the rate from
an exclusive quote is off by a minor unit after rounding. So the calculator does the extraction.

A new **optional** contract, `Contracts\InclusiveTaxCalculator`, with the same shapes as the
existing two:

```php
interface InclusiveTaxCalculator
{
    /** The tax contained in $grossAmount (not added to it). */
    public function quoteInclusive(ApplicationContext $context, int $grossAmount, array $shippingAddress): TaxQuote;

    /**
     * Same input as LineTaxCalculator::quoteDetailed(), but every `taxable_amount` and
     * $shippingAmount is gross; returns the tax contained in them (same TaxBreakdown rules).
     */
    public function quoteDetailedInclusive(
        ApplicationContext $context,
        array $taxableLines,
        int $shippingAmount,
        array $shippingAddress
    ): TaxQuote;
}
```

`TaxCalculator` and `LineTaxCalculator` are unchanged, so no implementor breaks.
`FlatRateTaxCalculator`, `DbTaxCalculator` and `DelegatingTaxCalculator` implement the new contract.

Extraction uses the same half-up house rounding, `tax = intdiv(gross × bps + ⌊(10000+bps)/2⌋, 10000 + bps)`.
It applies per line in `DbTaxCalculator` and on the aggregate in `FlatRateTaxCalculator`, each
calculator keeping the granularity it already has (§9 D1).

When the setting is on and the bound calculator does **not** implement `InclusiveTaxCalculator`,
pricing **fails closed** with `TaxConfigurationException` rather than adding tax on top of a gross
price (§9 D4). `DiagnosticsReport` gains a check that flags this before the first sale fails.

## 5. One tax resolver, one totals rule

The three `resolveTax()` copies collapse into one `Tax\TaxResolver` service that reads the mode and
picks the right call:

| Mode | Calculator implements | Call |
|---|---|---|
| exclusive | `LineTaxCalculator` | `quoteDetailed()` (as today) |
| exclusive | only `TaxCalculator` | `quote(preTax grand)` (as today) |
| inclusive | `InclusiveTaxCalculator` | `quoteDetailedInclusive()` if it is also a `LineTaxCalculator`, else `quoteInclusive(preTax grand)` |
| inclusive | anything else | `TaxConfigurationException` |

`PricingEngine::price()` gains `bool $taxIncluded = false`. When it's true,
`grand = (subtotal − discount) + shipping` and `taxTotal` is reported but not added. All four paths
pass the mode they resolved with, so a quote and the order it produces always agree.

The mode is read once per pricing call. Draft finalization uses the mode **at finalization**: it
re-prices from the catalog anyway, and a draft carries no frozen totals until then.

## 6. Frozen on the order

A new migration (026) adds `commerce_orders.prices_include_tax` (boolean, not null, default
`false`). It is written in the same insert as `tax_total`. Existing orders read as `false`, which is
what they were. The mode is per order because a business can switch it, and every later reader
needs to know which formula produced that order's totals:

- **Admin and storefront projections** expose `prices_include_tax`.
- **`InvoiceData`** exposes it (under `order`, so every `totals` value stays an integer), so an
  invoice says "Includes VAT 2.00" instead of adding a tax line.
- **Payment-link views** expose it beside their totals, for the same reason.
- **Sales report:** unchanged. `grand_total` includes the tax in both modes, so
  `grand − tax` is revenue net of tax for every order, mixed modes included. The report already
  sums both columns.
- **Order lines:** `tax_amount` is the tax contained in the line, so the per-line tax attribution
  meaning is unchanged.

## 7. Marketplace

`SellerAllocationCalculator` asserts `Σ allocated_total_s = grand_total`, where
`allocated_total_s = merchandise − discount + shipping + tax`. On an inclusive order the tax is
already inside merchandise and shipping. So the calculator takes the order's mode, and inclusive
orders use `allocated_total_s = merchandise − discount + shipping`. `allocated_tax` stays as the
seller's share of the contained tax: line-detailed when there is a breakdown, largest-remainder
otherwise, as today.

Commission basis (`CommissionCalculator`, "tax is outside the basis") is decision §9 D3.

Two later readers of the split depend on the mode too, and read it from the order:

- `ReserveService`'s guardrail asserts `subtotal − discount = attributed_total − shipping − tax`.
  On an inclusive order the tax is not in `attributed_total` on top, so it asserts
  `attributed_total − shipping`. The reserve base itself is unchanged (post-discount merchandise
  less commission): a reserve is a hold that is released, not a charge.
- `ChargebackService` distributes a seller's `attributed_total` across its lines weighted by line
  cash, `line_total − discount + tax_amount`. On an inclusive order the line cash already
  contains `tax_amount`, so the weight is `line_total − discount`.

## 8. Testing

- **Calculators:**
  - extraction for both built-ins at 0, 1 and large amounts;
  - per-line breakdown sums;
  - `shipping_taxable` handling;
  - round-trip property: `extract(gross) + net == gross`, and for a 20% rate with
    gross = 1200, extract = 200.
- **Each of the four paths** in both modes: totals agree between quote and placed order;
  `grand_total` doesn't add the tax; a fixed discount and free shipping both work.
- **Failing closed:** a third-party exclusive-only calculator in inclusive mode throws
  `TaxConfigurationException` and no order is written.
- **Marketplace:** the allocation invariant holds on an inclusive split order (SQLite plus the
  MySQL and PostgreSQL ServerLane runs).
- **Migration 026:** schema verifier proof flips with the migration; existing rows read as false.

## 9. Decisions (owner, 2026-12-03: each as recommended)

- **D1. Rounding granularity.** *Recommended:* keep each calculator's existing granularity: per line
  in `DbTaxCalculator` (needed for the line breakdown and seller attribution), and on the aggregate
  in `FlatRateTaxCalculator`. *Alternative:* always extract once per order and allocate down to
  lines. That is closer to some tax authorities' "per invoice" rule, but it changes today's
  exclusive per-line behaviour too.
- **D2. Shipping prices.** *Recommended:* gross in inclusive mode, like product prices. The tax
  inside shipping is extracted when a `shipping_taxable` rate applies, and nothing is extracted
  when shipping is untaxed. *Alternative:* shipping stays net and tax is added on top. That mixes
  modes inside one order, and shoppers in inclusive markets don't expect it.
- **D3. Marketplace commission basis on inclusive orders.** *Recommended:* the seller's
  post-discount merchandise **net of its contained tax** (`merchandise − discount − line tax`),
  keeping today's rule that tax is outside the basis. The platform doesn't take commission on
  VAT the seller must remit. *Alternative:* commission on the gross price. Simpler, but the
  basis would include tax.
- **D4. A third-party calculator without inclusive support.** *Recommended:* fail closed with
  `TaxConfigurationException`, plus the diagnostics check. *Alternative:* fall back to adding tax,
  which silently overcharges.
