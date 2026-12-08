# Changelog

## [Unreleased]

## [1.22.0] - 2026-12-08 — Safe retries

**Theme: a draft line change applies once, however often it is sent.** Draft add-line and
update-line take an `operation_id`, so a client can retry a lost or timed-out request without
adding a line twice. One migration (030), additive.

### Upgrade notes
- Run migrations: `030_CreateDraftOperationsTable` creates `commerce_order_draft_operations`.
  Additive; requests without `operation_id` behave exactly as before.

### Added
- **Draft line operation IDs.** `POST /commerce/admin/orders/drafts/{uuid}/lines` and
  `PATCH /commerce/admin/orders/drafts/{uuid}/lines/{lineUuid}` accept an optional
  `operation_id` (1-64 of letters, digits, `.`, `_`, `:`, `-`), so a client can retry a line
  change safely:
  - The first request with an ID is applied and recorded in the same transaction as the line
    change. The response carries `operation: {id, line_uuid, replayed: false}`.
  - A repeat with the same ID and the same change changes nothing and returns the current draft
    with `operation.replayed: true` (200, also for an add). The replay check runs before the
    revision check, so a retry still carrying its original, now stale, `expected_revision` is
    recognised; and the record is the operation, not the line, so a replay is recognised after
    the line it created or changed was removed.
  - A request refused by `expected_revision` (409) records nothing, so the same ID can be sent
    again and applied.
  - The same ID with a different change (another kind, line or body; key order and
    `expected_revision` are ignored) is a 409 with `conflict: operation_id`.
  - A replay is authorised like a new request: the draft is looked up first, so another
    workspace's or a no-longer-draft order gets the same 404.
  - Uniqueness is a database constraint on `(tenant_uuid, order_uuid, operation_id)`. A request
    with an ID takes the draft's row lock, so a concurrent repeat waits and then replays; where
    there is no row lock, a unique-key conflict re-runs the request once, which replays it.
  - Deleting a draft artifact deletes its operation records.

## [1.21.0] - 2026-12-08 — Refund attribution

**Theme: refunds that land on the right products, margins that say when they can't be trusted.**
Refund lines are bounded and restock per line, unassigned refund money is bounded by shipping,
and the products report flags rows whose margin it cannot compute reliably. One migration (029).

### Upgrade notes
- **Refund lines are now bounded whether or not they restock.** Every line must have
  `0 ≤ quantity ≤` the order line's quantity less the units on its earlier non-failed refunds
  (pending included, restocked or not). Before, the upper bound applied only when restocking and
  a negative quantity was accepted. A request that returned more units than remain is now a 422
  (`lines.{i}.quantity: exceeds the remaining returnable quantity.`, replacing "remaining
  restockable quantity").
- **The part of a line-attributed refund not assigned to lines is bounded by shipping.** It may not
  exceed the order's `shipping_total` less what earlier non-failed refunds left unassigned (a
  refund with no lines counts whole, so an earlier refund that went past shipping leaves 0). A
  refund with no lines is not bound (it stays an unattributed refund; the default full refund
  is unchanged), and a fully line-assigned refund is never refused by it. Marketplace-partitioned
  orders are exempt: their line attribution belongs to the marketplace refund guard.
- **`gross_margin_minor` on the products report is null more often.** Besides missing cost, it is
  now null whenever any of the three new reliability counts below is above zero. Rows for sales
  made before migration 028 (no recorded net split), and for orders with refunds that were never
  assigned to lines, show no margin rather than an unreliable one.
- Run migrations: `029_AddRefundLineRestock` adds `commerce_refund_lines.restock` and backfills it
  from each refund's `restocked`.

### Added
- **Per-line restock.** A refund line may set its own `restock`; lines that don't inherit the
  top-level `restock`, so existing callers are unchanged. One refund can now restock a returned
  item and refund money on another line. `restock: true` on a quantity-0 line is refused. Refund
  lines (API and the `RefundCompleted` event) carry `restock`, and `commerce_refunds.restocked`
  now means "restocked at least one line". The gateway path restocks exactly the lines whose
  `restock` is set. A request with no per-line `restock` keeps its pre-1.21 idempotency
  fingerprint, so stored keys still replay.
- Products report items gain three reliability counts, which are not cost fields:
  `sold_quantity_without_net` (units sold in the range on lines with no net split),
  `refund_lines_without_net` (refund lines completed in the range, any quantity, against such
  lines) and `unattributed_refund_count` (completed refunds in the range with no lines, on orders
  containing the variant).
- Variant lookup items (`GET /commerce/admin/variants/lookup`) carry `option_values`, a JSON object
  (`{}` when the variant has none).

### Changed
- The marketplace refund guard's auto-expanded lines return only the units still left to return
  on each line, not the full ordered quantity.

### Tests
- An invariant test pins, for placed and finalized orders in both tax modes with per-line and
  aggregate tax calculators, a discount code and manual discounts: Σ line `charged_amount` +
  shipping charged = `grand_total`, and Σ line discount = `discount_total`.

## [1.20.0] - 2026-12-08 — Stock history

**Theme: store-wide stock history a host can render without reading Commerce's tables.**
Movement rows name what moved, and write-offs total by reason over a date range. No migration;
additive.

### Added
- Stock movement history rows (`GET /commerce/admin/stock/movements`) name what moved:
  `product_uuid`, `product_name` and `sku`, read from the variant and its product. A
  soft-deleted product still names its rows; all three are null when the variant row no longer
  exists.
- `GET /commerce/admin/stock/write-offs` totals the write-off movements (built-in plus
  configured write-off reasons), with optional `variant_uuid`, `location_uuid` and inclusive
  `from`/`to` day filters. It lists every effective write-off reason, zeros included, plus a
  grand total, each with `movement_count`, `quantity` (units written off), `cost_minor` (valued at
  each movement's cost snapshot) and `quantity_without_cost` (units with no snapshot, left out of
  `cost_minor`). The two cost figures are cost fields: callers without cost view lose them, and
  `quantity_without_cost` joins `CostFields::KEYS`. Read-only, `commerce:read`; host mounts with
  `restricted()` place it in the `inventory` domain.

## [1.19.0] - 2026-12-07 — Cost control

**Theme: margins you can trust, costs only the right staff see.** Order lines record their net
sales, the products report's gross margin is net of discounts and tax, and a host decides which
staff can see and set costs. One migration (028), additive.

### Upgrade notes
- **`gross_margin_minor` on the products report changes meaning.** It was `revenue_minor -
  attributed_refunded_minor - cost_minor`, where revenue is list price × quantity, so it left
  discounts in, counted tax on tax-inclusive orders, and could count tax and shipping in refunds.
  It is now `net_sales_minor - net_refunded_minor - cost_minor`: sales after discounts, excluding
  tax. This corrects an overstated margin; a client that recomputed it from the gross fields will
  disagree with the new value.
- Run migrations: `028_AddOrderLineNetAmounts` adds two nullable columns to
  `commerce_order_lines`. Lines written before it have no recorded split, and the products report
  falls back to their line total and the refund amount as entered.
- Every admin route, including those a host mounts with `AdminMountProfile::restricted()`, now
  ends its middleware stack with `commerce_cost_access`. A host that pins its mounted stacks
  exactly needs to allow it. To hide or lock costs, bind your own `CostAccessPolicy`.

### Added
- Order lines record their net sales when the order is placed or a draft is finalized:
  `net_amount` (price less every discount, excluding tax) and `charged_amount` (what the customer
  paid for the line, shipping excluded). Both are fixed once written, like the cost snapshot. When
  the tax calculator returns one figure for the whole order, that tax is split over the lines and
  shipping in proportion to their amounts. Marketplace attribution (`discount_amount`,
  `tax_amount`, commissions) is unchanged.
- Products report items gain `net_sales_minor` and `net_refunded_minor`, and `sort=net_sales`.
  A refund line's net part is its amount × the order line's `net_amount / charged_amount`,
  rounded half up and capped at the line's net amount.
- `CostAccessPolicy` contract (`canViewCost()`, `canEditCost()`), so a host can decide which
  staff see and set costs. The default, `AllowAllCostAccess`, allows both, so nothing changes
  until a host binds its own. Commerce enforces it on every admin route (native and `restricted()`
  mounts, and the marketplace admin group) with `CostAccessMiddleware`, appended last so a mount
  cannot leave it out:
  - without view, every cost field is removed from JSON responses at any depth;
  - without edit, a write carrying a cost field anywhere in its body or query (including an
    explicit `null`) is refused with 403 before the controller runs.
  The cost fields are listed once, in `CostFields::KEYS` (`cost_price`, `unit_cost`, `cost_minor`,
  `gross_margin_minor`, the two unknown-cost counts, and the report's internal cost aggregates). A
  guard test fails when a schema column or source identifier containing `cost` or `margin` is
  not listed, so a new cost field cannot reach staff who may not see costs. The seller surface and
  the storefront are unaffected.

## [1.18.1] - 2026-12-04 — SQLite identifier quoting

**Theme: a misspelled column fails as one.** The JSON membership helper quotes SQLite
identifiers with backticks, matching the framework since 1.100.0. No migrations, no
configuration changes.

### Fixed
- `JsonStringArrayContainsSql` quotes SQLite identifiers with backticks instead of double quotes.
  SQLite reads a bare double-quoted name that matches no column as a string literal, so an
  unqualified misspelled column became text: a confusing "malformed JSON" error, or a constant if
  the name happened to be valid JSON. It now fails with "no such column". The storefront attribute
  filter passes a table-qualified column, which SQLite always resolves, so it was not affected.

## [1.18.0] - 2026-12-03 — Counter sales

**Theme: selling at the counter.** Shelf prices can include tax, operators can discount a draft
on the spot with a recorded reason, a till-only install can switch the storefront off, and
order events wait for the caller's transaction to commit. Two migrations (026, 027), both
additive.

### Upgrade notes
- A listener on `OrderPlaced` or `OrderFulfilled` that throws no longer reaches the code that
  called checkout, finalize or fulfill. The transaction manager logs it instead, as it already
  does for `OrderPaid`. The order had already committed, so the throw used to turn a successful
  call into an error.
- Code that calls these services inside its own transaction now sees the event, and any listener
  side effects, only after that transaction commits.
- Run migrations: `026_AddOrderPricesIncludeTax` adds `commerce_orders.prices_include_tax`
  (not null, default `false`). Existing orders read as tax-exclusive, which is what they were.
- Order responses (admin and storefront), invoice data (`order`) and payment-link views gain a
  `prices_include_tax` boolean. Clients that pin the exact key set need to allow it.
- `SellerAllocationCalculator::allocate()`, `CommissionCalculator::lineCommission()` and
  `PricingEngine::price()` gain optional trailing parameters; existing calls behave as before.
- Run migrations: `027_AddManualDraftDiscounts` adds five nullable `manual_discount_*` columns
  (type, value, reason, actor, time) to `commerce_orders` and `commerce_order_lines`. Existing
  rows read as having no manual discount.
- Admin order responses (index, show, actions and embedded order lists) and draft responses gain
  `manual_discount`. Admin, draft and finalize line rows gain `discount_amount` and
  `manual_discount`, and invoice data lines gain `discount_minor`. Clients that pin the exact key
  set need to allow them. `OrderProjection::DERIVED_FIELDS` lists the derived order keys.
- Finalized draft orders now record each line's `discount_amount`, which was 0 on every
  non-marketplace order before. Code that sums lines can use it.
- `DraftOrderService::update()`, `addLine()`, `updateLine()` and `removeLine()` and
  `TaxResolver::resolve()` gain optional trailing parameters; existing calls behave as before.

### Added
- **`commerce.storefront.enabled` (`COMMERCE_STOREFRONT_ENABLED`, default `true`) switches off
  the storefront routes**: the catalog (`/commerce/products`, `/commerce/categories`, reviews),
  cart, checkout, the customer's order and download routes, and `/commerce/account/*`. For
  installs that sell only through admin draft orders or serve their own storefront API. The
  admin, marketplace and seller routes are unaffected. Order emails link to
  `/commerce/downloads/{token}` for digital items, so keep it on if you sell digital products.
- **Tax-inclusive prices: `commerce.tax.prices_include_tax` (`COMMERCE_TAX_PRICES_INCLUDE_TAX`,
  default `false`).** When on, variant prices, fixed discounts and shipping rates are gross and
  tax is extracted from them instead of added: a 12.00 item at 20% VAT checks out at 12.00, of
  which 2.00 is tax, not 14.40. It applies to storefront checkout (quote and placement), admin
  draft re-pricing and draft finalization alike, and can be set per business through
  `CommerceSettingsOverride`. The mode is frozen on each order (`prices_include_tax`). On a
  marketplace order the seller split still sums to the grand total, and commission is taken net
  of the tax each line contains.
- **Manual draft discounts.** An operator can discount an admin draft line, or the whole draft,
  by an amount or a percentage, with a required reason; the authenticated admin is recorded as
  the actor. Send `manual_discount` on the draft and draft-line endpoints. Line discounts, a
  discount code and the order discount stack in that order, nothing goes below zero, and each
  line's `discount_amount` and the tax base reflect them. A line discount stays through quantity
  changes (a percentage follows the price; an amount is clamped again). Every set and removal is
  an internal `draft_discount_set` / `draft_discount_cleared` order event. Finalize applies them
  to the authoritative prices and freezes the line amounts. The storefront wire exposes none of
  it.
- **`commerce.orders.draft_manual_discount_max_bps` (`COMMERCE_ORDER_DRAFT_MANUAL_DISCOUNT_MAX_BPS`,
  default `10000`, no cap)** limits manual discounts, line and order together, as a share of the
  draft's merchandise. Above it, setting a discount is a 422 and finalize refuses the draft.
- **`Contracts\InclusiveTaxCalculator`**, an optional contract for extracting tax from gross
  amounts. `FlatRateTaxCalculator`, `DbTaxCalculator` and `DelegatingTaxCalculator` implement
  it. With the setting on and a bound calculator that does not, pricing fails closed with
  `Tax\TaxConfigurationException` (no order is written), and `commerce:diagnose` reports it under
  `tax`.

### Changed
- **Requires glueful/framework 1.96 or later.** Both Commerce route switches use the framework's
  route switches (`declareRouteSwitch()` / `whenEnabled()`), so their values are part of the
  cached route table's signature. `CommerceServiceProvider::ROUTE_SWITCHES` lists them.
- **`OrderPlaced` and `OrderFulfilled` now fire after the outermost transaction commits**, as
  `OrderPaid` already did. `CheckoutService::placeOrder()`, `DraftFinalizationService::finalize()`
  and `OrderFulfillmentService::fulfill()` now register the event after commit. Before, they
  dispatched it as soon as their own transaction returned. Called on their own, they behave as
  before: the event fires before the call returns. Called inside a caller's transaction, the
  event waits for that transaction to commit and is dropped if it rolls back. Before, listeners
  heard about an order the caller could still roll back. This affects, for example, an
  inventory/POS app that finalizes a draft and records its own rows in one transaction.

### Fixed
- **A percentage discount code over 100% no longer reports a `discount_total` larger than the
  merchandise on an admin draft.** The draft's grand total was already right; the reported
  discount now stops at the merchandise it applies to, as a fixed code's always did.
- **Turning `COMMERCE_MARKETPLACE_ENABLED` off in `.env` now removes the marketplace and seller
  routes under the route cache.** `routes.php` read the setting directly, and the route cache's
  signature does not cover env values, so a cached route table kept serving them until the cache
  was cleared.

## [1.17.1] - 2026-12-03 — Cart refuses archived products

**Theme: what the shop hides, the cart refuses.** The storefront already hid archived products,
but the cart and checkout still accepted their variants (and inactive variants) by uuid. They
now refuse them with the same rule admin draft orders apply since 1.17.0. The release also
tightens the 1.17.0 scan lookup and the adjustment note limit.

### Upgrade notes
- A shopper's cart line whose product is archived, or whose variant is not `active`, now gets
  the "no longer available" 422 at cart view, quote and checkout, exactly as a deleted
  product's line already did. Draft-status products remain purchasable.

### Fixed
- The storefront cart accepted a variant of an `archived` product, or a variant whose status is
  not `active`, when the variant uuid was sent directly, and checkout ordered it. Adding the line
  or changing its quantity is now a 422 on `variant_uuid`; a line that became unavailable after
  it was added is a 422 on `lines.{n}` at cart view, quote and checkout, and no order is placed.
- The admin scan lookup matched codes case-insensitively on MySQL (its default collations
  ignore case), so a scan of `ABC-123` returned a variant whose barcode or SKU is `AbC-123`.
  Barcode and SKU matches are now exact on every driver.
- The scan lookup read every variant sharing a barcode. It now returns at most 50, oldest
  first.
- The 64-character limit on the lookup `code` and the 255-character limit on an adjustment
  `note` were checked before trimming, so padding around a value of full length was a 422.
  Both limits now apply to the trimmed value.

## [1.17.0] - 2026-12-03 — Cost, write-offs and scanning

**Theme: cost, write-offs and scanning.** Variants carry a private cost price and a public
barcode; cost is frozen onto order lines and stock movements as it is written; manual stock
adjustments take a validated reason (with write-offs and a note); an admin scan lookup feeds
walk-in draft orders; and the product sales report gains cost and gross margin. Cost never
reaches a shopper. Migration 025 is additive.

### Upgrade notes
- **Run migration 025.** It adds nullable columns and one index only, with no backfill: orders
  and stock movements written before it have unknown cost (`NULL`), which reports treat as
  unknown, never as zero.
- **Stock adjustment reasons are validated.** The admin and seller adjust endpoints and
  `commerce:stock:adjust` used to accept any string as `reason`. They now accept only the
  built-in manual reasons — `adjustment`, `manual`, `count_correction`, `received`, `found`,
  `returned_to_supplier`, `damaged`, `expired`, `spoiled`, `lost`, `theft`, `internal_use` — plus
  any reasons the app registers under `commerce.stock.adjustment_reasons`. Any other reason is a
  422 on `reason`, and so is a system reason (`order`, `release`, `refund_restock`, `transfer_in`,
  `transfer_out`). Direction-bound reasons need a delta of the right sign (422 on `delta`).
  Register app-specific reasons in config before upgrading if your callers send them. Existing
  movement rows keep their reasons.
- **An invalid `commerce.stock.adjustment_reasons` stops adjustments.** Outside production it
  fails boot. In production boot only logs it, and every manual adjustment (admin, seller, CLI)
  is then refused and writes nothing until it is fixed: the endpoints answer 500, the CLI prints
  the error naming the key and exits with a failure.
- **`commerce:stock:adjust` takes a strict integer `delta`.** A value such as `2.5` or `abc` is
  refused instead of being cast. A negative delta needs `--` before it
  (`commerce:stock:adjust <uuid> --reason=damaged -- -2`).
- **Admin draft orders refuse archived products and inactive variants.** An `archived` product,
  or a variant whose status is not `active`, is now `unavailable` on the admin product list's
  `admin_draft_eligible` flag, when adding or updating a draft line (422), and at finalize (a 409
  per-line conflict). Draft-status products stay eligible. Storefront cart and checkout are
  unchanged.
- **Reassigning a product clears its variants' cost** (adoption or transfer); see Changed.
- `StockAdjustmentData` gains `note` and `unit_cost`, and its `reason` is limited to 24
  characters (an over-long reason used to reach the database and fail as a 500).
- Direct PHP callers of `StockRepository::recordMovement()` / `restock()` that write a system
  reason (`order`, `release`, `refund_restock`, `transfer_in`, `transfer_out`) must now pass the
  movement's cost explicitly (`MovementCost::of()` / `MovementCost::ofLine()`; `of(null)` for
  unknown); omitting it throws a `LogicException`. Other reasons default to the variant's current
  cost as before.

