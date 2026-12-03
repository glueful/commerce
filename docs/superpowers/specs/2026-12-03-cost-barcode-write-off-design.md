# Cost Price, Barcodes and Write-off Reasons — Design

**Status:** approved by owner 2026-12-03 (§10 decisions recorded; §7 margin formula corrected;
§5.1 seller variant PATCH, §5.3 movement-cost sources, §5.4 production fail-closed and §5.6 lookup
without cost approved with the implementation plan)
**Repo scope:** commerce only. Additive; an install that sets none of the new fields behaves as today.
**Target release:** 1.17.0 (minor: additive schema, additive response keys, one validation tightening
called out under §5.5)

## 1. Intent and why

Inventory and point-of-sale applications built on Commerce need three things Commerce does not
have today:

- **Cost price**, for gross margin, stock valuation and the value of written-off stock.
- **Write-off reasons**, so a stock decrease says *why* (damaged, expired, lost, …) in a form that
  can be counted and reported.
- **Barcodes**, so a till can scan an item and add it to a walk-in sale.

Storefronts benefit from the same primitives: product feeds want a GTIN, and operators want margin
next to revenue.

Each belongs **in Commerce** rather than in the consuming app for the same reason stock locations
did (stock-locations design §1): Commerce owns the write the feature depends on.

- **Cost** has to be frozen onto the order line *in the checkout / draft-finalization transaction*,
  next to `unit_price` and the commission snapshot, which are already immutable checkout facts
  (`commerce_order_lines`, migration 004). An app reading the variant's cost after the fact gets
  whatever the cost is *then*, and margins drift every time a cost changes.
- **Write-off reasons** are only trustworthy if Commerce validates them where the movement is
  written. Today `reason` is free text: `StockAdjustmentData::$reason` carries only the `string`
  rule, the CLI accepts anything, and a manual adjustment can claim a system reason (`order`,
  `transfer_in`, …), which corrupts the movement history every report reads.
- **Barcode lookup** is a tenant-scoped, indexed read over `commerce_variants`; the walk-in sale it
  feeds is Commerce's own admin draft order (`AdminOrderDraftController`). An app-side map would
  add a round trip per scan and could disagree with the catalog.

What stays in the consuming app: supplier purchase orders and receiving documents, the valuation
*method* (FIFO, weighted average), reorder points, and POS session/till/cash handling. Commerce
records the facts (cost per variant, cost per movement, cost per sold line); the app computes
policy on top.

## 2. Goals

1. A variant can carry a **cost price** (minor units, the variant's currency), set and cleared by
   admins and by the owning seller.
2. Every order line **snapshots the unit cost** at the moment its price is made authoritative
   (checkout; draft finalization), and the snapshot never changes afterwards.
3. Every stock movement **snapshots the unit cost** in effect when it was written; a `received`
   adjustment may supply the cost of that receipt.
4. Manual stock adjustments use a **closed, extensible set of reasons**, with direction rules
   (a write-off can only decrease stock) and an optional free-text **note**. System reasons can no
   longer be claimed by a manual adjustment.
5. A variant can carry a **barcode**, and an admin **lookup by scanned code** resolves it (barcode
   first, then SKU) to the variant(s) ready to add to a draft order.
6. Cost is **never** visible to shoppers: not in storefront catalog, cart, checkout or order
   responses, nor in any storefront-facing projection.
7. The product sales report gains **cost and gross margin** derived from the line snapshots, on the
   same basis it already reports revenue and refunds (§7).

## 3. Non-goals (this release)

- Valuation methods (FIFO, LIFO, weighted average) and cost layers. Commerce stores facts; the app
  computes valuation from movements.
- Supplier records, purchase orders, goods-received notes.
- Per-location cost. Cost is per variant.
- Cost of add-ons. `unit_price` includes add-on price deltas (`PurchasableLineResolver`); the cost
  snapshot covers the variant only and says so in the API docs.
- Multiple barcodes per variant (case packs, alternate GTINs). One barcode per variant; a second
  table can come later without changing this one's meaning.
- GTIN check-digit enforcement. In-store codes (Code 128, internal numbering) are legitimate
  barcodes (§10, decision 2). GTIN validation can come later as a separate capability.
- Backfilling cost onto historical order lines or movements. Old rows stay `NULL` ("unknown"),
  never `0`.

## 4. Anti-goals (failure even if it "works")

- Cost appearing in any shopper-facing response, including by riding an internal array into a
  response that passes rows through.
- A cost of `0` standing in for "unknown". `NULL` means unknown; `0` means free stock. Reports must
  not count unknown cost as zero.
- A rewrite of an existing line's or movement's cost snapshot after it is written — the same rule as
  `unit_price` and the commission columns.
- Any change to behavior or response shape for an install that never sets a cost, a barcode or a
  non-default reason, beyond the additive keys listed in §7 and the validation tightening in §5.5.
- Editing a shipped migration. Commerce is published; all schema goes into a new migration (§6).

## 5. Design

### 5.1 Cost price on the variant

`commerce_variants.cost_price` `bigint NULL`: minor units, in the variant's `currency` (the same
currency as `price`; `DraftFinalizationService`'s `LINE_CURRENCY` check already guarantees the
variant currency is the store currency at sale time). Validation: integer `>= 0` or `null`.

