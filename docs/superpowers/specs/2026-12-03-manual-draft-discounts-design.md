# Manual Draft Discounts — Design

**Status:** approved by owner 2026-12-03 (§9: D1–D3 all as recommended)
**Repo scope:** commerce only. Additive: a draft that never gets a manual discount behaves as
today.
**Target release:** 1.18.0, with tax-inclusive prices (one additive migration, additive request
and response keys).

## 1. Intent and why

At a counter or on the phone, an operator gives a discount on the spot: "10% off this one", or
"call it 50 even". That needs no pre-created code, no usage limits and no buyer identity. It's a
decision by a named person, for a reason, on one order. Today an admin draft can only take a
discount **code** (`commerce_discounts`), so an operator has to create a single-use code for
each concession, and the order doesn't record who gave it or why.

This belongs in Commerce because Commerce computes and freezes the order's money at finalize.
An app can't apply a discount after the fact without breaking `discount_total`, the tax base
and the line detail that refunds and reports read.

## 2. What exists today (verified)

- **One discount per priced order.** `PricingEngine::price(lines, ?discount, …)` takes one
  discount array (`percentage` | `fixed` | `free_shipping`, optional `product_scope`).
  `discount_total = min(computed, base)`, and the subtotal floors at zero.
- **Tax base.** `TaxResolver` passes the discount to `DiscountAllocation::taxableLines()`, which
  spreads the discount total over eligible lines by largest remainder. Each line's
  `taxable_amount = extended − allocation`.
- **Draft money.** `DraftOrderService::commit()` reprices on every mutation: advisory totals,
  money never client-supplied, one revision CAS. `DraftFinalizationService` reprices from
  authoritative lines, so the advisory totals are discarded.
- **Line detail.** `commerce_order_lines.discount_amount` (bigint, default 0) exists, but only
  the marketplace partition writes it. Non-partitioned orders, drafts included, leave it 0.
- **Audit.** `commerce_order_events` rows (`DraftOrderEvents`) are internal bookkeeping, not
  dispatched events.
- **Refunds** cap on `grand_total − refunded_total`; line amounts aren't capped by
  `line_total`. **No change needed.**
- **Product sales report** sums `line_total`, gross before any discount. That is already true
  for code discounts, so it is out of scope (§8).
- **Drafts never partition** (marketplace purchasables are refused as draft lines), so seller
  allocation and commission are untouched.
- **Authority.** Every draft mutation is the `orders` resource's `manage` ability.

## 3. The model

Two kinds of manual discount, both optional and both on a draft only:

| Kind | Where | Shape |
|---|---|---|
| **Line discount** | one per draft line | `{type: amount\|percentage, value, reason}` |
| **Order discount** | one per draft | `{type: amount\|percentage, value, reason}` |

- `amount` is minor units in the store currency (gross, if prices include tax). `percentage` is
  basis points, 1 to 10000.
- `reason` is required: 1 to 255 characters, trimmed.
- The **actor** is the authenticated admin, recorded server-side and never accepted from the
  body, with a timestamp.
- Setting a discount again replaces it. `null` removes it.
- **Never below zero.** A line discount is clamped to its line's extended price. The order
  discount is clamped to what remains after line discounts and any code (§9 D1). The clamped
  amount, not the requested one, is what's charged and recorded.

## 4. Pricing order and the totals rule

Computed in one place, a new pure `Pricing\ManualDiscounts` used by both draft services and by
nothing else:

1. **Line discounts.** Each line gets
   `line_discount = min(extended, amount | round_half_up(extended × bps / 10000))`.
2. **Code discount** (if any, as today). Its base is the post-line-discount amounts (§9 D1).
3. **Order discount.** Applied to the merchandise remaining after steps 1 and 2. It is spread to
   lines by largest remainder over each line's remaining amount, so tax and the line detail stay
   exact.
4. `discount_total = Σ line discounts + code discount + order discount`. Shipping is never
   reduced by a manual discount; only a `free_shipping` code does that.

**Per-line detail.** Each line's `discount_amount` is its own line discount plus its share of
the code and order discounts. `Σ discount_amount` equals the merchandise part of
`discount_total`; a `free_shipping` code's waiver is not line merchandise.