### Added
- Variant `cost_price` (private, minor units, nullable) and `barcode` (public, printable ASCII,
  up to 64 characters) columns, via migration 025. The operator sets them through the admin
  variant endpoints. A seller sets them when creating variants and through the new
  `PATCH /commerce/seller/{sellerUuid}/variants/{variantUuid}`, which accepts only those two keys
  and checks ownership under the product lock. Seller catalog responses include both fields; the
  storefront shows `barcode` and never `cost_price`.
  - `cost_price` is an integer `>= 0`; `null` clears it and an omitted key keeps it. Entering a
    cost is optional for sellers. The operator can read every cost a seller enters; a seller sees
    only their own.
  - `barcode` is trimmed and must be 1–64 printable ASCII characters with no spaces; `''`
    clears it. No GTIN check digit is enforced, so in-store codes work, and barcodes are not
    unique (two marketplace sellers can share a GTIN).
- **Order line cost snapshot.** Each order line stores `unit_cost`, the variant's cost when the
  order is placed or an admin draft is finalized (a draft line's value is advisory until
  finalize replaces it). It is written once: later cost edits, refunds and restocks never change
  it, and it is `NULL` when the variant had no cost, never 0. It covers the variant only, not
  add-ons. Admin order lines show it; storefront responses, seller webhook payloads and the lines
  handed to a `ShippingRateProvider` never carry it.
- **Stock movement cost and note.** Movements store `unit_cost` and `note`. `order`, `release`
  and `refund_restock` movements carry their line's snapshot; a transfer reads each variant's
  cost once and both movements of the pair carry it; manual adjustments carry the variant's
  current cost, or, for `received`, an explicit receipt `unit_cost`, which never changes the
  variant's `cost_price`. The admin and seller adjust endpoints accept `note` (trimmed, at most
  255 characters) and `unit_cost` (only with `received`, `>= 0`); `commerce:stock:adjust` gains
  `--note` and `--unit-cost`. The seller `stock.adjusted` webhook keeps its shape.
- **Stock adjustment reasons and write-offs.** A built-in table of manual reasons, each bound
  to a direction (`increase`, `decrease` or `either`), with `damaged`, `expired`, `spoiled`,
  `lost`, `theft` and `internal_use` as write-offs. `commerce.stock.adjustment_reasons` adds
  app reasons: a `[a-z0-9_]` name of at most 24 characters that does not reuse a system or
  built-in reason, a required `direction`, and an optional `write_off` allowed only with
  `decrease`. A delta of 0 is still accepted for `either` reasons.
- **Movements endpoint additions.** `GET /commerce/admin/stock/movements` rows add `unit_cost`
  and `note`, and a `write_off=1` filter returns only write-off reasons (built-in plus
  configured), combined with the other filters. Under an invalid reason config the plain list
  still works and `write_off=1` fails closed.