Write paths, mirroring every place `compare_at_price` is handled today:

- `CatalogService` create-with-variants and add-variant inserts.
- `CatalogService::updateVariant()` raw-body path: an explicit `null` clears, an omitted key keeps
  (the same semantics `shipping_class_uuid` already has).
- DTOs: `CreateVariantData`, `ProductVariantData`, `UpdateVariantData` (documentation schema).
- `AdminProductController::variantPayload()` / `productVariantPayload()`.
- `SellerCatalogController::storeVariant()` for a seller's new variants, and a new, narrow
  `PATCH /seller/{sellerUuid}/variants/{variantUuid}` that accepts **only** `cost_price` and
  `barcode` (any other key is a 422 naming it). Sellers have no other variant update route. The
  ownership check (variant → live product → `seller_uuid`) is re-run **inside** the update
  transaction, after the product-row lock the variant patch already takes
  (`claimCatalogRevision`), so a concurrent seller reassignment cannot be overtaken by a check made
  before the lock.

Read paths: admin and seller product reads return whole variant rows (`VariantRepository::forProduct`
/ `forProducts`), so `cost_price` appears there with no further change. The storefront
`ProductController` already uses a public variant allowlist; `cost_price` is **not** added to it.

**Who sees cost (§10, decision 1).** On a marketplace, the operator sees every variant's cost,
including the cost a seller entered: admin reads return whole rows and are not filtered by seller.
A seller sees only the costs of their own variants, because seller reads are already scoped to the
seller's products. Entering cost is optional for sellers: a variant without one is reported as
unknown cost (§7), never as zero. The README's marketplace section and the seller variant API
documentation say this in so many words, so a seller knows the operator can read what they enter.

**Cost does not follow a product to a new owner (owner decision, 2026-12-03).** When a product
changes owner (adoption or transfer, `SellerAttributionService::assign()`), every variant's
`cost_price` is cleared in the same transaction, after the product-row lock. Otherwise the new
seller would see the previous owner's cost. Reassigning to the current owner, or a reassignment
that aborts, leaves it as it is. `barcode` is public and kept. Order lines keep their own
`unit_cost` snapshot (§5.2), so past margins are unaffected.

### 5.2 Cost snapshot on order lines

`commerce_order_lines.unit_cost` `bigint NULL`. Written once, from the variant's `cost_price` at the
moment the line is priced authoritatively:

- **Checkout:** `PurchasableLineResolver` gains `ResolvedLine::$unitCost` (`?int`). It reaches the
  row through `CartService::pricedLines()` → `OrderRepository::orderLineRow()`.
- **Draft orders:** `DraftOrderService::lineRow()` writes the advisory value when the line is added;
  `DraftFinalizationService::lineChanges()` overwrites it with the authoritative value at
  finalization, in the same in-place update that already refreshes `unit_price` (step 9). After
  finalization it never changes again.

Refunds do not touch `unit_cost`; the cost of a refunded quantity is the original line's
`unit_cost`. The snapshot is the variant cost only (§3).