**Tax.** The taxable base per line is `extended − discount_amount`, the same quantity
`DiscountAllocation` computes today. `TaxResolver` gains an optional precomputed per-line
allocation, so the exclusive, inclusive, line-detailed and aggregate calculators all see the
discounted amounts. With no manual discount, the allocation is exactly today's and the output is
byte-identical.

## 5. Storage (migration 027)

- **`commerce_order_lines`:**
  - `manual_discount_type` (string 16, nullable), `manual_discount_value` (bigint, nullable),
    `manual_discount_reason` (string 255, nullable);
  - `manual_discount_actor_uuid` (string 12, nullable), `manual_discount_at` (datetime,
    nullable).
- **`commerce_orders`:** the same five columns for the order discount.
- **`discount_amount`** on every draft line is written on each reprice (advisory) and frozen at
  finalize, so finalized draft orders always carry the line detail.

Columns rather than an adjustments table: there is exactly one manual discount per line and one
per order, the values travel with the line and order rows through every existing reader, and
the history lives in the audit rows (§6).

## 6. API and audit

- `PATCH /orders/drafts/{uuid}` accepts `manual_discount` (object or `null`).
- `POST /orders/drafts/{uuid}/lines` and `PATCH /orders/drafts/{uuid}/lines/{lineUuid}` accept
  `manual_discount` (object or `null`).
- Both ride the existing revision CAS and transaction, so a stale revision is the usual 409. A
  malformed discount is a 422 on `manual_discount.{type|value|reason}`.
- Every apply, replace and removal writes one internal `commerce_order_events` row:
  - `draft_discount_set` / `draft_discount_cleared`;
  - data: scope (`order` or line uuid), type, value, reason, the clamped amount at that moment,
    and the actor.
  - These rows carry into the finalized order's trail, like `draft_finalized`.
- **Responses:** the draft and admin order projections, and the draft and finalize line
  projection, publish `manual_discount` (`{type, value, reason, actor_uuid, at}` or `null`) and
  each line's `discount_amount`. The **storefront** projection publishes neither: the reason and
  actor are internal.
- **Invoice data:** each line gains `discount_minor` (its `discount_amount`), an integer like
  the other `*_minor` keys. The order-level reason is not on the invoice.

## 7. Finalize

Finalize reprices from authoritative lines, as today, and applies the stored manual discounts
through the same `ManualDiscounts`:

- Percentages recompute on the authoritative price.
- Amounts are clamped again to the authoritative line and order amounts. Price drift is already
  refused by `LINE_DRIFT`, so the clamp only matters if a code changes.
- `discount_amount` is frozen per line, together with `discount_total`.
- The manual-discount columns are kept as they are: they are the record of who gave what.

## 8. Out of scope

- **Storefront carts:** manual discounts are an operator tool.
- **Discounting shipping manually:** an operator selects a different method.
- **Approval workflows and per-operator limits:** see §9 D2 for the one limit considered.
- **Net revenue in the product sales report:** it reports gross `line_total` today for code
  discounts too. Making it net is its own change, and now possible because draft lines will
  carry `discount_amount`.

## 9. Decisions

- **D1. With a discount code on the same draft.** *Recommended:* they stack in a fixed order:
  line discounts, then the code (on the post-line-discount amounts), then the order discount (on
  what remains). The operator's order discount is the final word ("call it 50"), and nothing goes
  below zero. *Alternative:* a manual order discount and a code are mutually exclusive (422 if
  both). Simpler, but a walk-in with a voucher plus a goodwill discount needs a workaround.
- **D2. Who may give one.** *Recommended:* the existing `orders` `manage` authority, plus an
  optional cap `commerce.orders.draft_manual_discount_max_bps`
  (`COMMERCE_ORDER_DRAFT_MANUAL_DISCOUNT_MAX_BPS`, default `10000` = no cap). The cap limits the
  effective manual discount on the order (line and order discounts together) as a share of
  merchandise; above it, a 422. *Alternative:* a separate
  `orders` ability (for example `discount`). That gives finer control, but adds a new permission
  every host must grant before the feature works.
- **D3. Line discounts on `recalculate` and quantity changes.** *Recommended:* the discount stays
  on the line. A percentage follows the new extended price; an amount is re-clamped. Removing the
  line removes its discount, and an audit row records the clearing. *Alternative:* any quantity
  change clears the line's discount. Safer against stale concessions, but surprising for "10% off
  this item".