- **Admin scan lookup.** `GET /commerce/admin/variants/lookup?code=` (route `variants.lookup`,
  the admin product list's permission) matches barcodes in the tenant first and SKUs only when
  no barcode matches. It returns `{matched_on, items}`; a miss is a 200 with no items. Items
  carry the variant and product identifiers, `product_name`, `product_status`, `sku`,
  `barcode`, `price`, `currency`, `status`, `quantity` (`null` when untracked) and the admin
  draft eligibility pair, never cost. Archived products and inactive variants are returned, marked
  ineligible (`unavailable`).
- **Cost and gross margin in the product sales report.** `GET /commerce/admin/reports/products`
  rows (per variant) add `cost_minor`, `gross_margin_minor`, `sold_quantity_without_cost` and
  `refunded_quantity_without_cost`. `cost_minor` is the known cost of units sold minus the known
  cost of units refunded in the window (a refund reverses cost in the refund's window), or `null`
  when no unit in the row has a known cost. `gross_margin_minor` is `revenue_minor −
  attributed_refunded_minor − cost_minor`, or `null` whenever either unknown count is above 0.
  The two unknown counts are never netted against each other.

### Changed
- Moving a product to a new owner (adoption or transfer) clears every variant's `cost_price`,
  because a cost is private to the product's owner. The barcode is kept.
- Manual stock adjustments validate `reason`, its direction, `unit_cost` and `note` (see Upgrade
  notes); the rules run in `InventoryService::adjustAt()`, so the admin endpoint, the seller
  endpoint and the CLI enforce the same ones, and a refusal writes nothing.
- Admin draft orders apply one sellable rule on every surface: archived products and non-active
  variants are `unavailable` (see Upgrade notes).

## [1.16.1] - 2026-12-03 — Security fixes

**Theme: write only what's documented, show only what's public.** Product, variant and
discount updates stop writing arbitrary body keys (a marketplace seller could move a product
into another tenant), and storefront cart/quote and seller catalog responses stop exposing row
internals. Upgrading is recommended for every install; marketplace installs especially.

### Upgrade notes
- Clients that read `id` or `tenant_uuid` from cart, checkout-quote or seller catalog responses,
  or the `commission_*` columns from seller catalog responses, no longer receive them. Use `uuid`.
- PATCH bodies with keys outside the documented fields are no longer an error: the extra keys are
  ignored. Discount `product_scope` can no longer be set through the API.

### Security
- **Product and variant updates can no longer rewrite identity columns.** `PATCH` on a product
  (admin `/commerce/admin/products/{uuid}` and seller `/seller/{sellerUuid}/products/{uuid}`) and
  on a variant (`/commerce/admin/variants/{uuid}`) wrote the request body to the row unfiltered.
  A body carrying `tenant_uuid` moved the row to another tenant — **including a marketplace seller
  moving their own product out of the tenant** — and `product_uuid` re-parented a variant; `id`,
  `uuid`, `deleted_at`, `catalog_revision`, the rating counters and timestamps were writable too.
  Both updates now write only their documented fields: products `slug`, `name`, `description`,
  `type`, `status`, `options`, `metadata` and `tax_class` (plus the existing `seller_uuid` and
  commission handling); variants `sku`, `option_values`, `price`, `compare_at_price`, `currency`,
  `status` and `shipping_class_uuid`. Any other key is ignored, so an unknown key or an echoed
  identity column is no longer a database error (500) or a write.
- **Discount updates write only their documented fields.** `PATCH /commerce/admin/discounts/{uuid}`
  checked the fields it knew, then wrote the whole body: `id`, `usage_count` and `revision` were
  rewritable (resetting a discount's usage count bypassed its `usage_limit`), and `product_scope`
  could be set to any product list, including another tenant's products. An identity change
  (`uuid`, `tenant_uuid`) rolled back as a 500. The update now writes `code`, `type`, `value`,
  `min_subtotal`, `usage_limit`, `once_per_buyer`, `status`, `starts_at` and `ends_at`; other keys
  are ignored. `product_scope` is no longer settable through the API (it was never documented or
  validated).
- **Seller catalog responses no longer expose row internals or the operator's commission
  override.** Every `/commerce/seller/{sellerUuid}/products` response (list, show, create, update)
  and seller variant create returned raw rows: `id`, `tenant_uuid`, `catalog_revision`,
  `deleted_at`, the `rating_sum` / `rating_count` rollup and the product's operator-set
  `commission_kind` / `commission_bps` / `commission_fixed` (which the seller commission endpoint
  deliberately never shows). They now go through one closed allowlist (`SellerCatalogProjection`):
  products show `uuid`, `seller_uuid`, `slug`, `name`, `description`, `type`, `status`, `options`,
  `metadata`, `tax_class`, `created_at`, `updated_at` and `variants`; variants show `uuid`,
  `product_uuid`, `sku`, `option_values`, `price`, `compare_at_price`, `currency`, `position`,
  `status`, `shipping_class_uuid`, `shipping_class`, `created_at` and `updated_at`. A side effect:
  sending a seller's own product GET back as a PATCH no longer fails with a commission-field 422.
- Every other admin, seller and account update endpoint was checked and already builds its row
  from named fields; a new security suite (`tests/Integration/Security/RawBodyIdentityColumnsTest`)
  pins that, including that supported relationship edits such as a category's `parent_uuid` still
  work and are still validated.

### Fixed
- **Storefront cart and checkout-quote responses no longer expose internal data.** Each cart
  line returned the product's marketplace commission override (`commission_kind`,
  `commission_bps`, `commission_fixed`). Every cart response except create returned the raw cart
  row, including `id`, `tenant_uuid` and `token_hash` (the cart token's lookup hash). Checkout quote
  lines also returned the raw add-on snapshot (`addon_uuid`, `choice_key`). Both responses now go
  through one closed allowlist (`StorefrontCartProjection`): the cart shows `uuid`, `user_uuid`,
  `discount_code`, `status`, `expires_at`, `created_at` and `updated_at`; a line keeps every other
  field it had, with `addons` cleaned the way the cart already cleaned them. Cart create also stops
  returning `id` and `tenant_uuid`.

## [1.16.0] - 2026-12-03 — Framework row locks

**Theme: locking reads come from the framework.** Commerce takes its row locks through the
framework's query builder and `RowLock`, and needs `glueful/framework` ^1.95.0.

### Changed
- **Locking reads use the framework's row locks.** Requires `glueful/framework` ^1.95.0. The
  idempotency-key lookups in `DraftAttemptRepository` and `RefundRepository` (and the refund-lines
  read) are now one query-builder query with `lockForUpdate()`, in place of a builder query plus
  a separate raw `FOR UPDATE` copy. The other locking reads append the framework's
  `RowLock::clause()`. Every read takes the same lock as before on PostgreSQL, MySQL and SQLite.

### Removed
- **`Glueful\Extensions\Commerce\Support\RowLockSql`.** Its rules now live in the framework as
  `Glueful\Database\Query\RowLock` (`RowLock::clause($driver, $mode)`, `RowLock::locksRows()`),
  and the query builder has `lockForUpdate()` / `sharedLock()`.

## [1.15.0] - 2026-12-02 — Stock locations

**Theme: stock lives in more than one place, and moving it between them is a first-class, idempotent operation.**
A tenant can hold several stock locations (store, warehouse, other), each with its own per-variant
level; adjustments, claims, restocks and transfers act on a chosen location, and the tenant total
in `commerce_stock` stays the single number every existing reader sees. Every tenant gets a lazily
created default location (`MAIN`), and legacy stock is adopted into it the first time it is touched,
so a store that never adds a second location behaves exactly as before. Non-breaking for direct PHP
callers: constructors only gained optional trailing parameters and `StockRepository` methods only
gained optional trailing location parameters.

### Added
- **Stock locations** (`commerce_stock_locations`): `locations.index`, `locations.store`,
  `locations.show` (GET/POST `/locations`, GET `/locations/{uuid}`), `locations.update`
  (PATCH, guarded by `revision`), and POST `/locations/{uuid}/default`, `/archive` and `/unarchive`
  (`locations.default`, `locations.archive`, `locations.unarchive`), all in domain `inventory`.
  Archiving is refused for the default location and for one that still holds stock.
- **Per-location stock levels** (`commerce_stock_levels`): `StockRepository` claims, adjusts and
  restocks at a location (`null` = the default), keeping the tenant total in step. Every claim is
  bounded by both the location's level and the tenant total. It is refused and logged as
  `commerce.stock.drift` only when the location covers the claim but the total does not; otherwise
  the bound is silent (a location that is short refuses the claim with no warning). A refused claim
  writes nothing.
- **Idempotent stock transfers** (`commerce_stock_transfers`): `stock.transfer`
  (POST `/stock/transfers`) moves lines between two locations in one transaction, keyed by
  `idempotency_key` (at most 64 characters). It returns 201 when fresh, 200 on replay, 409 when the
  key is reused with a different body, and 422 with a `shortages` list naming every short line
  and the quantity its source location held under lock. Lines whose quantities for one variant
  add up past the integer range are a 422 on `lines`. A request that loses a same-key race to a
  concurrent one replays the winner. `stock.transfers.show` (GET `/stock/transfers/{uuid}`) reads
  one back.
- **Movement history endpoint**: `stock.movements` (GET `/stock/movements`), filterable by variant,
  location, reason and date range, with house pagination.
- **Location awareness in orders**: orders and their lines are stamped with `stock_location_uuid`;
  admin draft orders take `stock_location_uuid` to claim from a chosen location.
- **Diagnostics**: `commerce:diagnose` gains a "Stock locations" section (total vs. sum of levels,
  levels pointing at missing locations, non-zero levels on archived locations, tenants with stock
  but no default) and a "Catalog integrity" section listing variants with no stock row (the report
  already computed `variants_missing_stock` but the command never printed it). `--strict` makes
  any finding in either section exit 1 (the default still exits 0). Tenancy adoption is refused
  when both the sentinel store and the target tenant already have locations, archived ones
  included.

### Changed
- **Additive response and query keys** (no existing key changes meaning): `stock.adjust` takes an
  optional `location_uuid` and its response adds `location_uuid` and `location_quantity`;
  `products.stock.index` adds `locations` per variant (`[]` for an untracked variant);
  `reports.stock` takes `?location_uuid`, applies the threshold to that location's level, and
  excludes variants with no level row there.
- **Restock follows the claim**: a refund, cancel or expiry restock returns stock to the location the line
  claimed from, or to the default location if that location has since been archived.
- **Archived locations** reject claims, adjustments, restocks and incoming transfers, but can be
  drained by transferring stock out. Archiving no longer races a concurrent receipt: a receipt
  holds its location row (the default's, when it names none) with a shared lock until it commits,
  and archive locks the row before checking it holds no stock, so stock never lands on an archived
  location (one of the two is refused).
- **Location references in request bodies** (`stock.adjust` `location_uuid`, `stock.transfer`
  `from`/`to`, draft-order `stock_location_uuid`): an unknown or another tenant's location, like an
  archived one, is a 422 field error on that field (`Unknown stock location.`). Path lookups
  (`/locations/{uuid}`, `/stock/transfers/{uuid}`) stay a 404, including `PATCH /locations/{uuid}`
  whose body has no `revision`. Finalizing a draft whose stored stock location no longer exists
  (only possible after a purge) is a 409 asking for a new stock location on the draft.
- **`stock.adjust` edge cases**: an untracked variant has no per-location levels, so its response
  carries `location_quantity` 0 while `quantity` still reflects the adjustment; a negative delta
  the chosen location cannot cover is a 422 on `quantity` and writes nothing.
- **Refused stock writes fire nothing**: the `stock.changed` storefront event and
  `StockTransferred` are held by the stock write until its transaction commits. A checkout,
  finalize, refund or transfer refused after an earlier line was already written (for example the
  second line is short) undoes that line and fires none of its events, also when the caller runs
  it inside its own open transaction (that case used to fail with a `LogicException`). The same
  holds for the seller-webhook queue hint a refund registers: a refund refused after its capture
  inside a caller's transaction drops the hint with the rest.
- **Refusals are not logged as failed transactions**: a business refusal inside a stock write
  (shortage, transfer conflict, unknown or archived location, stale revision, below-zero adjust),
  in checkout, draft finalization or a refund, reaches the caller unchanged after the transaction
  and no longer logs `Transaction failed` at error level. A lost duplicate-key race (lazy default
  creation, a variant's first level row, a transfer or draft-attempt idempotency key, the first
  order number of a sequence, a refund idempotency key) is undone at a savepoint and resolved by
  re-reading the winner, also without that log. A refund that loses a same-key race replays the
  winner with its lines, on MySQL too (its lines are read with a locking read).
- **Location admin outcomes**: `locations.store` / `locations.update` answer 422
  `Code is already in use.` only when another location really holds the code; any other database
  failure propagates. `locations.default` answers 409 only when a concurrent request made another
  location the default; any other failure propagates and the move is undone.
  `StockLocationService::archive()` refuses to run inside a caller's open transaction
  (`LogicException`), because its "holds no stock" check needs its own.

### Migration
- **Upgrade: run migration 024 with stock writers stopped**, or at least before any pre-1.15 app
  instance serves traffic again (no rolling deploy across it). The backfill freezes each tracked
  variant's level at its total; code older than 1.15 keeps writing the total only. A restock by old
  code afterwards leaves the total above the sum of levels, and that surplus cannot be sold from any
  location; a sale by old code leaves the total below it, so later claims can be refused with
  `commerce.stock.drift` warnings.
  `commerce:diagnose` lists every variant whose total and levels disagree, with both numbers.
- Migration 024 creates `commerce_stock_locations`, `commerce_stock_levels` and
  `commerce_stock_transfers`, and adds a nullable `location_uuid` to movements and
  `stock_location_uuid` to orders and order lines. It is idempotent. For each tenant that has
  stock or a finalized order it creates a `MAIN` default location, inserts a level row at that
  default for every tracked `commerce_stock` row that has no level row anywhere, and backfills
  `location_uuid` on movements and `stock_location_uuid` on finalized orders and their lines with
  the tenant's default, so an old order's restock cannot be redirected by a
  later default change. Only numbered orders count as finalized: draft orders, drafts canceled
  before finalizing (they never got an order number) and their lines stay unstamped, so a draft
  still claims from whatever is the default when it is finalized. `default_marker` is a `smallint`.
- MySQL: the level backfill uses `RAND()` inside `INSERT ... SELECT`; replicated setups need
  `binlog_format=ROW` (the MySQL 8 default).
- MySQL: the shared row locks stock writes take on location rows use `LOCK IN SHARE MODE`, which
  MySQL 5.7 and 8.x both accept (MySQL's `FOR SHARE` spelling needs 8.0+). PostgreSQL uses
  `FOR SHARE`.
- Rolling 024 back (`down()`) drops every location, level and transfer, so the per-location split
  and the transfer history are lost; `commerce_stock.quantity` stays the authoritative total and
  single-location behaviour is unchanged.
- Legacy stock without level rows is adopted into the default location the first time it is touched.
  After 024 every tracked variant has a level row, so only stock written by pre-1.15 code after 024
  ran (a rolling deploy that ignored the note above) is adopted. On MySQL, two such first adoptions
  of different variants whose level rows fall in the same index gap can deadlock on InnoDB's gap
  locks; the database detects it and the losing write is replayed by its outermost transaction, so
  nothing is lost or adopted twice (proven on the MySQL 5.7 and 8.0 test lanes). PostgreSQL has no
  gap locks.
- MySQL: new migration `004_PrecreateDiscountRedemptionsOnMysql` creates
  `commerce_discount_redemptions` before 005 on MySQL only, with its buyer unique index named
  `commerce_discount_redemptions_buyer_unique`; 005 then skips the table there. 005 generated a
  name over MySQL's 64-character identifier limit, so it failed on MySQL. Released migrations
  001-023 are unchanged byte for byte, so the receipts of existing installs still match and schema
  readiness (`migrate:verify`, `extensions:enable`) stays Ready after upgrading. On PostgreSQL and
  SQLite the new migration does nothing (it still gets a receipt), and the table keeps the
  generated index name existing installs have.
- Migration 024 works on MySQL: it names its levels unique index explicitly
  (`commerce_stock_levels_tenant_variant_location_unique`) on every engine, because the generated
  name is over MySQL's 64-character identifier limit.

### Notes
- Storefront checkout claims from the default location; cart availability still reads the tenant
  total. Per-location storefront allocation is not part of this release.
- Restricted `AdminMountProfile` mounts use explicit allowlists, so the new route keys stay
  unmounted until a host adds them.
- A receipt, restock or adjustment with no location, and the empty level row a new tracked variant
  gets when it is created, read the default location with a shared row lock held to commit, on
  every engine. So a concurrent default change waits for it, the old default cannot be archived
  under it, a legacy variant's opening balance and the write land at the
  same location (PostgreSQL could split them when the default changed mid-write), and under MySQL
  REPEATABLE READ the receipt lands at the current default, never at one replaced after its
  snapshot. Proven by the PostgreSQL and MySQL (5.7 and 8.0) test lanes.
- Sales of an already-levelled variant take no location lock; a sale that adopts a legacy variant
  share-locks the default (see §7.3/§7.6 of the stock-locations spec). Checkout, and finalize of a draft without a stock location, read
  the default by a plain read. For a legacy (not yet adopted) variant, if the default changed after
  that read (on PostgreSQL: between that read and the sale; on MySQL REPEATABLE READ: at any point
  after the transaction's snapshot), the sale is replayed from a fresh transaction, at most up to
  the framework's transaction retry limit, and sells from the new default instead of reporting the
  item out of stock. The same replay covers another session adopting the variant inside that
  window at a default that has since changed (on MySQL: any time after the snapshot; on
  PostgreSQL: only once the sale has started adopting, so a default change plus another session's
  first write to that variant, both landing between the default read and this sale, can still
  report it out of stock). A sale that only waited behind another first sale of the same variant
  at an unchanged default is not replayed. For an already
  adopted variant, under MySQL REPEATABLE READ a sale may come from the previous default, which is
  allowed (a sale ordered before the default change).

## [1.14.0] - 2026-10-08 — Product list queries

**Theme: a product list can be narrowed, ordered and decorated the way a storefront grid needs.**
Category and tag filters take lists (any of them, both groups ANDed); on-sale and in-stock
filters join them; `listActive()` takes an order; and every category and tag of a page of products
loads in one query each. Breaking for direct callers of `ResolvedProductFilters`: the single
`categoryUuid` / `tagUuid` arguments are now `categoryUuids` / `tagUuids` lists.

### Changed
- **`ResolvedProductFilters` takes lists** (breaking): `categoryUuids` and `tagUuids` are any-of
  lists, ANDed with each other; the single `categoryUuid` / `tagUuid` arguments are gone. The
  storefront product list passes one-item lists; its API is unchanged.

### Added
- **On sale and in stock filters**: `ResolvedProductFilters(onSale: true)` keeps products with an
  active variant priced below its compare-at price; `inStock: true` keeps products with an active
  variant that is untracked, has no stock row, or is tracked above zero.
- **Product list order**: `listActive()` takes a `ProductSort` — `newest` (default), `price_asc`,
  `price_desc` (by the lowest active variant price; unpriced products last) and `name`.
- **Batch taxonomy projections**: `CategoryRepository::categoryProjectionsForProducts()` and
  `TagRepository::tagProjectionsForProducts()` — every category or tag of a list of products in
  one query.

## [1.13.0] - 2026-08-17

### Added
- Declares the Glueful schema manifest (migration descriptors, requires.extensions, structural
  verifier); requires framework >=1.79.0 for schema-on-enable participation. Migrations are now
  registered by the manifest, not by provider boot.


## [1.12.0] - 2026-08-14 — Draft Artifact Lifecycle & Settlement Idempotency

**Theme: an order artifact that never touched money can finally be deleted, and a paid-order
race can finally lose without crashing.** A *draft artifact* — a walk-in order canceled before it
ever touched checkout (`order_number IS NULL` and `status = 'canceled'`) — is money-free by
construction, so this release adds the one guarded mechanism to remove it: an operator endpoint
and an aged sweep, both driven by the same structural predicate, transactional across every child
row, and deliberately the one unaudited destructive operation in the engine. Alongside it: a
vanished order now reports a typed `OrderNotFoundException` instead of a bare `RuntimeException`,
a mark-paid on a draft uuid 404s instead of leaking a 409, and a lost paid-CAS race concedes
idempotently (200) instead of surfacing a bare 500 — the loser's own transaction has rolled back,
a fresh re-read proving somebody else reached `paid`, with the settlement handler routing the
concession to the same late-payment path a slower read would have taken anyway.

### Added
- **`DELETE /orders/{uuid}/artifact` — draft-artifact deletion** (catalog key
  `orders.artifact.destroy`, `manage` mode, the 119th admin route). A *draft artifact* is an
  order row that was canceled while it was still a draft: `order_number IS NULL` **and**
  `status = 'canceled'`. Until now nothing in the engine ever removed one, so every abandoned
  walk-in draft accumulated forever and stayed visible in the admin orders list. The endpoint
  hard-deletes the row together with its `commerce_order_lines`, `commerce_order_events` and
  `commerce_order_draft_attempts` in ONE transaction. Refusals are a closed set: a typed **409
  `order_not_deletable`** (carrying the observed `status`) for every other row the tenant owns —
  including an ACTIVE draft, which must be canceled first so a mis-click cannot destroy work in
  progress — and a **non-revealing 404**, byte-identical for unknown and cross-tenant uuids. The
  lookup is deliberately draft-INCLUSIVE, unlike every sibling admin order endpoint, so a draft
  gets the 409 that names its remedy instead of a 404 that denies it exists.
- **`DraftCleanupService::purgeStale()` and `commerce.orders.draft_purge_days`** (default 30,
  clamped 1–365) — the aged sweep behind the SAME guarded delete. Canceled numberless artifacts
  whose `COALESCE(updated_at, created_at)` is older than the window are destroyed in batches, and
  it is wired as a THIRD independent sweep on the existing `commerce:orders:expire` tick, so
  hosts get purging with **no new cron obligation**. Cancellation runs before purging and stamps
  `updated_at`, so a draft is never destroyed on the tick that canceled it. Per-row
  compare-and-set, so overlapping sweeps double-delete nothing.
- **`OrderScope::deletableArtifactSql()` / `isDeletableArtifact()`** — the ONE artifact
  predicate, in its SQL and PHP forms, beside the existing draft predicate. The conjunction is a
  *structural proof* the row never touched money (only finalize/checkout allocate a number, and
  every financial child — payments, invoices, stock claims, payment links, refunds, marketplace
  rows — is created at or after that allocation), which is the only reason a hard delete is legal
  at all. The guard lives in the `DELETE`'s own `WHERE` clause and runs FIRST, so a caller's
  precheck is never the authority: a row that stops being an artifact mid-request is refused by
  the database, the endpoint re-reads, and answers 404 or 409 from current truth. Proven against
  a genuinely concurrent second OS process on real PostgreSQL, and falsifiable — dropping the
  predicate destroys a numbered order and its lines in that lane.
- **`line_count` on every admin DRAFT response** — the drafts LISTING previously projected each
  row with no lines at all, so a client could only render a confidently wrong "0 items" per draft.
  `DraftOrderService::paginate()` now hydrates a real count for the whole page in ONE grouped,
  tenant-constrained query (`OrderRepository::lineCountsForOrders()`) — never a per-row lookup and
  never the line payload multiplied by the page size — and `DraftOrderProjection` publishes it as a
  derived wire field on the listing, the detail, and every mutation response alike. `lines` itself
  stays unhydrated on the listing by design; `DraftOrderProjection::FIELDS` is unchanged (it is the
  `commerce_orders` column whitelist, and `line_count` is not a column).
- **`OrderNotFoundException`** — `OrderRepository::transition()` reported a vanished (unknown or
  cross-tenant) order as a bare `\RuntimeException` separable only by its message, so every caller
  logged an ordinary "no such uuid" as a 500. It is now typed (still a `\RuntimeException`, still
  the same generic `Order not found.` message, so nothing that caught one or read one breaks).
- **`ConcurrentOrderTransitionException`** — the LOSER of `transition()`'s compare-and-set is now
  separable from an outright illegal transition. Still a `\DomainException` carrying the identical
  message, so every `catch (\DomainException) -> 409` caller is unaffected; it additionally carries
  `from`/`to` and the `observed` status read back immediately after the failed CAS.

### Changed
- **Draft-artifact deletion is the one deliberately UNAUDITED destructive operation in this
  engine.** It records no `commerce_order_events` row — one would reference an order that no
  longer exists, and `eventsForOrder()` joins through `commerce_orders`, so it would be
  unreadable the moment it was written. In its place a `commerce.orders.artifact_deleted`
  app-log line records actor, uuid, tenant and reason, and **no customer PII** (the artifact's
  name, email and phone die with the row rather than being copied into a log on the way out).
  The posture is acceptable for exactly one class of row — one the database has just proven never
  touched money — which is why the guard is a SQL predicate and not a caller's promise. Hosts
  that need a durable operator trail should record it from their own admin layer, since the
  engine has nowhere left to put one.
- **`commerce:orders:expire` now runs THREE sweeps**, not two — the artifact purge joins order
  expiry and draft cancellation, isolated from both (each in its own try/catch; a throwing
  sibling never suspends it, and any failure still surfaces as a non-zero exit).
- **`OrderPaymentService::markPaid()` answers a lost paid race idempotently** and now returns
  `bool` (`true` iff THIS call performed the `pending_payment -> paid` transition). When two
  settlement paths race — materially more likely since the webhook lane — the loser used to
  surface as a bare 500 even though the exact end state it asked for had just been reached. It now
  concedes: its own transaction has rolled back, so a fresh tenant-scoped re-read showing `paid`
  proves somebody else got there, and the call writes nothing, posts nothing and dispatches
  nothing. Any other observed status still rethrows unchanged. Proven under genuine two-connection
  PostgreSQL contention.
- **`OrderPaymentConfirmationHandler` routes a conceded settlement to `rejectLatePayment()`** —
  byte-identical to what it would have done had its status read landed a moment later, so one
  real-world situation has one outcome whatever the timing, and a late provider payment stays as
  discoverable as before.
- **`AdminOrderController::markPaid()` runs the draft-blind `order()` precheck** every sibling
  order endpoint already ran: a draft (or unknown, or cross-tenant) uuid is now the same
  non-revealing 404 instead of the 409 the transition CAS used to return. A conceded settlement is
  answered 200 with the paid order, never 409.

### Upgrade Notes
- **`commerce:orders:expire` starts deleting canceled draft artifacts after this upgrade.** The
  cron's new third sweep (`DraftCleanupService::purgeStale()`) permanently removes any order row
  matching `order_number IS NULL AND status = 'canceled'` whose `COALESCE(updated_at, created_at)`
  is older than `commerce.orders.draft_purge_days` (default **30**, clamped **1–365**). There is no
  disable value by design — a numberless canceled row is structurally proven to have never touched
  money (only finalize/checkout allocate a number, and every financial child is created at or after
  that allocation), which is the whole reason the sweep is safe to run unattended. Hosts with a
  retention requirement should raise `COMMERCE_ORDER_DRAFT_PURGE_DAYS` (max 365) **before**
  upgrading, not after.
- **Hosts mounting the admin route catalog must allowlist `orders.artifact.destroy`.**
  `AdminMountProfile::restricted()` resolves allowlists key-by-key, and an unlisted key is simply
  not mounted (silently, not an error) — the new `DELETE /orders/{uuid}/artifact` route, and any
  UI action wired to it, will 404 at the host router until the key is added.
- **`OrderPaymentService::markPaid()` signature widened `void` → `bool`.** The method is `final`
  and not part of any interface, so every existing call site that ignores the return value is
  unaffected. The bool reports whether *this* call performed the `pending_payment → paid`
  transition (`false` means it conceded to a settlement that already won the race).

### Behavior changes (operator-visible)
- Marking a **draft** order paid now answers a non-revealing **404** (previously a **409** that
  incidentally confirmed the uuid was a real, if unpayable, order).
- Losing a **paid** compare-and-set now answers idempotently — **200** with the already-paid order
  — instead of a bare **500**; the losing settlement's confirmation handling routes to
  `rejectLatePayment()`, the same outcome a slower read would have produced anyway.
- A transition against a vanished (unknown or cross-tenant) order now throws a typed
  `OrderNotFoundException`, a `\RuntimeException` subclass with the identical message — BC for
  every existing `catch (\RuntimeException)`.
- The artifact-deletion guard is plain and narrow by design: **only** rows with no order number
  **and** `status = 'canceled'` are eligible — never an active draft, never a numbered order of any
  status. Deletion is the one deliberately **unaudited** destructive operation in this engine (no
  `commerce_order_events` row is possible for a row that no longer exists); an actor/uuid/tenant/
  reason log line stands in its place, structurally guaranteed to be money-free and PII-free.

## [1.11.0] - 2026-08-12 — Payment Links & Session-Exposure Guarded Cancellation

**Theme: a payment link is a bearer credential, and once it has shown a provider a live
session, cancellation stops being automatic.** Admins can now mint a tokenized public payment
link for any `pending_payment` order and hand it to a payer with no login; the raw token exists
nowhere but the mint response and the minted URL, every custody row stores only its SHA-256
hash, and initiating checkout from a public link is a two-phase, lock-disciplined operation with
its own per-link hourly ceiling. The moment any link on an order has ever exposed a live provider
session, the new `PaymentSessionExposureGuard` becomes the sole authority over that order's
non-draft cancellation — the sweep backs off entirely and an operator must explicitly accept the
late-payment risk, audited in the same transaction as the override.

### Added
- **`commerce_payment_links` table** (migration 023) — hashed token custody: every row stores a
  SHA-256 `token_hash`, never a raw token; the raw value is engine-egress-limited to `mint()`'s
  return and `mintPublic()`'s composed URL, pinned by a reflection ratchet over every public
  signature in the custody path. `status` and `token_hash` are NOT NULL with no standing default,
  so a writer that omits either fails loudly rather than minting a credential silently. Indexed by
  UNIQUE `(tenant_uuid, token_hash)`, UNIQUE `(tenant_uuid, uuid)` (row identity), plus a
  `(tenant_uuid, provider_session_issued_at, order_uuid)` prefilter index for the expiry/cancel
  guard scan. No partial-unique index anywhere — two ACTIVE rows can coexist for one order at the
  database level; the service layer is the one-active-per-order authority.
- **`PaymentLinkService`** — the mint/resolve/initiate authority. `mint()`/`mintPublic()` run
  inside one transaction that locks the order before the link, revoking any prior active link so
  exactly one survives; `mintPublic()`'s host seam (`PaymentLinkPublicUrlProvider`) composes and
  validates the public URL **before** anything is persisted, so a misconfigured host mints nothing.
  `resolveByToken()` is the anonymous, unlocked read: a **revoked** link resolves to a
  content-redacted, state-only view (status/expiry/exposure only — no order number, lines,
  currency, or totals); every other terminal state (expired, consumed, canceled, refunded) still
  resolves in full, since the payer holding that link needs to understand what happened to their
  bill. Every throwing path — mint refusals, resolve, stale matches, invalid provider URLs — runs
  with the raw token scrubbed from the parameter list or held only as a local, never as a
  live stack-frame argument, so a backtrace reaching a log or a reviewer cannot leak it.
- **Two-phase `initiateByToken()`** — Phase A claims the order/link locks, revalidates every
  predicate, and claims the link's hourly initiation window (default 10/hour, config-clamped
  1-100) all inside one committed transaction; the provider round trip that follows holds no
  transaction and no row lock; Phase B re-locks and rechecks every predicate against a **fresh**
  clock read before trusting the collector's answer and stamping `provider_session_issued_at`.
  Calling `initiateByToken()` from inside a caller-owned transaction throws a dedicated
  `LogicException` rather than running unguarded. Per-link TTL defaults to 7 days
  (config-clamped 1-30). Every typed refusal (unknown/expired/revoked/superseded token, rate
  limit, unavailable return URL, untrusted or missing checkout URL, collector failure) carries no
  URL and quotes neither the token nor a provider message.
- **`PaymentSessionExposureGuard`** — the single authority over non-draft order cancellation.
  Given a locked order, it decides one of: no relevant link (ordinary cancellation proceeds); an
  active, unexpired, never-initiated link (blocks the automatic sweep, but an operator may still
  cancel plainly); or a link that has **ever** issued a provider session, whatever its current
  status (blocks automatic cancellation entirely — an operator may only override by acknowledging
  `accept_late_payment_risk=true`, audited as `payment_session_risk_accepted` in the same
  transaction as the cancellation). The exposure sweep-exclusion prefilter is a lease-aware
  addition to `ExpiryService`; the guard itself re-decides inside each order's own transaction, so
  the prefilter is never mistaken for authority.
- **Admin catalog** — `orders.payment_link.store` / `.destroy` / `.show` (manage mode,
  `POST|DELETE|GET /orders/{uuid}/payment-link`). `store` mints via `mintPublic()` only, never the
  raw-token-returning `mint()`; `show` reads via a new token-free `PaymentLinkService::currentLink()`
  and reports the current exposure decision; `destroy` revokes idempotently by order. Refusals map
  through a closed, publicly documented error-code table; any unmapped throwable — driver failure,
  the transaction guard above — renders a bodiless 500, never a message or trace.

### Changed
- **Cancellation** now runs the exposure guard before stock release on every guarded authority
  (`AdminOrderController::cancel`, `ExpiryService`'s sweep); an inventory ratchet test pins the
  exact set of code paths that transition an order to `canceled` or release its stock, so a future
  authority cannot be added without also wiring the guard.
- **`CheckoutService::paymentReturnMetadata()`** now shares the same `Support\HttpsUrl::isAbsoluteHttps()`
  definition the payment-link return-URL seam uses, removing a duplicate inline validation
  predicate; behavior is unchanged except that an uppercase `HTTPS://` scheme, previously
  rejected, is now correctly accepted per RFC 3986.

### Host obligations (Thallo and any embedding host)
- Bind `Contracts\PaymentLinkPublicUrlProvider` and `Contracts\PaymentLinkReturnUrlProvider` —
  the engine defaults are typed-unavailable, so minting and initiation refuse with a typed 503
  until a host supplies its canonical-origin URLs.
- Carry route-level (IP/route) rate limiting on every public token-bearing surface. The engine's
  per-link hourly ceiling bounds how often one **known** link can open a checkout; it cannot bound
  anonymous enumeration of unknown tokens, which never reach a link to count against.
- Pin `zend.exception_ignore_args=On` in deployment — defense in depth alongside the engine's own
  stack-frame scrubbing of the raw token.
- Map any throwable from `initiateByToken()` that is not a typed `PaymentLinkException` to a
  bodiless 500; the typed set covers payer-facing outcomes only.
- **Requires payvia >= 2.6 semantics** (ensure-live session renewal) for full payment-link
  behavior in production, but the `PaymentCollector` **contract** consumed here is unchanged from
  2.5, so no `composer.json` constraint moves in this release — every collector failure mode,
  including a 2.6 renewal refusal, is caught and surfaced as the typed `checkout_initiation_failed`
  refusal rather than an uncaught exception.

## [1.10.0] - 2026-08-10 — Admin Draft Orders & Walk-In Finalization

**Theme: an admin-born order that acquires its invariants at finalize.** Admins can now build
draft orders (walk-in-first: every identity field optional, no placeholder emails, no guest
credential) and finalize them through a single authority that re-resolves the catalog, recalculates
every total, claims stock atomically, allocates the order number, and transitions to
`pending_payment` under durable idempotency — while drafts remain structurally invisible to every
pre-existing storefront, admin, report, mail, webhook, and reconciliation surface.

### Added
- **`draft` order status** — `draft → [pending_payment, canceled]` in the state machine; BOTH pairs
  are dedicated-path-only: `OrderRepository::transition()` refuses every draft transition;
  finalization goes through the new CAS `finalizeDraftTransition()`, cancellation through
  `DraftCleanupService::cancelDraft()` (draft-specific audit rows — `draft_created`,
  `draft_canceled`, `draft_expired` — never lifecycle events).
- **Admin draft API** (`orders.drafts.*` catalog entries, manage mode): create / list / show /
  update (customer block, fulfillment mode, addresses, live-quoted shipping method, discount code) /
  line add-update-remove / recalculate (the explicit drift-acceptance operation) / cancel /
  finalize. Every mutation CAS-increments `draft_revision`; stale writes are typed conflicts.
- **`DraftFinalizationService`** — tenant-safe preflight (non-revealing 404, zero attempt-ledger
  writes), then one transaction: idempotency claim (`commerce_order_draft_attempts`,
  `X-Idempotency-Key` + SHA-256 request fingerprint; replay returns the finalized order, mismatch
  409, concurrent keys one winner), status/revision/currency conflicts, per-line re-resolution
  (price/addon drift, availability, digital, marketplace, per-line variant-currency guard, delivery
  address requirement), server-side recalculation, atomic stock claim + movements, savepoint-safe
  order-number allocation, snapshot replacement on stable line uuids, discount consumption
  (anonymous identity rules), CAS transition, attempt completion — `OrderPlaced` dispatches only
  after commit, carrying the new `origin` field.
- **Walk-in order schema** — nullable `order_number`/`email`/`guest_token_hash`; new
  `phone_normalized` (strict E.164) + `phone_display`, `customer_name`, `origin`
  (`storefront|admin`, backfilled `storefront`), `fulfillment_mode` (`in_store|delivery`,
  backfilled `delivery` as conservative compatibility), `draft_revision`; new
  `commerce_order_draft_attempts` ledger (tenant purge/adoption registered).
- **`PurchasableLineResolver`** — the shared variant/availability/addon pricing authority behind
  both storefront checkout and draft mutations, with explicit persisted-snapshot vs
  current-selections addon policies and per-line `sellerUuid` exposure.
- **`OrderFulfillmentService`** — non-partitioned fulfillment extracted from the admin controller
  (owns the transaction and exactly-once `OrderFulfilled` dispatch) as a peer of
  `OrderPaymentService::markPaid()`.
- **Admin product search eligibility** — `admin_draft_eligible` + closed
  `admin_draft_ineligible_reason` (`digital|marketplace|unavailable`), one reason authority shared
  with the draft line endpoints.
- **Bounded draft cleanup** — `commerce.orders.draft_ttl_days` (default 30), batched idempotent CAS
  cancellation on the orders-expire cron, isolated from the payment-expiry sweep.
- **`commerce.order_confirmation`** toggle governing admin-origin order-placed mail; the mail
  listener now refuses null/blank recipient emails across every lifecycle template.

### Fixed
- **Storefront wire-projection leak** — `show`/`mine` and the checkout placement response now pass
  through a closed `StorefrontOrderProjection` allowlist (`guest_token_hash`, `tenant_uuid`,
  revision counters and friends can no longer serialize), pinned by sentinel-seeding ratchet tests.
- **`OrderNumberGenerator`** — the competing-insert retry is savepoint-isolated so a caught unique
  violation can no longer poison the enclosing PostgreSQL transaction.
- **`commerce_stock.quantity`/`tracked`** — backfilled (`0`/`false`, behavior-preserving for the
  tracked/quantity read paths; NULL integrity-signal rows are deliberately healed) and now NOT NULL.
- **Customer aggregation and guest linking** no longer read draft rows (the one genuine
  pre-existing cross-status leak).

## [1.9.1] - 2026-08-09 — Order Payable Constant & Invoice Currency Exponent

Additive: one new shared constant, one new invoice-data field, one schema-version bump. No changes
to existing endpoints, no default changes, no dependency changes.

### Added
- **`OrderPayable::TYPE` constant** (`Glueful\Extensions\Commerce\Payments\OrderPayable`) — the one
  Commerce payable-type string (`'commerce_order'`), now consumed by every production call site that
  previously re-declared the literal privately (`CheckoutService::initiatePayment()`,
  `OrderPaymentConfirmationHandler::supports()`, `OrderNotifiable::getNotifiableType()`,
  `RefundService::callAndFinalize()`, `ChargebackService::SUPPORTED_PAYABLE_TYPE`).
- **`InvoiceData` gains `order.currency_exponent`** — derived from the order's own `currency`
  through the existing `Money::exponentFor()` authority (never a second ISO map, never tenant
  settings). An order whose stored currency isn't a recognized ISO 4217 code now throws rather than
  silently defaulting the exponent to 2. `schema_version` bumps `1 → 2` to reflect the new field.

## [1.9.0] - 2026-08-01 — Host-Bound Payment Return URLs & Payable Metadata

Additive throughout: one new optional contract, two optional trailing constructor collaborators,
and richer payable metadata. No changes to existing endpoints, no default changes, no dependency
changes — an install that binds nothing new behaves exactly as 1.8.0.

### Added
- **Payment payable metadata + host-bound return URLs** — `CheckoutService::initiatePayment()`
  now feeds payvia's payable metadata convention: the payer `email` on every payable (Paystack
  requires it at initialize), and `callback_url`/`cancel_url` from a new optional
  `Glueful\Extensions\Commerce\Contracts\OrderPaymentReturnUrlProvider` a HOST app may bind
  (commerce is headless and cannot know the storefront's return pages). The provider receives the
  COMPLETED order row (order number final), so one path serves initial placement, durable replay,
  and `retryPayment()` — no placeholder substitution, no request-host trust. Returned URLs are
  validated as absolute HTTPS; a throwing provider or invalid output is logged and degrades the
  payment leg to the existing `init_failed` result without rolling back the placed order. Absent
  binding = no URL metadata, byte-identical to today. `CheckoutService` also gains an optional
  trailing `LoggerInterface` collaborator (NullLogger default) — every existing construction site
  is unaffected.

## [1.8.0] - 2026-07-29 — Storefront Card Reads & Account Seams

Additive throughout: two new tables, four new storefront routes inside the existing `auth` +
tenant account group, one new service seam, and four batched catalog reads. No changes to
existing endpoints, no default changes, no dependency changes. Installs that use none of the new
surfaces behave exactly as before.

### Added
- Four additive batched catalog reads for storefront card surfaces (products-by-uuids with
  buyer availability, first-category projections, required-add-on presence, primary media) —
  `ProductRepository::findActiveBuyerAvailableByUuids()` (reuses `activeFilteredQuery()`, the
  buyer-availability predicate authority), `CategoryRepository::firstCategoryProjectionsForProducts()`,
  `AddonRepository::hasRequiredForProducts()`, and `ProductMediaRepository::primaryForProducts()`.
  All four share one pinned uuid-list normalizer (`Support\UuidBatch`: malformed dropped,
  first-occurrence dedupe, first-100 cap, empty → no query) and issue exactly one query per
  non-empty call. No schema changes, no new routes, no writes.
- Account-backed wishlist: `commerce_wishlists` + `commerce_wishlist_items` (migration 020),
  `WishlistService`, and `GET/POST/DELETE /commerce/account/wishlist` with
  `POST /commerce/account/wishlist/import`. A parent list row per (tenant, user) carries the
  revision claim every growth path takes, so the 100-item cap holds under concurrent saves and
  imports instead of being a count-then-insert race (proved by three real-PostgreSQL races).
  Display order is an explicit `position` — saves take the front, imports append to the back —
  not a timestamp, which would put freshly imported rows ahead of the account's own older items.
  Inserts run in a nested transaction so a unique violation cannot poison the caller's
  transaction, and only a verified duplicate becomes an idempotent no-op. Availability is
  checked before a product can consume a slot and re-checked on every read, so an inactive
  product leaves the list without deleting the saved row. The cap is refused explicitly rather
  than evicting a deliberately saved item, and import reports imported/unavailable/overflow
  separately — including valid identifiers beyond the batch limit, which would otherwise be
  dropped silently. Both tables join the tenancy inventory, so registration, adoption,
  diagnostics and purge carry them.
- `GuestOrderClaimService`: customer-safe claiming over the existing race-safe
  `OrderRepository::linkGuestToUser()`. `claim()` requires BOTH the guest credential and a
  normalized verified-email match; every failure returns the same non-revealing 404, and
  re-claiming an order you already own is a no-op success. `claimAllByVerifiedEmail()` is a
  deliberately weaker, bounded historical import for hosts to expose as an explicit, confirmed,
  audited action. Shipped as a service seam with **no route**: Commerce cannot establish that an
  email is verified, so the calling application — which owns the verified-account context —
  invokes it server-side.
- `UuidBatch::UUID_PATTERN` is now public: the single anchored catalog-identifier pattern shared
  by batch normalization, the wishlist service and the HTTP DTOs.

## [1.7.0] - 2026-07-25 — Runtime Download-Link Lifetime & Marketplace Master Switch

Two additive keys on the 1.6.0 settings seam. No schema changes, no new env vars, no dependency
changes; installs without a seam binding behave exactly as before.

### Added
- **`commerce.marketplace.enabled` joins the runtime-settings seam** —
  `CommerceSettings::marketplaceEnabled()` (boolean-ish override, config/env fallback `false`),
  now backing `MarketplaceMode::installEnabled()` — the single choke point both behavioral
  consumers (CheckoutService's master-off fast path, the seller webhook outbox publisher)
  re-check per call. A host settings screen can therefore switch marketplace mode on and off at
  runtime. Commerce's OWN marketplace REST routes remain gated on the raw env value in
  routes.php — route registration is genuinely boot-time and precedes tenant context.

### Added
- **`commerce.downloads.url_ttl` joins the runtime-settings seam** — `CommerceSettings::downloadsUrlTtl()`
  (override-first, defensive int casting, config/env fallback `300`), consulted by both signed
  download URL producers (`DownloadUrlSigner` and `CommerceDownloadBlobPolicy`'s grant window),
  so a host settings screen can tune download-link lifetime at runtime without touching env.

## [1.6.0] - 2026-07-25 — Per-Product Order Activity, Catalog List Summary & Settings Seam

One additive admin read, an additive enrichment of the admin product list, and a host seam that
makes store settings runtime-editable (Thallo's Store settings tab is built on it). No schema
changes, no new env vars, no dependency changes; every addition is inert unless a host binds it.

### Added
- **`GET /admin/products/{uuid}/orders`** (`products.orders.index`, catalog 104 → 105): the
  most recent orders CONTAINING a product plus a windowed, product-attributed activity summary
  — `{window_days, summary: {orders, revenue_minor}, recent: [...]}`. Orders join through their
  lines' variants, so a multi-line order appears once; `recent` rows cross the wire through the
  same `OrderProjection::forAdmin` whitelist as every admin order surface; the summary mirrors
  the products report's discipline exactly (statuses `paid/fulfilled/refunded`, report time
  `placed_at` falling back to `created_at`, revenue = the SUM of THIS product's line totals,
  never orders' grand totals). `days` clamps to 1-365 (default 30), `per_page` to 1-20
  (default 5); unknown/cross-tenant/tombstoned products 404 non-revealing.
- **Price/stock summary on `GET /admin/products`** — six additive keys per row
  (`variant_count`, `price_from`, `price_to`, `currency`, `stock_quantity`, `stock_tracked`)
  so an admin catalog list can show what a product costs and how many are on hand. Two batched
  reads cover the whole page (`VariantRepository::forProducts` plus the new
  `StockRepository::stockProjectionsForProducts`), never one pair per row. `price_from` equals
  `price_to` for single-variant products, and price spans ALL variants — the merchant's own
  catalog view, with the row's `status` answering sellability. `stock_quantity` is never a
  fabricated zero: it is `null` when nothing is tracked AND when any variant has lost its
  `commerce_stock` row (an unknown total beats a silently-short sum). Unlike the per-product
  `products.stock.index` read, that drift does NOT throw here — a browsing list must not 500
  because one variant drifted, and `DiagnosticsReport`'s `variants_missing_stock` remains the
  loud channel. No new route: the existing `products.index` entry simply returns more per row.

- **Runtime-editable store settings seam** — `Support\CommerceSettingsOverride` (a host
  contract shaped like `CommerceTenantResolution`: apps MAY bind an implementation, e.g. one
  backed by a tenant-scoped settings table) plus `Support\CommerceSettings`, the one typed read
  surface for `commerce.currency`, `commerce.tax.flat_rate_bps`,
  `commerce.orders.number_format`, `commerce.orders.expiry_minutes`, `commerce.cart.ttl_days`,
  `commerce.reports.low_stock_threshold`, and the null-tolerant invoice identity keys
  (`commerce.seller.name/address/tax_id`, read by `ConfigSellerIdentityProvider`). Every
  internal read of those keys now goes
  through it: a bound override wins (consulted at USE time, mid-request — the only ordering
  compatible with tenant-scoped stores, since `overrideConfig()` is boot-only by design), a
  malformed or null override falls back to config, and with no binding behavior is byte-for-byte
  what it was. Implementations must return null rather than throw — config/env stays the
  always-working fallback.
- **Existence probes + setup-time currency support** — `OrderRepository::anyExistsForTenant`
  (the currency LOCK's predicate for hosts: recorded orders are the durable money history),
  `VariantRepository::anyExistsForTenant` (a "priced products exist" hint, e.g. to warn that a
  setup-time currency change reinterprets draft prices), and
  `VariantRepository::reassignCurrencyForTenant` (rewrites every variant's currency CODE while
  keeping amounts exactly as typed — required because checkout hard-rejects variants whose
  currency doesn't match the store, so an unlocked currency change must carry the catalog with
  it).

### Upgrade Notes
- Hosts using restricted mounts must allowlist `products.orders.index` to adopt it (fail-closed
  as always — nothing mounts until approved).

## [1.5.0] - 2026-07-23 — Per-Product Read Surface & Revision Guard

Six new per-product read endpoints (categories, tags, attributes, media, children, stock) close
the gap between the existing per-product replacement mutations and their read side, all wrapped
in a `{revision, items}` envelope that pairs naturally with an optimistic-concurrency
`expected_revision` guard now supported by all five replacement mutations. Purely additive: the
non-marketplace admin catalog grows from 98 to 104 entries with zero changes to any existing
endpoint. No schema changes, no new env vars, no dependency changes.

### Added
- **Six per-product read endpoints** —
  `GET /admin/products/{uuid}/categories|tags|attributes|media|children|stock`. Each returns
  `{revision: int, items: [...]}` (revision is always read before items, so a concurrent write can
  only ever cost a later CAS save a harmless 409, never a false pass). `items` is a whitelisted
  projection, never a raw row dump.
  - categories/tags: `{uuid, name, slug}`, ordered by `name`.
  - attributes: `{attribute_uuid, name, values, used_for_variants, visible, position}`, ordered by
    `position`.
  - media: `{uuid, blob_uuid, role, position, alt, variant_uuid}`, ordered by `position`.
  - children: `{uuid, name, slug, status, deleted, position}`, ordered by `position`. Attached
    tombstoned children are NEVER hidden — they surface with `deleted: true` instead of
    disappearing; a not-yet-attached tombstoned product still can never be newly attached.
  - stock: `{variant_uuid, tracked, quantity}` per variant. A missing `commerce_stock` row for a
    tracked variant is an integrity failure, never synthesized as untracked/zero stock — the read
    throws `StockIntegrityException` rather than returning a silently partial list.
  - All six 404 on an unknown, cross-tenant, or tombstoned **parent** product (non-revealing — the
    same signal for "doesn't exist" and "not yours").
- **`expected_revision` CAS guard** on all five existing replacement mutations (`PUT
  .../categories`, `.../tags`, `.../attributes`, `.../media/order`, `.../children`) — an optional
  integer field. Absent: today's serialize-only behavior, byte-for-byte. Present and matching:
  claims the revision and proceeds exactly as before. Present and stale: **409**, with state left
  completely unchanged (no partial write). Present against an unknown, cross-tenant, or tombstoned
  product: **404**, never 409 — a tombstone always wins over a staleness signal.
- **Children replacement retains already-attached tombstones**: a `PUT .../children` call that
  leaves a currently-attached tombstoned child in the proposed set is accepted as a no-op for that
  child; the physical/digital co-attachment rule applies only to brand-new attachments and
  still-live retained children, never to a retained tombstone.
- **`StockIntegrityException`** (`src/Inventory/StockIntegrityException.php`) — thrown by the new
  stock read when any variant's stock row is missing — plus a new `variants_missing_stock` key in
  `DiagnosticsReport::build()['database']`, surfacing every orphaned variant (`{tenant_uuid,
  product_uuid, variant_uuid}`) across every tenant for operational triage.
- **`AdminRouteCatalog` grows from 98 to 104 entries**: `products.categories.index`,
  `products.tags.index`, `products.attributes.index` (domain `taxonomy`), `products.media.index`,
  `products.children.index` (domain `products`), `products.stock.index` (domain `inventory`,
  alongside `stock.adjust`) — all `GET`, mode `view`.

### Upgrade Notes
- **Restricted-mount hosts must explicitly allowlist the 6 new keys** to adopt them —
  `AdminMountProfile::restricted()` is fail-closed by construction, so an embedding host's
  existing allowlist is unaffected and these endpoints stay unmounted there until consciously
  added.
- **API clients reading product children should expect a new `deleted` boolean** on each item — an
  attached tombstoned child is now visible in the read rather than silently absent.
- No schema changes, no new env vars, no dependency-floor changes.

## [1.4.1] - 2026-07-23 — Admin Order Wire Projection

Security-hardening patch: admin order endpoints no longer return raw `commerce_orders` rows on
the wire. No schema changes, no new env vars, no dependency changes.

### Fixed
- **Admin order responses are now projected through a whitelist (`OrderProjection::forAdmin`)
  instead of returning raw database rows.** Affected paths: `GET /admin/orders` (list),
  `GET /admin/orders/{uuid}` (detail), the `cancel`/`mark-paid`/`fulfill` mutation responses,
  and the recent orders embedded in `GET /admin/customers/{key}`. The dropped columns are
  internal-only: `id`, `tenant_uuid`, `guest_token_hash` (secret-derived guest checkout token
  hash), `marketplace_partitioned`, `fulfillment_revision`, and `refund_revision`. Every
  business-facing column (identifiers, statuses, totals, currency, buyer/contact fields,
  `addresses`, `metadata`, timestamps) is unchanged. Pre-existing since 1.0.0; these endpoints
  are authenticated (`commerce:read`/`commerce:write` scopes), so exposure was limited to
  credentialed admin clients.
- **Internal behavior is unaffected:** the order-detail `seller_orders` embed still keys off the
  order's own `marketplace_partitioned` snapshot (read before projection), and the
  `OrderFulfilled` event still carries the full raw row for listeners and webhook fan-out. The
  projection is fail-closed: a future `commerce_orders` column stays off the admin wire until
  explicitly added to the whitelist.

### Upgrade Notes
- Admin API clients that read any of the six internal columns listed above must stop — they are
  no longer present in responses. No documented or SPA-consumed field is removed.

## [1.4.0] - 2026-07-23 — Mountable Admin Route Catalog

The non-marketplace admin surface (98 endpoints) is now declared once in a mountable catalog, so
an embedding host can re-mount the same controllers under its own prefix, middleware, and
permission model without hand-copying route declarations. Purely additive: Commerce's own admin
mount is byte-identical to 1.3.x (parity proven route-by-route against a checked-in fixture). No
schema changes, no new env vars, no dependency-floor changes.

### Added
- **`AdminRouteCatalog` + `AdminMountProfile` (`src/Http/Routing/`) — the declarative, mountable
  inventory of the non-marketplace admin surface.** Each of the 98 entries carries a stable `key`,
  method/path, controller/action, an explicit authorization `mode` (`view` | `manage` — never
  inferred from the HTTP method), an explicit `kind` classification (`json`/`bulk`/`unusual`),
  and a `domain`. `AdminMountProfile::native()` is the only way to mount the complete catalog;
  an embedding host uses `AdminMountProfile::restricted()`, which REQUIRES a non-empty explicit
  key allowlist (fail-closed — a newly added Commerce endpoint stays unmounted in a host until
  consciously approved) and a route-name prefix guaranteeing name uniqueness across mounts. The
  profile's mode→middleware map lets each mount bind its own permission model (Commerce's native
  mount keeps `require_scope:commerce:read|write`; a host can map modes to its own gates).
  Marketplace routes never enter the catalog — they remain in `routes.php` behind
  `commerce.marketplace.enabled`.

### Changed
- **`routes.php` mounts the admin group from the catalog** with the native profile. Byte parity
  with the 1.3.x hand-written routes is proven by `tests/Integration/Http/AdminRouteMountParityTest`
  against the checked-in `tests/fixtures/admin_route_inventory_1_3.json` (method, path,
  controller/action, flattened middleware, and route name — legacy routes carried no names and the
  native mount registers none). Marketplace and storefront/account groups are untouched.

## [1.3.0] - 2026-07-21 — Embeddable Host Seams

Nine additive host-integration seams that let a hosting application (e.g. Thallo) run Commerce as
an embedded slice — per-workspace tenant resolution, catalog/slug lifecycle events, a convergent
cart-line upsert, durable checkout idempotency, and a closed payment-presentation view model —
plus a PostgreSQL tracked-stock fix. No schema changes, no new env vars, no dependency-floor
changes; every seam is inert (byte-identical 1.2.x behavior) unless a host explicitly binds or
calls into it.

**Theme: host-integration seams for Thallo's commerce adoption** — four additive
seams a hosting app can plug into to run Commerce as an embedded slice: an
optional tenant-resolution override, an after-commit product-lifecycle event,
a read-only cross-domain catalog contract, and a tenant-purge service. No
schema changes, no new env vars; every seam is inert (byte-identical 1.2.x
behavior) unless a host explicitly binds into it.

- Added `Glueful\Extensions\Commerce\Tenancy\CommerceTenantResolution`, an optional host-bound seam that `CommerceServiceProvider::makeTenantResolver()` checks first, ahead of the existing sentinel/shared-resolver selection. When bound it wins unconditionally (even over `commerce.tenancy.enabled=false`) and is re-read on every call rather than latched, so a host that changes its resolution logic at runtime is reflected immediately. When nothing is bound, resolution is byte-for-byte the existing 1.2.x behavior.
- Added `Glueful\Extensions\Commerce\Events\ProductDeleted`, dispatched by `CatalogService::deleteProduct()` via `db($context)->afterCommit(...)` from inside the same transaction that performs the tombstone — exactly once per successful delete, never on an unknown/cross-tenant uuid, a repeat delete, a losing concurrent claim racer, or a rolled-back transaction. Dispatch is fault-isolated (ordinary `dispatch()`, not `dispatchOrFail()`) so a listener failure can never threaten an already-committed tombstone.
- Added `Glueful\Extensions\Commerce\Catalog\CatalogReader`, a read-only, tenant-scoped, total (never-throws) contract for other domains to check a product's existence/tombstone state without depending on `ProductRepository`/`CatalogService` directly. Registered as a shared service backed by the new `ProductRepositoryCatalogReader` adapter.
- Added `Glueful\Extensions\Commerce\Tenancy\CommerceTenantPurge`, a shared service that hard-deletes every commerce row for a tenant (`purgeTenant()`) and reports remaining rows per table as a verify step (`countTenantRows()`), inside a single transaction. Purging the sentinel tenant (`''`) is refused with an `\InvalidArgumentException`. Coverage is complete: every tenant-scoped table in `DiagnosticsReport::tenantTables()` (mirroring `TenantAdopter`'s own list, exactly like adoption) PLUS the 11 child tables that carry no `tenant_uuid` column of their own and are reachable only through a parent's uuid — `commerce_order_lines`/`commerce_order_events` (via orders), `commerce_refund_lines` (via refunds), `commerce_cart_lines` (via carts), the product↔category/tag/attribute join tables and `commerce_product_children` (via products), `commerce_attribute_values` (via attributes), and `commerce_shipping_zone_locations`/`commerce_shipping_methods` (via shipping zones). Every child table is deleted first, via a parent-join subquery, in the same transaction, before its parent. `countTenantRows()` counts the same complete set the same way, so a `verify()` built on it is a genuine zero-tenant-reachable-rows assurance rather than a partial one that ignores line-item and audit-trail data.

**Theme: catalog lifecycle, cart-line, checkout-attempt, and payment-presentation
seams for Thallo's commerce adoption (Slice 2)** — four further additive host
seams on top of Slice 1's host-integration block: closed-vocabulary storefront
catalog-change/slug-change events with a single unbypassable stock chokepoint,
a convergent cart-line upsert alongside the existing accumulating one, a
typed checkout-attempt idempotency authority with in-transaction coordination,
and a closed payment-presentation view model. No schema changes, no new env
vars; every seam is inert (byte-identical 1.2.x behavior) unless a host
explicitly binds/calls into it.

- Added `Glueful\Extensions\Commerce\Events\StorefrontCatalogChanged`, a broad after-commit storefront cache-invalidation signal with a CLOSED `reason` vocabulary (`product.created`/`product.updated`/`product.status_changed`/`product.deleted`/`variant.changed`/`stock.changed`/`media.changed`/`category.changed`/`tag.changed`/`attribute.changed`/`addon.changed` — the constructor throws on anything else) and a nullable `productUuid` for taxonomy-definition-level changes with no single owning product. Dispatched via the new `Glueful\Extensions\Commerce\Catalog\StorefrontCatalogChangeDispatcher` shared collaborator from every storefront-visible catalog/inventory write path, including a single unbypassable chokepoint at `StockRepository::decrement()/increment()/incrementChecked()` that covers checkout decrement, refund/cancel/expiry restock, and manual inventory adjustment with zero code changes in any of those callers.
- Added `Glueful\Extensions\Commerce\Events\ProductSlugChanged`, dispatched after commit exactly once per successful product rename (never on create, never on a slug-less or unchanged-value patch, never on rollback), plus `Glueful\Extensions\Commerce\Catalog\SlugLifecycleAuthority`, a Commerce-local seam Commerce never binds an implementation of itself: a bound pack-owned slug ledger is claimed synchronously inside the SAME transaction as the create/rename it guards, before the write, so a rejected slug rolls back the whole attempt.
- Added `CartService::putLine()` beside the existing `addLine()`: an idempotent "set this variant+add-ons to exactly this quantity" upsert (inserts, updates, or removes a line to converge on the desired total) versus `addLine()`'s accumulating add-to-quantity behavior. Reuses the identical checkout-claim protocol, line-identity (variant + add-on-selection hash), and stock-availability validation as `addLine()`/`setLineQuantity()`, validating the desired FINAL quantity rather than a delta.
- Added `Glueful\Extensions\Commerce\Orders\CheckoutAttemptAuthority` (with `CheckoutAttemptContext`/`CheckoutAttemptReplay`), a durable checkout-idempotency seam Commerce never binds an implementation of itself: `claimOrReplay()` runs inside `placeOrder()`'s placement transaction before cart validation, and `complete()` runs in the same transaction immediately after the order is inserted, so a bound implementation's claim can never commit separately from the order it completes. `CheckoutService` gained an appended-optional `attemptAuthority` collaborator and `placeOrder()` an appended-optional `CheckoutAttemptContext` parameter; whenever either is absent, checkout runs zero attempt-table queries and stays byte-identical to pre-Task-3 behavior. A same-key/same-fingerprint replay reloads and returns the original order and guest credential without dispatching a second `OrderPlaced` or creating a second order; a same-key/different-fingerprint reuse throws and rolls back the whole placement.
- Added `Glueful\Extensions\Commerce\Orders\CheckoutPresentation`, a closed payment-presentation view model that classifies `placeOrder()`'s `payment` array into `['action' => 'manual'|'redirect'|'reference'|'unavailable', ...allowlisted fields]` and never passes a collector's raw payload through. `manual` allowlists exactly `ManualPaymentCollector`'s real display field (`instructions`); `redirect` requires an absolute `https` URL (parsed and validated; a relative, `http://`, or `javascript:` URL is `unavailable`, never a downgraded `reference`); `reference` carries an opaque `reference` plus an optional `gateway` display hint. Any unrecognized or malformed shape — including `initiatePayment()`'s own `init_failed` failure shape — resolves to `unavailable` and is logged (status/provider only, never the raw payload). Registered as a shared service on `CommerceServiceProvider`, softly resolving a bound PSR-3 logger when present.

### Fixed
- **Tracked-stock checkout/restock now works on PostgreSQL.** `StockRepository::decrement()` and `incrementChecked()` compared the boolean `tracked` column against a literal `1` (`... AND tracked = 1`), which PostgreSQL rejects with `operator does not exist: boolean = integer` — so a checkout that decrements a **tracked** (physical) product, and refund/cancel restock of one, failed on Postgres. It went unnoticed because the SQLite test lane treats `1` as a boolean and the existing checkout fixtures use untracked (digital) products. Both statements now bind `true` as a parameter (matching `StockReportRepository`'s existing pattern). Present since 1.2.x; SQLite/MySQL were unaffected.

## [1.2.1] - 2026-07-20 — Marketplace Integrity Fixes

Three marketplace hardening fixes on top of 1.2.0: a ledger-conservation guard on operator
chargeback attribution, tenant-paired webhook job resolution, and bounded seller-facing delivery
error messages. No new env vars, no migrations, no API shape changes; behavior tightens only
(422 where a malformed attribution previously posted, generic error text where raw exception
messages previously surfaced).

### Fixed
- **Chargeback attribution lines must now be strictly positive** — both the operator endpoint
  (`POST /commerce/admin/marketplace/chargebacks/{uuid}/attribution`) and
  `ChargebackService::attributeAndPost()` reject any line whose `amount` is zero or negative with a
  `422`. Previously a signed mix (e.g. `-50` and `+150` for a `100` chargeback) satisfied the
  sum-equals-amount check while the posting gate silently skipped the negative per-seller net and
  posted the inflated positive one — 150 of ledger movement for 100 of chargeback cash, breaking
  ledger conservation. A conservation regression test now pins that posted chargeback debits sum to
  exactly the chargeback amount.
- **Webhook delivery queue hints now carry the tenant** — `DeliverSellerWebhookJob` payloads include
  `tenant_uuid` and the job resolves the delivery row by the `(tenant, uuid)` pair instead of a
  uuid-only lookup (delivery uuids carry no cross-tenant uniqueness constraint, so a hypothetical
  collision could previously route the job to another tenant's row and leave the intended delivery
  waiting for the recovery sweep). Hints enqueued by a pre-fix install with jobs still in flight at
  upgrade time fall back to the legacy uuid-only resolution and continue to deliver.
- **Webhook delivery errors shown to sellers are now bounded generic messages** — a transport
  failure or unexpected internal exception during delivery previously persisted the raw exception
  message into the seller-visible `last_error` field (which can embed resolved network addresses or
  implementation details). The detail is now logged internally only; `last_error` carries a fixed
  generic message. HTTP-status failures (`HTTP 500`) and the already-generic SSRF safety message are
  unchanged.

## [1.2.0] - 2026-07-20 — Multi-Vendor Marketplace

The optional multi-vendor marketplace, built as vertical slices MV1–MV5c-2 on top of the single-vendor
core: an opt-in two-level switch, shared partitioned checkout, a commission & settlement ledger,
provider payouts with reserves and chargebacks, seller suspension enforcement, seller API keys, and
isolated per-seller outbound webhooks. Every slice is inert (zero marketplace-table queries,
byte-identical behavior) while the master switch is off. Requires framework 1.71.0 and
extension-contracts 1.5.0; provider payouts and dispute ingestion are fulfilled by payvia 2.1.0
through the neutral contracts ports. Migrations `010`–`019` first-publish together in this release.

**Theme: optional marketplace foundation (MV1)** — a two-level opt-in multi-seller
layer (install master switch + per-workspace activation) with zero behavior change
while off: two new migrations, no changes to any existing table or route.

- Added an optional Marketplace MV1 foundation behind a new install master switch, `commerce.marketplace.enabled` (env `COMMERCE_MARKETPLACE_ENABLED`, default `false`). While off, the marketplace/seller route groups are never registered and ordinary Commerce request paths execute zero marketplace-table queries — existing API behavior stays byte-identical.
- Added per-workspace activation (`commerce_marketplace_settings`) on top of the master switch, guarded by a catalog adoption gate: a workspace cannot activate while any product still lacks a seller, with an optional `default_seller_uuid` to bulk-adopt them. Deactivation is fail-closed and non-destructive — seller/membership/attribution data is untouched, and re-activation re-runs the same gate.
- Added seller identity and lifecycle (`onboarding|active|suspended|closed`) and seller memberships with a fixed, code-defined role vocabulary (`seller_owner|seller_admin|seller_staff|seller_analyst`) behind a `SellerRoleAuthority` seam, plus an anti-lockout last-owner guard on every seller.
- Added catalog ownership: a nullable `commerce_products.seller_uuid`, a dedicated guarded adoption/transfer operation (never a raw patch), and a global per-workspace lock order (workspace → sorted sellers → sorted products) that makes activation-vs-create, close-vs-create, and transfer races deterministic rather than merely test-observed — proven under real two-connection PostgreSQL races.
- Added seller-scoped catalog/inventory/membership APIs (`/commerce/seller/...`) and platform marketplace administration APIs (`/commerce/admin/marketplace/...`), both config-gated behind the master switch and requiring an active workspace for seller-member operational surfaces; operator foundation surfaces (seller/membership CRUD, adoption, transfer) remain available while a workspace is inactive.
- Added migration `010_CreateMarketplaceSellerTables`; the nullable `commerce_products.seller_uuid` column and its `(tenant_uuid, seller_uuid)` index are folded into `001_CreateCommerceCatalogTables` (installs whose catalog migration already ran must add the column/index manually). `DiagnosticsReport` and `commerce:tenancy:adopt` stay marketplace-aware regardless of the master switch, so data created before a switch-off remains coherent.
- No storefront changes: public product payloads never carry `seller_uuid` in MV1.

**Theme: shared checkout & seller orders (MV2)** — one customer order placed at
checkout now fans out into immutable per-seller order partitions with exactly
reconciled money attribution, independent parent-derived fulfillment, and a
payment-confirmation PII gate — inert (zero seller-table queries, byte-identical
behavior) whenever the marketplace workspace isn't active for that order.

- Added shared checkout: a partitioned checkout (marketplace active) computes each seller's exact share of subtotal/discount/shipping/tax/grand-total via a deterministic largest-remainder allocator and writes one immutable `commerce_seller_orders` row per participating seller, alongside the existing single customer order — every reconciliation invariant (`Σ` per-seller = order total, for each of subtotal/discount/shipping/tax/grand-total) is hard-asserted inside the checkout transaction. Value discounts allocate per line; free-shipping allocates the shipping waiver per seller instead. Tax is `line_detailed` when a tax-breakdown is available, else `aggregate_allocated`.
- Added a transfer-safe checkout claim protocol: checkout claims the participating sellers (never the workspace-wide lock) then the participating products, both in ascending UUID order, and re-reads before writing. A concurrent transfer/suspension/closure that changes a product's seller mid-checkout rolls back the whole attempt and retries once automatically from a fresh snapshot; a second drift, or a participating seller that isn't `active`, returns a controlled `409 checkout_conflict` — proven under real two-connection PostgreSQL races (checkout-vs-transfer in both commit orderings, checkout-vs-suspend, checkout-vs-close).
- Added an immutable `commerce_orders.marketplace_partitioned` marker, set once at placement and never mutated: a partitioned order stays child-aware and keeps its `seller_groups` projection forever, even after the workspace later deactivates; a non-partitioned order stays byte-identical regardless of any later activation.
- Added the payment-confirmation seller PII gate: a seller order's `confirmed_at` is stamped on every child, atomically with the parent's `pending_payment → paid` transition, in the SAME database transaction — proven to commit or roll back together under real two-connection contention. A pending or pre-payment-canceled seller order is a non-revealing 404 on every seller-facing surface; a paid-then-canceled order remains seller-visible as history.
- Added independent, parent-derived fulfillment: each seller order carries its own `fulfillment_status`/carrier/tracking; the parent's `fulfillment_status` (`unfulfilled|partial|fulfilled`) rolls up from its children and the parent order transitions to `fulfilled` only once every non-canceled child is. Every fulfillment mutation claims the parent's `fulfillment_revision` before any child, so concurrent child fulfillments serialize and the rollup — and the `OrderFulfilled` event — can never double-fire, proven under real two-connection PostgreSQL races. Whole-order cancellation (from `pending_payment` or `paid`) fans out to every child; partial (single-seller) cancellation is deferred to a future release.
- Added seller-facing order surfaces (`GET /commerce/seller/{sellerUuid}/orders`, `GET .../orders/{sellerOrderUuid}`, `POST .../orders/{sellerOrderUuid}/fulfill`) exposing only that seller's own confirmed lines, allocated totals, and a normalized shipping-only customer address allowlist; operator surfaces (`GET /commerce/admin/orders/{uuid}` breakdown, `POST .../seller-orders/{sellerOrderUuid}/fulfill`, existing fulfill/cancel endpoints) gain full-visibility seller-order detail and fan-out; the consolidated customer order projection (`GET /commerce/orders/{number}`) gains an allowlisted `seller_groups[]` array only when the order is partitioned.
- Added migration `011_CreateSellerOrderTables` for the new `commerce_seller_orders` table; the `commerce_order_lines` (`seller_uuid`, `discount_amount`, `tax_amount`, plus a `(order_uuid, seller_uuid)` index) and `commerce_orders` (`marketplace_partitioned`, `fulfillment_revision`) columns are folded into `004_CreateCommerceOrderTables` (installs whose order migration already ran must add these columns/index manually). `DiagnosticsReport` and `commerce:tenancy:adopt` treat `commerce_seller_orders` as marketplace-aware regardless of the master switch, exactly like the MV1 trio.
- No behavior change while the master switch is off, or for a non-partitioned order once it's on: checkout/payment/fulfillment/cancellation/projection execute zero marketplace-table queries and the customer projection never carries `seller_groups`.

**Theme: commission & settlement ledger (MV3)** — every payment-confirmed and
refund-completed partitioned order posts commission and settlement facts to an
append-only per-account ledger atomically with the lifecycle transition; balances
derive from the ledger; operators run manual payouts and audited commission-policy
changes; sellers and operators get financial reports — inert (zero settlement-table
queries, byte-identical behavior) whenever the marketplace workspace isn't
partitioned for that order.

- Added operator-only commission policy (`percentage` or `fixed`, resolved product → seller → workspace → `config/commerce.php` `marketplace.commission`, which is concrete and never all-null) with a durable, append-only `commerce_commission_policy_events` audit row written in the SAME transaction as every policy mutation — audit-insert failure rolls back the mutation. Sellers may read effective and snapshotted commission policy but never write it; the seller catalog write path rejects any commission field with a field-specific `422` on create and update.
- Added an immutable per-line commission snapshot at checkout (`commission_source/kind/bps/fixed/basis/amount`) plus each seller order's exact summed `commission_amount` — resolved and written once, never rewritten by a later policy edit.
- Added an append-only `commerce_marketplace_ledger` with canonical per-account identity (`seller:{uuid}` | `marketplace`), signed integer-minor-unit amounts, a closed entry-type vocabulary, and deterministic idempotency (a duplicate posting key verifies every immutable field and either no-ops or fails loud — never a duplicate row). A per-`(tenant, account_key, currency)` account lock (`commerce_ledger_account_locks`, the MV1 workspace-lock idiom generalized) serializes every balance-affecting posting, claimed in sorted account-key order across multi-seller postings.
- Added atomic payment posting: `markPaid()` posts each participating seller's `sale_credit`/`commission_debit` inside its own transaction, after payment confirmation and before the `OrderPaid` event — any posting failure rolls back the paid transition itself.
- Added atomic refund posting: `applyCompletion()` derives each refund line's merchandise-capped contribution and per-line cumulative commission reversal at completion time (never at gateway-reservation time, so concurrent refunds against the same line always net out exactly), posts per-seller `refund_debit`/`commission_reversal` plus any unattributable remainder to the marketplace account, and hard-asserts the posted total equals the refund amount exactly.
- Added derived, currency-separated balances (`available`, `reserved`, `paid_out`, lifetime gross sales/commission/refunds/commission-reversed/adjustments) — always a fresh `SUM` over the ledger, never a stored mutable balance.
- Added manual operator payouts (`POST /commerce/admin/marketplace/payouts`): claims the seller account lock, rechecks available balance under it, and refuses (`422`) an amount that would overdraw — proven under real two-connection PostgreSQL races that a concurrent payout can never overdraw a concurrently-refunded account, in both commit orderings. Added operator ledger adjustments (`POST /commerce/admin/marketplace/adjustments`) for signed, reasoned corrections that may drive a balance negative — compensating-entry only, never an edit.
- Added a read-only `commerce:marketplace:reconcile` command that scans paid orders, completed refunds, and payouts directly (never by parent order status) for a missing, duplicated, or mismatched posting — it never posts.
- Added seller (`GET /commerce/seller/{sellerUuid}/financials/...`) and operator (`GET /commerce/admin/marketplace/financials/...`, `.../sellers/{uuid}/balance`, `.../sellers/{uuid}/report`) financial report/balance/payout/commission-policy surfaces, all config-gated behind the master switch.
- Added migrations `012_CreateMarketplaceLedgerTables` (ledger, account locks, commission-policy events) and `013_CreatePayoutTable`; commission columns are folded into `001_CreateCommerceCatalogTables` (products), `004_CreateCommerceOrderTables` (order lines), and `010_CreateMarketplaceSellerTables` (sellers, workspace settings), and the seller-order commission sum into `011_CreateSellerOrderTables` (installs whose migrations already ran must add these columns/tables manually). `DiagnosticsReport` and `commerce:tenancy:adopt` treat all four new tables as marketplace-aware regardless of the master switch, exactly like the MV1/MV2 tables.
- No behavior change while the master switch is off, or for a non-partitioned order once it's on: checkout/payment/refund/fulfillment execute zero settlement-table queries and post nothing.

**Theme: provider payouts (MV4)** — a provider-neutral payout/transfer saga on top
of the MV3 settlement ledger: real money moves to a seller through a configured
payments provider, with in-flight balance protection, bounded automatic retries,
provider reconciliation, and provider-reported reversals — inert (manual payouts and
all ledger semantics unchanged, zero new queries) whenever no provider is bound.
Release chain: `glueful/extension-contracts` 1.5.0 → `glueful/payvia` 2.1.0 →
`glueful/commerce` 1.2.0; commerce depends on the contract only, never on payvia.

- Added the reserve → execute → finalize payout saga (`PayoutService::execute()`, mirroring `RefundService`'s gateway saga): reserve claims the seller account lock, rechecks available balance under it, refuses (`422`) before any hold if the destination isn't provider-`ready` or the amount would overdraw, then posts a `reserve_hold` and commits — all before any provider I/O. Execute calls the bound `PayoutCollector::transfer()` strictly outside any database transaction. Finalize claims the payout out of `pending` via a single-finalizer-wins CAS and applies the outcome: `PAID` converts the hold into a real debit; `PENDING`/`UNKNOWN` leave the hold standing and schedule a reconcile; a confirmed `RETRYABLE_FAILURE` keeps the hold and schedules the next attempt (or terminalizes and releases the hold on the final allowed attempt); `TERMINAL_FAILURE` releases the hold immediately. An `UNKNOWN` outcome (or a transport throw) never advances the attempt and always raises `PayoutOutcomeUnknownException` — only a reconcile may resolve it.
- Added a `pending` seller-balance component, split from `reserved` by whether a ledger hold references a payout: an in-flight provider payout now shows as `pending` while a hold from any other future use (e.g. a risk reserve) would show as `reserved` — the two never collide. `available`/`paid_out` semantics are unchanged.
- Added per-attempt provider idempotency: attempt `n` uses the deterministic key `{payoutUuid}:attempt:{n}` for both its `transfer()` call and every `status()`/reconcile call about that same attempt; a new attempt key is minted only after a *confirmed* retryable failure, never while an attempt is `UNKNOWN`/`PENDING`.
- Added bounded automatic retries: `PayoutRepository::claimRetryableForAttempt()` is a guarded CAS from `failed+retryable+due` to `pending` that increments `attempt_count`, clears the backoff timer, and re-arms a reconcile watchdog *before* any provider I/O runs, so a crash right after a claim is recovered by reconciliation rather than a blind second retry. The operator single-payout retry (`POST /commerce/admin/marketplace/payouts/{uuid}/retry`) uses the identical CAS but may bypass the due-time wait; neither path can exceed the configured `max_attempts`, and a terminal/exhausted payout is never resurrected.
- Added provider reconciliation (`PayoutService::reconcile()`, contract-only — commerce never reads payvia's own tables): resolves a still-unresolved `pending` attempt via `PayoutCollector::status()`, and — on a slower cadence — scans `paid` payouts for provider-reported reversals. A cumulative `reversedAmount` posts only the unseen delta as a `payout_reversal` (partial reversals stay `paid`; a full reversal reaches `status=reversed`); a provider regression on an already-paid row (an unexpected status, or a `reversedAmount` that goes backward or exceeds the payout) is logged as an integrity finding and never reposts or releases money. There is no operator "reverse"/clawback endpoint — MV4 only processes what the provider itself reports.
- Added provider-sourced payout-destination readiness: a new `commerce_seller_payout_accounts` table (one opaque, provider-owned `account_ref` per tenant/seller/provider) whose `readiness_state` is set only by syncing from `PayoutCollector::inspectDestination()` — never by an operator "mark ready". Reserve refuses (`422`) unless a `ready` account exists for the payout's provider, checked before any lock claim or hold. Inspection I/O never runs under a database lock; a concurrent account replacement makes a stale inspection result a no-op instead of marking the wrong destination ready, and an in-flight payout keeps its snapshotted destination even if the account is later reattached.
- Added scheduled payout batches (`commerce:marketplace:payouts:run-batch`, CLI-only — no HTTP batch action) and sweeps (`:payouts:retry-sweep`, `:payouts:reconcile-sweep`, `:payouts:sync-payout-accounts`): the batch amount is derived from the seller/currency account's *locked* available balance at the moment the account lock is claimed (never an unlocked candidate hint), optionally capped by a per-currency maximum and skipped below a per-currency minimum — this is what lets concurrent batch workers serialize on the account lock instead of ever duplicating an amount. Every sweep processes candidates independently, so one seller's failure never aborts the rest.
- Added operator (`POST .../payouts/execute`, `POST .../payouts/{uuid}/retry`, `POST`/`POST .../payouts/accounts[/sync]`, all `commerce:write`) and seller (`GET .../payouts/accounts`, provider/state/last-synced only, never the opaque `account_ref`) HTTP surfaces, config-gated the same way as every other marketplace route; the existing seller payouts list gains sanitized status/provider/provider_ref/failure fields while the pre-MV4 manual-payout projection stays byte-identical. `PayoutException` maps to a clean `422`, never a `500`.
- Folded the provider-payout columns (`status`, `method`, `provider`, `provider_ref`, `destination_ref`, `failure_code`/`reason`, `retryable`, `attempt_count`, attempt/reconcile timing, `reversed_total`, `completed_at`) directly into the still-unreleased `013_CreatePayoutTable` migration alongside two new retry/reconcile sweep indexes, and added migration `014_CreateSellerPayoutAccountsTable`; `external_ref`/`created_by` become nullable at the schema level (a provider row is written before either is known) while the manual `record()` service continues to require both explicitly. `DiagnosticsReport` and `commerce:tenancy:adopt` treat `commerce_seller_payout_accounts` as marketplace-aware regardless of the master switch, exactly like every other settlement table.
- No behavior change with the master switch off or with no `PayoutCollector` bound: manual payouts and all ledger semantics are unchanged byte-for-byte, the provider saga is cleanly unreachable (a `422`, never a fatal error), zero new queries touch the payout-destination table or its sweep indexes on ordinary request paths, and an old-shaped payout insert that never knew these columns existed still reads back `status=paid, method=manual`.

**Theme: risk, reserves & negative balances (MV5a)** — rolling per-seller reserves,
provider-reported chargebacks, and negative-balance/debt recovery on top of the MV3/MV4
settlement ledger — inert (zero reserve holds, zero chargeback rows, byte-identical
manual/refund/payout behavior) whenever no reserve policy is configured and no
chargeback is ingested. Ships in the SAME bundled release train as MV4: `glueful/framework`
1.71.0 → `glueful/extension-contracts` 1.5.0 → `glueful/payvia` 2.1.0 → `glueful/commerce`
1.2.0; migrations `010`–`016` first publish together in that release. Commerce depends on
the contract event only, never on payvia.

- Added rolling per-seller reserves: a two-level `reserve_bps`/`reserve_days` policy (per-seller override, nullable, falling back to a workspace default; `0` on either level disables the reserve for that level without inheriting) resolves once at settlement and is snapshotted onto each hold — a later policy change never touches an existing hold. The reserve base is the seller's net merchandise proceeds after commission, excluding tax and shipping (`max(0, subtotal - allocated_discount - commission_amount)`, cross-checked against the equivalent `attributed_total - allocated_shipping - allocated_tax - commission_amount`), floored at zero; `release_at` is the seller order's own `confirmed_at` plus the snapshotted `reserve_days`. Every workspace/per-seller policy mutation writes an append-only `commerce_reserve_policy_events` audit row in the same transaction as the change.
- Added a scheduled, idempotent reserve-release sweep (`commerce:marketplace:reserves:release-sweep`, host-cron-invoked CLI, no in-process scheduler) that claims each due hold's seller/currency account lock, re-derives its remaining amount fresh from the ledger, and releases only the positive remainder — a hold already partially consumed by an earlier chargeback or refund releases exactly what's left, never a stale original amount, and never twice.
- Added durable, idempotent provider chargeback ingestion via a new inbound `ProviderChargebackEvent` contract (event-first: the row is inserted before any posting, under a `(tenant, provider, provider_event_id)` idempotency claim that verifies an exact-payload replay and rejects a conflicting reuse as an integrity error). A full chargeback (equal to the original charge) auto-expands proportionally across seller-order lines via a deterministic largest-remainder allocator and posts atomically in the same transaction; a partial chargeback requires an operator to supply explicit line attribution before it posts. Attribution keys off the immutable per-line seller snapshots, never live seller data. Eligibility follows the order's own immutable `marketplace_partitioned` marker, never current workspace activation — a historical partitioned order keeps ingesting chargebacks after the workspace later deactivates.
- Added reserve-first, proportional chargeback reversal shared with refunds via one `ReserveConsumptionService`: a seller's net liability draws down held reserves earliest-`release_at`-first (FIFO; indefinite manual holds sort last) before the remaining debit posts in full — the seller debit reverses the full attributed amount including attributable shipping/tax, while the commission reversal stays capped to the merchandise basis using the existing refund-style cumulative cap. A reserve is never over-released (`reserved >= 0` always); any chargeback amount that resolves to no seller line, or exceeds total seller allocations, posts against the marketplace account explicitly, never silently assigned to a seller.
- Added negative-balance/debt: once eligible reserves are exhausted, the remaining chargeback (or refund) debit posts in full, allowing a seller's derived `available` to go negative — there is no separate mutable "debt balance", `debt = max(0, -available)` is purely derived and surfaced alongside `available`/`pending`/`reserved`/`paid_out`. A future `sale_credit` nets debt down automatically through ordinary ledger arithmetic; an in-flight provider payout is never implicitly cancelled by a chargeback arriving mid-payout. Provider and manual payouts now additionally require zero outstanding debt (`debt == 0`), and scheduled payout batches skip any indebted seller — independently, per candidate.
- Added compensating chargeback reversals (a provider-reported dispute win or re-credit) as a SEPARATE event in the same `commerce_chargebacks` table (`kind=reversal`, correlated via `related_chargeback_uuid`) — never a mutation or deletion of the original chargeback's rows. Posts a `chargeback_credit` plus the matching `commission_debit` re-application, capped so cumulative compensation across however many reversal events never exceeds the original's own postings (an over-amount or regressing observation is an integrity finding, never a fabricated positive post); if the original consumed a still-unexpired rolling reserve, the compensation re-holds that same reserve up to what was originally consumed by it, capped at the reserve's own original amount.
- Added audited manual operator overrides layered on top of the rolling-reserve lifecycle: an emergency reserve hold/release (caller-idempotent, actor + reason required, an indefinite hold that never auto-releases) via the same `reserve_hold`/`reserve_release` ledger machinery every other path uses, and an explicit, audited positive `adjustment` for operator debt forgiveness — the chargeback/ledger history stays immutable; forgiveness is a new compensating credit, never a mutation.
- Added a dedicated operator surface (`AdminReserveController`, `commerce:write`/`commerce:read`, 8 routes: workspace/per-seller reserve-policy PATCH, chargeback ingestion + attribution POST, manual reserve hold/release POST, debt-forgiveness POST, and a seller-reserves-plus-debt GET) and a sanitized seller-facing read (`GET .../financials/reserves`: `reserved` total, `debt`, and upcoming reserve releases — amount + `release_at` only, no provider event internals or payment references leaked). No operator "reverse a chargeback" endpoint exists anywhere — reversals are provider-reported only.
- Folded the rolling-reserve policy columns (`reserve_bps`/`reserve_days`, workspace default NOT NULL default `0`, per-seller override nullable) directly into the still-unreleased `010_CreateMarketplaceSellerTables`, and the `reserve_uuid`/`chargeback_uuid` ledger correlation columns (plus indexes) into the still-unreleased `012_CreateMarketplaceLedgerTables` — `LedgerRepository`'s insert/replay-verify allowlist expands from 12 to 14 immutable fields accordingly. Added migrations `015_CreateSellerReservesTable` (durable reserve holds + append-only `commerce_reserve_policy_events` policy audit) and `016_CreateChargebacksTable` (durable `commerce_chargebacks` provider events + `commerce_chargeback_lines` attribution rows); migrations `010`–`016` first publish together in Commerce 1.2.0 — no upgrade migration, no ALTER. `DiagnosticsReport` and `commerce:tenancy:adopt` treat all four new tables as marketplace-aware regardless of the master switch, exactly like every other settlement table.
- Contract-only coupling: Commerce depends only on the neutral `ProviderChargebackEvent` VO (extension-contracts 1.5.0); it never names or reads a payvia table and carries no composer dependency on payvia. The dispatching listener uses the framework's new strict-dispatch seam (`EventService::dispatchOrFail()`, framework 1.71.0) so a failing Commerce listener leaves the durable provider event redispatchable rather than silently swallowed.
- No behavior change while the master switch is off, or with reserve policy `0`/`0` and no chargeback ever ingested: zero reserve holds, zero chargeback rows, no new routes exposed, manual/refund/payout responses stay byte-identical, and an ordinary (non-payout/non-chargeback/non-reserve) request path executes zero queries against any of the four new tables — proven under real two-connection PostgreSQL races that a chargeback's reserve consumption + debit under the shared seller/currency lock can never be overdrawn by a concurrent payout, and that a concurrent reserve-release sweep can never double-release a reserve a chargeback is concurrently consuming.

**Theme: seller suspension & lifecycle enforcement (MV5b)** — makes seller suspension
actually mean something across storefront, checkout, and payouts: soft-delisted from the
storefront and unbuyable at checkout, payouts frozen while the ledger keeps accruing, but
already-placed paid orders stay honored and fulfillable — an operator-only, audited,
prospective, fully-reversible transition. Ships in the SAME bundled release train as
MV4/MV5a: `glueful/framework` 1.71.0 → `glueful/extension-contracts` 1.5.0 →
`glueful/payvia` 2.1.0 → `glueful/commerce` 1.2.0; migrations `010`–`017` first publish
together in that release. Commerce-only — no new framework/contracts/payvia coupling.

- Added mandatory reason + actor on every seller-lifecycle transition (`suspend`/`reactivate`/`close`, `commerce:write`): a blank reason or missing actor is a `422` before any claim or write, and every transition writes an append-only `commerce_seller_lifecycle_events` audit row (`from_status`, `to_status`, `actor_uuid`, `reason`) in the SAME transaction as the `commerce_sellers.status` write — a failed audit insert rolls back the transition too. Re-suspending an already-`suspended` seller (or reactivating an already-`active` one) is a stable no-op that writes no new event; an incompatible transition (reactivating or suspending a terminally `closed` seller, or `onboarding → suspended`) is a controlled `409`, never a `500`.
- Added a centralized buyer-availability predicate (`seller_uuid IS NULL OR seller.status = 'active'`) applied to dedicated buyer reads (`ProductRepository::findBuyerAvailableByUuid/BySlug`, storefront listing/search) and cart add/update/pricing: a suspended or closed seller's products soft-delist from the storefront and are rejected at cart-add with the same stable unavailable-product error a delisted product returns — without ever mutating the product row. Reinstatement restores visibility automatically, with no product-row rewrite. The predicate is a genuine no-op for a sellerless (non-marketplace-store) product and for a product owned by an `active` seller; the shared `findLiveByUuid`/`findLiveBySlug` reads stay tombstone-only and unfiltered for every admin/catalog-mutation/importer/relationship/inventory/media/download/attribution path.
- Added checkout revalidation under the existing MV2 `workspace → seller → product` claim order: a suspended seller fails checkout even for an item added to the cart before suspension, and a checkout can never create an order for a seller after suspension has committed — proven under real two-connection PostgreSQL races in both commit orderings.
- Added payout freeze: `PayoutService` now requires `SellerRepository` and claims the seller's own revision — the SAME primitive `suspend()`/`reactivate()` claims — strictly before the seller/currency ledger account lock, inside both `record()`'s and `reserve()`'s transaction. A new manual or provider payout for a non-`active` seller is refused (a stable `422`) before any lock is claimed or anything posted; a scheduled batch candidate is silently skipped instead. An already-committed manual payout keeps replaying successfully after a later suspension, and an already-reserved provider payout keeps reconciling to completion — suspension never cancels, reverses, or strands in-flight money. The ledger keeps posting normally regardless of status (sale credits, refunds, chargebacks, commissions, reserves/releases, adjustments) — no funds are ever mutated merely because status changed. Proven under real two-connection PostgreSQL races, both commit orderings: a payout is never created for a seller after suspension commits.
- Added a restricted seller-member fulfillment surface while suspended: `commerce_seller:<capability>` gains a route-level `allow_suspended` opt-in, fail-closed by default (a stable `409` on every other seller route) — order list/detail, fulfillment/tracking, balance/financial summary, and reserve history remain available; catalog, inventory, membership, payout, and policy routes do not. The capability check still applies on every opted-in route; `allow_suspended` never grants a capability. Already-placed paid orders remain visible and fulfillable through suspension regardless of the seller's current status, and operator fulfillment is always fully available.
- Added an operator-only, tenant-bound, paginated lifecycle-history read (`GET /commerce/admin/marketplace/sellers/{uuid}/lifecycle`, `commerce:read`, ordered `created_at DESC, id DESC`) with a non-revealing 404 identical for an unknown or cross-tenant seller.
- `close` now also requires a reason and folds into the same lifecycle audit; residual-balance disposition on close remains out of scope for this release — a closed seller's derived balance stays visible and untouched. `closed` shares buyer-unavailability with `suspended` (both excluded by the same predicate) but stays terminal and irreversible — the two states are never otherwise collapsed.
- Added migration `017_CreateSellerLifecycleEventsTable` (`actor_uuid` `NOT NULL` at the schema level); migrations `010`–`017` first publish together in Commerce 1.2.0. `DiagnosticsReport` and `commerce:tenancy:adopt` treat the new table as marketplace-aware regardless of the master switch, exactly like every other settlement table, and the operator lifecycle-history read is paginated and tenant-bound.
- No behavior change while the master switch is off, or with no seller ever suspended: storefront listing/search/direct-read, cart, checkout, fulfillment, and payout responses stay byte-identical, the buyer-availability predicate is a no-op for `active`/sellerless products, and an ordinary (non-product/non-seller/non-payout) request path executes zero queries against the new lifecycle-audit table.

**Theme: seller API keys (MV5c-1)** — lets a seller issue its own scoped machine
credentials for programmatic access, reusing the framework's hardened
`Glueful\Auth\ApiKey\ApiKeyService` for all crypto (generation/hashing/prefix/
rotation/expiry/revocation) while Commerce owns only the seller binding and
per-request authorization semantics — inert (session auth and every existing
surface byte-identical, zero key-table queries on a non-API-key request) with no
seller keys ever issued. Requires a small framework change — `ApiKeyService::rotate()`
now returns the successor's `new_uuid` and shortens (never extends) the predecessor's
expiry to the earlier of its existing expiry and the grace deadline — bundled into
framework 1.71.0 alongside the MV5a `dispatchOrFail` seam. Release chain: `glueful/framework`
1.71.0 → `glueful/commerce` 1.2.0 (migration `018`, joining the still-unpublished
`010`–`018` train); no contracts/payvia coupling.

- Added seller self-service machine credentials (`POST/GET /commerce/seller/{sellerUuid}/api-keys`, `POST .../api-keys/{lineageUuid}/rotate`, `POST .../api-keys/{lineageUuid}/revoke`, gated by a new `commerce.seller.apikeys.manage` capability granted to `seller_owner`/`seller_admin`) — a rotation-stable lineage (`commerce_seller_api_keys`) owns tenant/seller/subject/scopes/status/expiry and a mutation revision, with one direct credential row per generated framework key (`commerce_seller_api_key_credentials`) resolved by the exact authenticated `api_key_uuid` — Commerce never walks the framework's `rotated_from_id` chain.
- Added a dedicated, code-defined `SellerApiKeyCapabilityCatalog` — an explicit allow-list of the exact capabilities a machine key may ever declare (catalog/inventory read+write, orders read+fulfill, reports/payouts read); credential/membership administration and payout execution are never grantable. Declared scopes must be an exact, non-empty, wildcard-free subset of both the catalog and the acting subject's live role — empty or wildcard scopes are rejected at create time (`422`), since the framework treats an empty scope list as unrestricted.
- Added per-request authorization as the three-way intersection of the key's validated declared scopes, the subject's CURRENT live seller-role capabilities, and the grantable catalog — revalidated on every request via `SellerApiKeyAuthorizer`, run inside the existing `SellerMemberMiddleware` pipeline before its own seller/membership/lifecycle checks. A membership removal, role reduction, seller suspension, or closure therefore takes effect on the very next key request with no key state to update; a key-authenticated request flows through the identical MV5b `allow_suspended` gate a session does (a suspended seller's key reaches only the 5 allow-listed routes; a closed seller's key reaches nothing, its membership deactivated). Principal integrity (`request.user_id === lineage.subject_user_uuid`) and exact scope equality between the framework-authenticated copy and the binding are enforced before the route's own seller-membership lookup ever runs; any API-key request with no Commerce binding — even one whose framework principal is an active seller member — is denied with the same non-revealing response as an unknown seller. A key can never select another seller through a header or route parameter.
- Added grace rotation and whole-lineage revocation, both serialized on the lineage's own revision, itself claimed only after re-deriving the acting manager's live authority under the seller's own revision (`seller revision → fresh actor re-read → lineage revision → framework/credential writes` — the same lock order membership mutations already use, closing authority/suspension TOCTOU races). Rotation never changes the subject or expands scopes, even when performed by a different manager; revocation always kills every generation, current and any grace predecessor. Re-revoke is a stable no-op with no second audit event, a rotate against an already-revoked lineage is a `409`, and an unknown or cross-seller lineage is a `404` — proven under real two-connection PostgreSQL races in both commit orderings (rotate-vs-revoke, and create/rotate/revoke against a concurrent manager demotion or seller suspension).
- Added a bounded, fail-closed `auth_denied` audit (`commerce_seller_api_key_events`, append-only, alongside `created`/`rotated`/`revoked`) written only for an authenticated request that resolves to a genuine Commerce binding — a random or non-Commerce key can never grow the table. Reasons use a closed vocabulary and are deduplicated to at most one row per lineage/reason/UTC-minute; an audit-write failure still denies access. Rows are purged past a configurable retention window (`commerce.marketplace.api_keys.auth_denied_retention_days`, default 90) by a new host-cron-invoked `commerce:marketplace:api-keys:purge-denials` command — permanent mutation events are never subject to retention.
- Management (create/list/rotate/revoke) requires an interactive JWT-backed session — never merely "not an API key": every other auth provider, and any request carrying `api_key_uuid`, is refused with a stable `403` before seller/membership handling ever runs.
- Added migration `018_CreateSellerApiKeysTables`; `DiagnosticsReport` and `commerce:tenancy:adopt` treat all three new tables as marketplace-aware regardless of the master switch, exactly like every other settlement table.
- No behavior change while the master switch is off, or with no seller key ever issued: session auth and every existing surface stay byte-identical, and the per-request authorizer is a zero-key-table-query no-op for any request whose `auth_method` isn't `api_key`.

**Theme: seller outbound webhooks (MV5c-2)** — lets a seller receive its OWN
marketplace events at a registered HTTPS endpoint, reliably and securely: durable
at-least-once delivery with signed payloads, bounded retries with dead-letter and
replay, strict per-seller isolation, and MV5b-consistent suspend-pause/close-cancel
lifecycle — reusing the framework's hardened HMAC signing and a new SSRF-safe
webhook resolver while Commerce owns all seller-scoped data and lifecycle — inert
(zero webhook-table queries, byte-identical behavior) whenever the marketplace
master switch is off, and at most one bounded indexed probe with zero writes when
active but no endpoint matches. Requires a small framework change — the private
`Client::assertSafeFetchUrl()` is extracted into a public `SafeOutboundTargetResolver`
exposing two profiles (`resolveSafeFetch()`, byte-identical to today's behavior, and
a new, stricter `resolveWebhook()`) plus a new `Client::safeWebhookRequestAsync()`
that resolves and IP-pins exactly once immediately before every delivery connection
— bundled into framework 1.71.0 alongside the MV5a/MV5c-1 seams. Release chain:
`glueful/framework` 1.71.0 → `glueful/commerce` 1.2.0 (migration `019`, joining the
still-unpublished `010`–`019` train); no contracts/payvia coupling.

- Added an isolated, transactional per-seller outbox: seller-relevant state-changing services call `SellerWebhookOutboxPublisher::capture()` INSIDE the same database transaction as the authoritative business transition (order placement, payment, both cancellation paths, seller fulfillment, refund completion, both manual and provider payout-paid paths, direct stock adjustment, and product adoption/transfer) — an outbox write failure rolls back the whole business transition, so there is no committed-state-without-outbox crash window. Each event snapshot is attributed and sanitized PER PARTICIPATING SELLER — a multi-seller event fans out to one allow-list-projected payload per seller containing ONLY that seller's own resource data, proven under real two-connection PostgreSQL races (capture vs. concurrent suspension, both commit orderings) that one seller's payload can never carry another seller's data, name, or uuid.
- Added encrypted-at-rest signing secrets (`commerce_seller_webhook_secrets`, framework `EncryptionService`, AAD-bound to `tenant:endpoint:secret`): an endpoint has exactly one `current` secret and at most one unexpired `previous` secret during a bounded rotation-overlap window, retired on the next rotation. The raw secret is returned to the seller exactly once, at registration or rotation — no read/list surface ever includes it, and overlap keeps an already-in-flight delivery's signature verifiable even when rotation commits mid-flight, proven under real two-connection PostgreSQL races.
- Added a strict webhook SSRF-safe resolver profile (`SafeOutboundTargetResolver::resolveWebhook()`, framework 1.71.0) alongside the existing, backwards-compatible safe-fetch profile over one shared core: registration validates a seller-supplied URL without issuing any request (rejecting credentials, fragments, non-default ports, IP-literal hosts, malformed IDNs, and non-HTTPS schemes, and resolving/rejecting every A/AAAA record in blocked address space); every delivery connection re-resolves and IP-pins exactly once immediately beforehand via `Client::safeWebhookRequestAsync()`, closing the DNS-rebind/TOCTOU gap between registration and send. A safety-check failure is a terminal delivery failure whose seller-facing message never exposes a resolved internal address.
- Added lease-recoverable, exact-byte signed delivery: each attempt signs the EXACT stored event-snapshot bytes (never a re-encode) with the endpoint's current secret via the framework's `WebhookSignature`, through a crash-safe claim lease (`delivering` status, a random token, and an expiry set before any HTTP I/O runs) — the commit of that claim is the in-flight linearization point. A scheduled recovery sweep (`commerce:marketplace:webhooks:sweep`) reclaims any lease whose expiry has passed and re-enqueues any due row whose wake-up hint was lost; every finalizer is token-checked, so a stale (already-reclaimed) worker can never overwrite a newer attempt — proven under real two-connection PostgreSQL races that a reclaim and a late stale-token finalize can never both win.
- Added retryable/terminal classification (network errors, timeouts, 408/425/429/5xx retry; any other 4xx terminal), bounded exponential backoff with jitter honoring a clamped `Retry-After`, dead-letter on exhaustion or a terminal failure, seller-initiated replay of a dead-letter delivery (a brand-new attempt lineage against the SAME event snapshot, never mutating the original's history), and a per-endpoint consecutive-failure auto-disable that pauses that endpoint's OTHER pending work without touching any other endpoint — proven under real two-connection PostgreSQL races that an endpoint enable commits cleanly against a concurrent auto-disable in both orderings, and that a fresh delivery claim genuinely observes the counter's post-enable reset rather than a stale pre-reset value.
- Added reasoned seller-suspend and endpoint-disable pause (mirroring MV5b's freeze precedent): a delivery generated while its seller is suspended is still durably captured but born `paused` with zero consumed attempts, its remaining retry delay persisted and reconstructed with database time on reinstatement — an endpoint-level pause is entirely independent and never resumed by a seller reinstatement or vice versa. Added tombstone delete (revokes every secret, terminally cancels pending/paused work, retains all history, refuses re-enable) and seller close (disables every endpoint and terminally cancels its pending/paused deliveries) — an in-flight delivery that started before either transition may still finish and record its result.
- Added the seller self-service management surface (`POST/GET /commerce/seller/{sellerUuid}/webhooks`, `PATCH/POST/DELETE .../webhooks/{uuid}[/rotate-secret|/disable|/enable]`, `GET .../webhooks/{uuid}/deliveries`, `POST .../webhooks/{uuid}/deliveries/{deliveryUuid}/replay`, gated by a new `commerce.seller.webhooks.manage` capability granted to `seller_owner`/`seller_admin` and deliberately excluded from the MV5c-1 seller-API-key capability catalog) — gated JWT-interactive-ONLY via the existing `interactive_session` middleware, so a machine API key can never register, read, rotate, or replay a webhook even with the capability somehow in its declared scope. Every mutation is durably audited (`commerce_seller_webhook_endpoint_events`, append-only, no secrets).
- Added a retention purge command (`commerce:marketplace:webhooks:purge`, host-cron-invoked): deletes `delivered`/`dead_letter`/`canceled` deliveries and their now-orphaned event snapshots older than `commerce.marketplace.webhooks.retention_days` (default 90), scoped per tenant. `pending`, `paused`, and `delivering` rows are never purged — including a `delivering` row whose crash-safe claim lease has already expired, which only the recovery sweep may touch — and a tombstoned endpoint plus its audit trail follow their own, longer, untouched retention policy.
- Added migration `019_CreateSellerWebhookTables` (endpoints, secrets, event snapshots, deliveries, endpoint audit); `DiagnosticsReport` and `commerce:tenancy:adopt` treat all five new tables as marketplace-aware regardless of the master switch, exactly like every other settlement table.
- No behavior change while the master switch is off: a genuinely webhook-wired business transition executes zero queries against any of the five new tables and its response stays byte-identical. With the marketplace active but no matching endpoint for a participating seller, capture performs at most one bounded indexed subscription probe and writes nothing.

## [1.1.0] - 2026-07-16 — Concurrency Hardening

**Theme: transactional-core hardening** — atomic checkout claims, checked order
transitions, fail-closed catalog writes, tenant route middleware, and controlled
422s where concurrent or duplicate input previously produced database errors.
No new env vars, no migrations; error semantics tighten (409/422 where blind
writes or 500s occurred before).

- Hardened the transactional core against concurrent mutation: checkout claims the cart with an atomic active→converted flip (a losing duplicate checkout gets a controlled 422, and a failed checkout restores the cart); cart line/discount/merge mutations serialize through the same claim (merge orders cart claims by UUID to avoid deadlock); every order status transition (payment, cancellation, expiry, fulfillment, full refund) is an affected-row-checked `WHERE status = ?` update, so lifecycle events like `OrderPaid` can no longer double-fire.
- Made product/variant/stock creation a single fail-closed transaction (a failed variant or stock insert no longer strands an orphan product row), and every product/variant patch now runs the guarded claim primitive — including single-field slug/sku patches — so no write can race a concurrent delete or land on a tombstoned parent.
- Added tenant middleware to the public, account, and admin commerce route groups when tenancy is enabled, and rejected duplicate refund-line attribution with a controlled 422 (probe-checked before insert) instead of a database unique-constraint 500.
- Fixed `POST /commerce/admin/orders/{uuid}/fulfill` returning a 500 for an unknown or
  cross-tenant order; it now 404s exactly like `cancel()`.
- Pinned `glueful/extension-contracts` to the released `^1.4.0` (was the `dev-dev`
  path repository).

## [1.0.0] - 2026-07-16 — Initial Release

**Theme: the complete commerce platform** — catalog breadth (categories, tags, attributes,
media, add-ons, reviews), orders with refunds and transactional email, digital delivery,
customer aggregates, DB-backed shipping zones and tax tables behind delegating provider
contracts, reports, and full API parity (pagination, filters, shows, bulk endpoints, public
storefront browse/reviews). Integer minor units throughout; claim-based concurrency proven
by two-connection PostgreSQL race tests; requires framework ≥ 1.70.0.

- Added Commerce extension scaffold and Glueful extension metadata.
- Added integer-minor-unit money utilities and hashed cart/order token handling.
- Added catalog tables and services for products, variants, and single-store currency enforcement.
- Added inventory stock ledger with atomic oversell-safe decrements.
- Added pure pricing totals with discount, shipping, and tax composition.
- Added transactional discounts with usage limits and once-per-buyer redemption keys.
- Added cart tokens, line management, discount application, and guest cart merge support.
- Added shipping and tax contracts with config-backed defaults.
- Added order numbering, immutable line snapshots, order events, state transitions, expiry, and restock behavior.
- Added checkout orchestration with transactional stock decrement, totals validation, order placement, and retryable payment initiation.
- Added payment confirmation handling through `glueful/extension-contracts`, including amount/currency checks and late-payment rejection events.
- Added storefront product, cart, checkout, and guest order APIs with header-only bearer tokens.
- Added admin catalog, stock, discount, and order APIs.
- Added runtime request DTOs plus OpenAPI operation/response metadata for Commerce HTTP APIs.
- Added pagination for admin and customer order listing APIs.
- Added maintenance CLI commands and `commerce:diagnose`.
- Added tenant-mode resolver wiring, fail-closed tenant context handling, tenant table registration, and `commerce:tenancy:adopt`.
- Added partial/full order refunds with automatic stock restock, a gateway-backed settlement saga, and idempotent refund requests.
- Added order notes attached to admin/system order actions, with actor resolution.
- Added opt-in transactional email for order lifecycle events (placed, fulfilled, refund settled, etc.), with mailer, listeners, and templates.
- Added invoice data v1 (seller identity, line/tax/totals snapshot) and a dedicated invoice endpoint.
- Fixed `fulfill()` to dispatch the `OrderFulfilled` event, which was previously silently skipped.
- Removed the standalone admin `mark-refunded` endpoint; refunds are now the single source of truth for an order's refunded state.
- Added product media (cover + gallery) attach/reorder/detach endpoints with blob validation.
- Added categories and tags taxonomy with per-product assignment endpoints.
- Added product attributes (global and per-product custom) with visible/hidden storefront echo control.
- Added external and grouped product types, including grouped-child ordering and external URL/button metadata.
- Added product add-ons (select/checkbox/text) with snapshot pricing, cart-line hash identity, and admin CRUD.
- Added customer reviews with a moderation workflow and transactional rating rollups.
- Added storefront `GET /commerce/products` and `GET /commerce/products/{slug}` enrichments: media, categories, tags, attributes, add-ons, children, rating, and external metadata.
- Added multi-tenant coverage and claim-based concurrency protection for all Layer 2 catalog tables.
- Added digital-download definitions (admin CRUD on variants, private-blob and digital-variant validation) and a checkout-time purchase-line entitlement snapshot that survives later definition edits or deletes.
- Added snapshot-derived, idempotent, self-healing digital-download grant issuance (quantity aggregation across add-on-distinct lines, overflow guard, bounded token-collision retry) plus a `commerce:downloads:backfill` operator CLI.
- Added order-authenticated digital-download listing and atomic signed-URL minting, plus a public email deep-link redemption route, sharing one guarded mint primitive with full-refund and expiry/revocation handling.
- Added `CommerceDownloadBlobPolicy`, a blob-access policy contributor enforcing grant/definition-aware VIEW/INFO/DELETE/SIGN rules through the framework's composite blob-policy registry.
- Added digital-download deep links to the `order_paid` transactional email on first grant issuance, with issuance failures isolated from mail delivery so the plain email always still sends.
- Added order-derived admin customer aggregation (`GET /commerce/admin/customers` and `/{key}`, grouped by user uuid or normalized email) with soft username enrichment via `UserProviderInterface`.
- Added `commerce:customers:link-guests`, an operator CLI that links guest orders to a resolvable user account by exact-match normalized email.
- Added a storefront authenticated address book (`GET/POST /commerce/account/addresses`, `PATCH/DELETE /commerce/account/addresses/{uuid}`) with parent-claim serialization and default shipping/billing swap-in-transaction.
- Added optional `shipping_address_uuid`/`billing_address_uuid` checkout integration that snapshots a caller-owned saved address into the order exactly like an inline address.
- Added the address book to the admin customer detail endpoint when keyed by user uuid.
- Added shipping zones with geographic locations (country/state/postcode, including wildcard patterns) and per-zone methods (flat, free-over-threshold, per-shipping-class table), a shipping-class taxonomy, and tax-rate tables (country/state/postcode-matched, per tax-class, priority-ordered, `shipping_taxable`), with full admin CRUD, claim-serialized zone/class/rate mutations, and cascading zone deletes.
- Added nullable `tax_class` (products) and `shipping_class_uuid` (variants) fields end-to-end through create/update DTOs, services, repositories, and admin/storefront projections, preserving the resolved shipping-class slug alongside the raw uuid.
- Added DB-backed shipping-zone rate quoting and line-level tax calculation (per-class tax rates, `shipping_taxable`, largest-remainder discount allocation into per-line taxable amounts) via delegating providers that fall back to config-based shipping/flat-rate tax byte-identically when a tenant has no zone or rate rows.
- Hardened variant creation to claim (not just read) a referenced shipping class's revision, closing a TOCTOU gap against a concurrent class delete so create/update/delete all serialize against the same class row.
- Added multi-tenant coverage (isolation, name/slug reuse, adopter/registry coverage) and pgsql-verified claim-based concurrency protection for shipping zones, shipping classes, and tax rates.
- Added four read-only admin reports over a UTC date window (`GET /commerce/admin/reports/{sales,products,customers,stock}`, `commerce:read`-scoped): sales (gross/net revenue, refunds, AOV, and a window-scoped pending-orders count, bucketed by day/ISO-week/month with zero-filled series and an independently-computed summary), products (ranked variant sales by revenue or quantity with deterministic tie-breaks and line-attributed refunds, paginated), customers (new-vs-returning counts keyed by the same user/guest-email identity as the customer aggregation endpoint, bounded DB-side distinct aggregates instead of a `(days x customers)` blowup), and stock (point-in-time out-of-stock/low-stock variant list against a configurable threshold, paginated).
- Added a shared `ReportWindow` (UTC `from`/`to` defaults, 366-day span cap, day/week/month bucket boundaries) and `ReportRollup` (pure-PHP day-to-week/month folding with zero-fill) used by the sales and customers reports, plus driver-aware `DateBucketSql`/`ReportBoundarySql` SQL helpers (SQLite/MySQL/PostgreSQL) so bucketed and boundary-table queries stay indexable instead of predicating on a database week/month function.
- Added two folded range indexes on `commerce_orders` (`tenant_uuid, placed_at` and `tenant_uuid, created_at`) and one on `commerce_refunds` (`tenant_uuid, completed_at`) so the reports' windowed order/refund scans stay indexable; promoted `CustomerAggregationRepository::KEY_EXPR` to `public` so the customers report reuses the exact same new/returning identity expression as the customers admin endpoint.
- Added `commerce.reports.low_stock_threshold` config (env `COMMERCE_REPORTS_LOW_STOCK_THRESHOLD`, default 2) as the stock report's default threshold, validated 0-100000 alongside any `?threshold=` override.
- Added tenant isolation (including the `''` sentinel tenant), `commerce:read` scope enforcement, and endpoint-specific empty-result contract coverage across all four report endpoints.
- Added shared `ProductStatus`/`ProductType` vocabularies (`draft|active|archived` / `physical|digital|external|grouped`) consumed by product create, update, list filtering, and bulk status, rejecting unknown values at the boundary instead of persisting them.
- Added a live-vs-history product read split (`ProductRepository::findLiveByUuid/findLiveBySlug` vs. `findIncludingDeletedByUuid/findIncludingDeletedBySlug`), retiring the ambiguous `findByUuid`/`findBySlug`, and `DELETE /commerce/admin/products/{uuid}` (soft delete): a tombstoned product 404s on every interactive admin/storefront/relationship/review-create path, keeps reserving its slug (a normal 422 on reuse, never a raw unique-constraint error), leaves variants/stock/media untouched, and refuses a silent cart-line drop with a controlled unavailable-product 422 instead.
- Added compositional guarded product/variant patch primitives (claim → live re-read → validate-full-patch → single write) shared by ordinary status/price PATCH and the new bulk endpoints, so a bulk write and a single-resource PATCH always serialize against the same row lock.
- Added three bulk admin endpoints — `POST /commerce/admin/products/bulk-status`, `/variants/bulk-price`, `/reviews/bulk` — capped at 100 items, rejecting duplicate/malformed input as one whole-request 422 before any write, processing the rest per-item with a closed `{applied, failed: [{uuid, reason}]}` outcome vocabulary.
- Added a folded `commerce_discounts.revision` column, a guarded `DELETE /commerce/admin/discounts/{uuid}` (409 with a "disable via status" hint once redeemed, row left intact) serialized against checkout redemption through the same claimed row, and a paginated/filtered (`status`/`q`) admin discount list.
- Added pagination and shared literal-substring `q` filters (escaping `%`/`_`/the escape character via a new `Support\LiteralLike` helper) to the admin products, tags, attributes, shipping zones, shipping classes, and tax rates lists, plus `status`/`type` filters on products; every retrofitted list carries a stable uuid tie-break and identical count/row predicates.
- Added new admin show endpoints for categories, tags, attributes (embedding values), shipping zones (embedding locations + methods), shipping methods, shipping classes, tax rates, discounts, reviews, and a new cross-order refunds list/show (`GET /commerce/admin/refunds`, `/{uuid}`, filtered by `status`/`order`/`from`/`to`).
- Added `PATCH /commerce/admin/tags/{uuid}` (name-only rename; slug stays immutable) and `GET /commerce/admin/orders/{uuid}/notes`, symmetric with the existing notes write.
- Added public storefront category browse (`GET /commerce/categories`, a strict `slug,name,description,position,image_url,children` allowlist tree) and `category`/`tag`/`attributes` filters on `GET /commerce/products` (exact-slug category/tag, `attribute-slug:value-slug` pairs with AND semantics, max 5), resolved via one batched tenant-scoped lookup per filter kind and correlated `EXISTS` semijoins — never a result-multiplying join — with a new `Support\JsonStringArrayContainsSql` helper giving exact (never substring) cross-driver attribute-value membership.
- Added public storefront reviews: `POST /commerce/products/{slug}/reviews` (always lands `pending`; caller-supplied identity is never trusted) and `GET .../reviews` (approved-only, paginated, field-allowlisted), both gated behind new `commerce.rate_limits.catalog`/`commerce.rate_limits.review_submit` config keys.
- Hardened `HttpDocumentationTest` to build a fresh `Router` from `routes.php` and walk every registered commerce route action instead of a hand-maintained controller list, failing explicitly (named `class::method`) on any unannotated action or unsupported handler shape.
- Added a pgsql-gated API-parity lane (`ApiParityPgsqlTest`) proving the storefront attribute-value filter's exact JSON containment on real PostgreSQL (`red` never matches `bred`), the discount delete-vs-checkout-redemption race in both orderings under true two-connection row-lock interleaving, the product soft-delete race (exactly one winner), and bulk-vs-single-write serialization against a real concurrent connection.
- Applied an explicit field allowlist to the storefront product projection (`GET /commerce/products` and `GET /commerce/products/{slug}`): products now expose only `uuid,slug,name,description,type,options,created_at` plus derived enrichments, and variants only `uuid,sku,option_values,price,compare_at_price,currency,position,status,shipping_class_uuid,shipping_class` — the previously spread internal columns (`tenant_uuid`, `status`, raw `metadata`, `rating_sum`/`rating_count`, `catalog_revision`, `tax_class`, numeric ids, `updated_at`/`deleted_at`) no longer leave the public surface.