**Cart response: already fixed (prerequisite, landed ahead of this release).**
`CartService::pricedLines()` returns the full internal snapshot because checkout persists it
verbatim. The storefront cart endpoints and the checkout quote passed those lines through, sending
the commission keys (and, from quote, the raw add-on snapshot) to shoppers; the cart responses also
carried the raw cart row. Both now go through `StorefrontCartProjection`, a closed allowlist
(CHANGELOG `[Unreleased]`, Fixed). `unit_cost` is not on that allowlist, so adding it to
`pricedLines()` cannot reach a shopper.

Every other line projection is already an allowlist and stays unchanged: storefront
`OrderController::lineRow()`, `StorefrontOrderProjection` (lines are built by `lineRow`),
`AdminOrderController::linesProjection()`, and the seller webhook `order.placed` line shape. The
admin order line projection **adds** `unit_cost`, so operators see it per line.

### 5.3 Cost snapshot on stock movements

`commerce_stock_movements.unit_cost` `bigint NULL`, written by `StockRepository::recordMovement()`
(the single movement writer) and by `restock()`. Where the cost comes from depends on the movement:

| Movement | `unit_cost` |
| --- | --- |
| `order`, `release`, `refund_restock` | the order line's `unit_cost` snapshot, so the movement and the line carry the same cost and a later cost edit cannot make them disagree |
| `transfer_out` / `transfer_in` | the variant's `cost_price`, resolved **once per variant** per transfer; both movements of the pair carry that same value |
| manual `received` with `unit_cost` | the supplied receipt cost |
| any other manual adjustment | the variant's `cost_price` at write time |

`NULL` wherever the source is unknown (a line without a snapshot, a variant without a cost).

A manual `received` adjustment may pass `unit_cost` from the admin endpoint, the CLI **and the
seller endpoint** (§10, decision 4). A seller's goes through the existing seller-ownership check
(`adjustForSeller()`) and the same validation as the admin's. It never changes the variant's
`cost_price`: how a receipt moves the standing cost is the app's valuation method (§3).

The movement history endpoint (`GET /commerce/admin/stock/movements`) adds `unit_cost` and `note`
(§5.4) to its rows.

### 5.4 Write-off reasons and notes

Reasons split into two sets.

**System reasons** — written only by Commerce's own code paths, never accepted from a caller:
`order`, `release`, `refund_restock`, `transfer_in`, `transfer_out`.

**Manual reasons** — accepted by `InventoryService::adjustAt()` (the only path behind the admin
adjust endpoint, the seller adjust endpoint and `commerce:stock:adjust`):

| Reason | Direction | Meaning |
| --- | --- | --- |
| `adjustment` | either | Unclassified correction (the existing default; kept) |
| `manual` | either | Legacy alias the CLI has always defaulted to; kept so old scripts work |
| `count_correction` | either | Result of a stock count |
| `received` | increase | Stock received (may carry `unit_cost`, §5.3) |
| `found` | increase | Previously lost stock found |
| `returned_to_supplier` | decrease | Sent back to the supplier |
| `damaged` | decrease | Write-off: damaged |
| `expired` | decrease | Write-off: past its expiry date |
| `spoiled` | decrease | Write-off: spoiled before its expiry date (or with none) |
| `lost` | decrease | Write-off: lost or missing |
| `theft` | decrease | Write-off: stolen |
| `internal_use` | decrease | Used by the business, not sold |

`damaged`, `expired`, `spoiled`, `lost`, `theft` and `internal_use` are the built-in **write-off**
reasons. Every write-off is decrease-only. The effective write-off set is the built-in set plus any
configured reason marked as a write-off (below); one resolver (`StockReasons`) answers "is this a
write-off?" so the rules, the filter and any report use the same list.

Rules, enforced in `adjustAt()` so every entry point gets them:

- An unknown reason is a 422 on `reason`.
- A system reason is a 422 on `reason` ("reserved for Commerce").
- A direction-bound reason with a delta of the wrong sign is a 422 on `delta`.
- `unit_cost` is accepted only with `received` (otherwise a 422 on `unit_cost`) and must be `>= 0`.

Extensibility: `commerce.stock.adjustment_reasons` (config) adds app-defined manual reasons:

```php
'adjustment_reasons' => [
    'sample' => ['direction' => 'decrease', 'write_off' => true],
    'recount' => ['direction' => 'either'],
],
```

- `direction` is required: `increase`, `decrease` or `either`.
- `write_off` is optional (default `false`). `write_off: true` is allowed **only** with
  `direction: decrease` (§10, decision 3); a configured write-off then appears in the `write_off=1`
  filter alongside the built-in ones.
- A name may not reuse a system or built-in reason, and must be `[a-z0-9_]`, at most 24 characters
  (the column width).
- Invalid config (unknown direction, `write_off: true` on a non-decrease reason, a reused or
  malformed name) fails at boot outside production, with an error naming the config key. Commerce's
  boot steps only log in production, so the same validation also runs on every manual adjustment:
  in production an invalid config **fails closed**, refusing admin, seller and CLI adjustments
  with that error and writing nothing until the config is fixed.

**Note:** `commerce_stock_movements.note` `string(255) NULL`. Optional on manual adjustments
(trimmed; empty becomes `NULL`). System movements write `NULL`.

The movements endpoint's existing `reason` filter is unchanged; it gains `write_off=1`, which
filters to the effective write-off set (built-in plus configured).

The seller `stock.adjusted` webhook keeps its shape. `reason` can now only carry a manual reason.
The note is not added: it is operator/seller free text, and webhook payloads stay closed shapes.

### 5.5 Validation tightening (compatibility)

Today any string is accepted as a reason, including ones over 24 characters, which reach the
database and fail there (a 500, not a 422). After this change:

- Over-long and unknown reasons are 422s. The over-long case is a fix.
- A caller sending an ad-hoc reason gets a 422 unless the app registers it in
  `commerce.stock.adjustment_reasons`.

This is a behavior change for callers that invented their own reasons. The CHANGELOG's Upgrade
Notes list the accepted reasons and the config key. Existing movement rows keep whatever reason
they were written with; only new writes are checked.

### 5.6 Barcode

`commerce_variants.barcode` `string(64) NULL`, with a **non-unique** index on
`(tenant_uuid, barcode)`.

Not unique per tenant on purpose: on a marketplace, two sellers can sell the same manufacturer item
with the same GTIN, and both variants are legitimate. Duplicates are resolved at lookup time.

Validation: trimmed; 1–64 printable ASCII characters, no whitespace; empty becomes `NULL`. No
check-digit enforcement (§3; §10, decision 2). Written through the same create/update paths as
`cost_price` (§5.1), so admins and sellers can set it.

Exposure: a barcode is public product data (it is printed on the item), so it **is** added to the
storefront variant allowlist, which product feeds need. It appears in admin and seller reads
automatically, as above.

**Lookup:** `GET /commerce/admin/variants/lookup?code={scanned}`:

1. Exact match on `barcode` within the tenant.
2. If there is no barcode match, exact match on `sku` (a till can scan a shelf label that prints the
   SKU).
3. Returns `{ matched_on: "barcode" | "sku" | null, items: [...] }`. Each item is the variant with
   its product name, price, status and stock quantity, plus the existing `admin_draft_eligible` /
   `admin_draft_ineligible_reason` pair from the admin product list, so the till can refuse a
   digital or marketplace item before trying to add it. Items never include `cost_price`: the
   till is not a margin screen.
4. Zero matches is `200` with an empty `items` list (a scan miss is normal, not an error). Several
   matches are returned as a list; the till chooses.

Archived products and inactive variants are included but marked ineligible: a scan should say
"this item is archived", not "unknown code".

**Draft eligibility (owner decision, 2026-12-03).** The same rule applies to every admin draft
surface, not only the lookup: an `archived` product, or a variant whose status is not `active`, is
`unavailable` on the admin product list's `admin_draft_eligible` flag, in the lookup, when adding
or updating a draft line (422 `unavailable`) and at finalize (409 per-line conflict `unavailable`).
Draft-status products stay eligible. The rule lives in `DraftLineEligibility::sellable()`, not in
the shared line resolver, so storefront cart and checkout are unchanged. This is a behaviour change,
listed in the CHANGELOG's Upgrade notes.

Permission: the same permission as the admin product list. Rate limiting follows the admin group.

## 6. Schema (migration 025)

One new migration, `025_AddCostBarcodeAndMovementDetail`, additive only:

| Table | Column / index | Notes |
| --- | --- | --- |
| `commerce_variants` | `cost_price` bigint NULL | §5.1 |
| `commerce_variants` | `barcode` string(64) NULL | §5.6 |
| `commerce_variants` | index `(tenant_uuid, barcode)` | non-unique |
| `commerce_order_lines` | `unit_cost` bigint NULL | §5.2 |
| `commerce_stock_movements` | `unit_cost` bigint NULL | §5.3 |
| `commerce_stock_movements` | `note` string(255) NULL | §5.4 |

Every column is nullable with no default, so no backfill runs and adding the columns does not
rewrite the tables on PostgreSQL. The barcode index is built on `commerce_variants`, which is the
one step whose cost grows with catalog size. `down()` drops the index and the columns. The schema manifest
descriptor and `CommerceSchemaVerifier` gain the new columns and the index, following migration
024's pattern.

## 7. API surface (all additive)

| Surface | Change |
| --- | --- |
| Admin variant create & update | accept `cost_price`, `barcode` |
| Seller variant create | accepts `cost_price`, `barcode` |
| Seller variant PATCH (new) | `PATCH /seller/{sellerUuid}/variants/{variantUuid}`: only `cost_price`, `barcode` (§5.1) |
| Admin/seller product & variant reads | return `cost_price`, `barcode` (whole rows) |
| Storefront product & catalog reads | return `barcode`; never `cost_price` |
| Storefront cart view | explicit line allowlist; drops the commission keys (fix) |
| Admin order line projection | adds `unit_cost` |
| Admin stock adjust | accepts `note`, and `unit_cost` with `received`; reason validated (§5.4) |
| Seller stock adjust | accepts `note`, and `unit_cost` with `received` (own variants only); reason validated (§5.4) |
| `commerce:stock:adjust` | `--note`, `--unit-cost`; reason validated |
| Admin stock movements | rows add `unit_cost`, `note`; `write_off=1` filter |
| Admin variant lookup | new `GET /commerce/admin/variants/lookup?code=` |
| Product sales report | items add `cost_minor`, `gross_margin_minor`, `sold_quantity_without_cost`, `refunded_quantity_without_cost` |

**Product sales report.** The report already keeps gross sales and refunds apart:
`revenue_minor` is gross line totals from the sales branch (windowed on the order's report time) and
`attributed_refunded_minor` is completed refund amounts from the refund branch (windowed on the
refund's `completed_at`, independent of when the sale happened). Cost follows the same two
branches:

- **Sales branch:** `sold_cost_minor` = `SUM(unit_cost × quantity)` over lines with a known
  `unit_cost`; `sold_quantity_without_cost` = `SUM(quantity)` over lines whose `unit_cost` is `NULL`.
- **Refund branch:** `refunded_cost_minor` = `SUM(order_line.unit_cost × refund_line.quantity)` over
  refunded lines with a known `unit_cost` (the branch already joins `commerce_order_lines` through
  `order_line_uuid`); `refunded_quantity_without_cost` = `SUM(refund_line.quantity)` over refunded
  lines whose `unit_cost` is `NULL`. Refund lines always carry a quantity of at least 1
  (`RefundService`), so cost is reversed per refunded unit.
- `cost_minor` = `sold_cost_minor − refunded_cost_minor` (net cost of goods sold in the window).
- `gross_margin_minor` = `revenue_minor − attributed_refunded_minor − cost_minor`.

`gross_margin_minor` is `null` whenever `sold_quantity_without_cost > 0` **or**
`refunded_quantity_without_cost > 0`. The two counts are reported separately and are never netted
against each other: an unknown-cost sale of 3 units and an unknown-cost refund of 3 units report
3 and 3 (6 uncertain units), never a net 0. `cost_minor` is still returned (the known part) so a UI can show
"cost known for N of M units"; only the margin is withheld.

`cost_minor` is `null` (not `0`) when no unit in the row, sold or refunded, has a known cost: a row
made only of unknown-cost units has unknown cost, not zero cost (owner decision, 2026-12-03).

A refund whose sale falls outside the window reverses its cost in the refund's window, exactly as
its amount already lands there, so revenue, refunds and cost always describe the same activity.

## 8. Concurrency and transactions

No new locking. Each snapshot is read inside the transaction that already writes the row:

- Line cost is resolved by `PurchasableLineResolver` in the same pass that resolves `unit_price`.
  A cost edit racing a checkout yields either the old or the new cost — the same guarantee
  `unit_price` has today.
- Movement cost is read in `recordMovement()` / `restock()` inside `StockWriteScope`. Reading
  `cost_price` takes no lock; the movement records the cost the transaction saw.
- A variant update that changes `cost_price` does not touch stock rows or levels, so it cannot take
  part in the stock-location lock order (stock-locations design §7.6).

## 9. Testing

- **Leak tests (blocking):** a variant with a cost; assert `cost_price` / `unit_cost` are absent from
  the storefront product list and detail, the cart view (including after add/update), the checkout
  response, the storefront order detail and list (signed-in and guest access), and the seller
  `order.placed` webhook payload. Assert the commission keys are gone from the cart view.
- **Snapshot immutability:** change `cost_price` after checkout and after draft finalization; the
  line's `unit_cost` is unchanged. A draft line's advisory cost is replaced at finalization.
- **Movements:** every system movement path writes the variant's cost; `received` with `unit_cost`
  stores it and leaves `cost_price` alone; unset cost writes `NULL`, never `0`.
- **Reasons:** an unknown reason, a system reason, a wrong-direction write-off (including
  `spoiled` with a positive delta), an over-long reason and `unit_cost` with a non-`received` reason
  are 422s on the admin endpoint, the seller endpoint and the CLI. A configured custom reason is
  accepted; a configured `write_off: true` reason appears in `write_off=1`. Config with
  `write_off: true` on an `increase` or `either` reason fails at boot.
- **Seller receipt cost:** a seller `received` adjustment with `unit_cost` on their own variant
  stores the cost on the movement and leaves `cost_price` unchanged; on another seller's variant it
  is the existing 404, and nothing is written.
- **Barcode:** a barcode hit; a SKU fallback; a miss returns 200 with no items; two sellers sharing a
  GTIN return two items; tenant isolation (another tenant's barcode never matches); archived items
  come back ineligible.
- **Report:**
  - full cost known: `cost_minor` and `gross_margin_minor` = `revenue − attributed_refunded − cost`;
  - a **full refund** of a costed sale in the same window (refunded amount = line total, all units):
    `cost_minor = 0` (sold and refunded cost cancel) and `gross_margin_minor = 0`;
  - a **refund whose sale falls outside the window**: the refund's window shows `revenue_minor = 0`,
    the refunded amount, `cost_minor = −(unit_cost × refunded quantity)`, and
    `gross_margin_minor = refunded cost − refunded amount`; the sale's own window is unchanged;
  - an **unknown-cost refund** (the refunded line has `unit_cost = NULL`) of a variant whose
    in-window sales are fully costed: `refunded_quantity_without_cost > 0` and margin `null`;
  - unknown-cost sale and unknown-cost refund of equal quantity: both counts reported, margin
    `null` (they do not cancel);
  - partially costed sales: margin `null`, `cost_minor` = the known part.
- **Lanes:** the full suite on SQLite, MySQL and PostgreSQL (the existing `COMMERCE_TEST_DB_DRIVER`
  lanes). The migration runs on all three; MySQL is checked for the index on a nullable column.

## 10. Owner decisions (2026-12-03)

1. **Operator visibility: yes.** Operators may see seller-entered costs. Documented (§5.1); seller
   cost entry stays optional, and sellers see only their own costs.
2. **GTIN validation: none.** `barcode` stays usable for internal codes; GTIN validation can be a
   separate future capability.
3. **Reasons: add `spoiled`** (decrease-only write-off; spoilage can happen before an expiry date).
   Configured reasons may declare `write_off: true`, only on decrease-only reasons, and then appear
   in the write-off filter (§5.4).
4. **Seller receipt costs: yes.** Sellers may pass `unit_cost` with `received`, under the existing
   ownership checks and the admin validation rules; the variant's standing cost is unchanged
   (§5.3).
