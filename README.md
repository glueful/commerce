# Glueful Commerce

Commerce for Glueful apps: catalog (products, variants, categories, tags,
attributes, media, add-ons, reviews), inventory, carts, discounts, pricing,
checkout, orders, refunds, digital delivery, shipping zones and tax tables,
customer aggregates, reports, and payment integration seams — plus an
optional multi-vendor marketplace (sellers, partitioned checkout, a
commission & settlement ledger, payouts, reserves and chargebacks, seller
API keys, and seller outbound webhooks) that is entirely inert until
switched on.

All money is integer minor units. Variant currency must match the store
currency. Every mutable row is guarded by affected-row-checked revision claims;
concurrency behavior is proven by two-connection race tests on PostgreSQL and
MySQL (5.7 and 8.0); see Running the Tests.

## Install

```bash
composer require glueful/commerce
php glueful extensions:enable commerce
php glueful migrate:run
```

Commerce requires `glueful/extension-contracts`. Implementations such as
Tenancy and Payvia bind those shared contracts when installed; Commerce consumes
only the contracts and keeps zero hard class references to those extensions.

## Decoupling Invariants

| Capability | Without extension | With extension |
| --- | --- | --- |
| Payments | `ManualPaymentCollector` returns retryable manual payment instructions. | A provider such as Payvia binds `PaymentCollector`; Commerce stores orders and starts payment through the contract. |
| Provider payouts & disputes | Marketplace payouts are recorded manually by an operator; no chargeback ingestion. | A provider such as Payvia (≥ 2.1.0) binds `PayoutCollector` and emits `ProviderChargebackEvent`; the payout saga executes provider transfers, reconciles their status, and posts provider-reported chargebacks/reversals to the ledger. |
| Tenancy | Every row uses the `''` sentinel tenant key. | Tenancy binds `CurrentTenantResolver` and `TenantTableRegistry`; Commerce fail-closes when no tenant is resolved. |
| Users | Guest checkout works through hashed bearer order tokens. | Authenticated order listing and customer detail enrichment use `UserProviderInterface`; guest lookups remain token-protected. |
| Media | Product media stores blob links; thumbnails absent. | `glueful/media` provides image processing for uploaded blobs. |
| Email | No transactional email is sent (master switch also defaults off). | With an email channel configured and `COMMERCE_EMAIL_ENABLED=true`, order lifecycle emails (placed/paid/fulfilled/refunded/note) are dispatched, including one-time digital-download deep links. |

Commerce never binds defaults under shared contract IDs. It resolves
`container()->has(Contract::class) ? get() : inline fallback`, matching Glueful's
soft-binding seam pattern.

Shipping and tax are contracts with delegating defaults: app-bound provider >
DB-backed (when zone/rate rows exist) > config fallback. Line-level tax is
available through the optional `LineTaxCalculator` contract; checkout dispatches
it automatically when the bound calculator implements it. Tax-inclusive prices use the optional
`InclusiveTaxCalculator` contract (see Tax-Inclusive Prices).

## Storefront API

Base path: `/commerce`. Public routes are rate-limited (config-driven).

The storefront routes, everything in this section plus `/commerce/account/*`, can be switched
off with `COMMERCE_STOREFRONT_ENABLED=false` (`commerce.storefront.enabled`, default `true`) for
an install that sells only through admin draft orders or serves its own storefront API. They are
then not registered, so requests get a `404`; the admin, marketplace and seller routes are
unaffected. It is a framework route switch, so the change takes effect even with a cached route
table (as does `COMMERCE_MARKETPLACE_ENABLED`). Order emails link customers to
`/commerce/downloads/{token}` for digital items, so keep the storefront on if you sell digital
products.

- `GET /products` — paginated; filters: `category` (slug), `tag` (slug),
  `attributes` (`attribute-slug:value-slug` pairs, AND, max 5)
- `GET /products/{slug}` — enriched: variants, media, categories, tags,
  attributes, add-ons, rating, grouped children / external payload.
  Field-allowlisted; internal columns never leave this surface. Variants
  include their `barcode`; a variant's cost never appears on any storefront
  response (catalog, cart, checkout or orders).
- `GET /categories` — public category tree (allowlisted fields only)
- `POST /products/{slug}/reviews` — public submit, always lands `pending`
- `GET /products/{slug}/reviews` — approved only, paginated
- `POST /cart`, `GET /cart`, `POST /cart/lines`, `PATCH|DELETE /cart/lines/{uuid}`,
  `POST|DELETE /cart/discount`
- `POST /checkout/quote`, `POST /checkout`
- `GET /orders/{number}`, `POST /orders/{number}/payment`
- `GET /orders` (authenticated), `GET /orders/{number}/downloads`,
  `POST /orders/{number}/downloads/{grantUuid}/url`
- `GET /downloads/{token}` — grant-validated, short-lived signed blob URL
- `GET|POST /account/addresses`, `PATCH|DELETE /account/addresses/{uuid}`
  (authenticated address book)

Cart endpoints use `X-Cart-Token`. Guest order endpoints use `X-Order-Token`.
Tokens are returned raw once, stored only as SHA-256 hashes, and are never
accepted from query strings.

## Admin API

Base path: `/commerce/admin`, authenticated with `commerce:read` or
`commerce:write` scopes. Lists are offset-paginated with stable ordering and
literal (escaped) substring filters.

- Products: list (`status`/`q`/`type` filters), show, create, update, soft
  delete (tombstone keeps its slug reserved), variants, grouped children.
  Variants carry an optional private `cost_price` and a public `barcode`
  (see Cost and Margin, Barcodes and Scan Lookup).
- Scan lookup: `GET /variants/lookup?code=` resolves a scanned barcode (or SKU)
  to variants ready for a draft order (see Barcodes and Scan Lookup)
- Bulk: `POST /products/bulk-status`, `POST /variants/bulk-price`,
  `POST /reviews/bulk` — cap 100, per-item outcomes `{applied, failed}`
- Catalog breadth: categories (tree + show + CRUD), tags (list/show/create/
  rename/delete), attributes (+values), product media (attach/reorder/update/
  detach), add-ons
- Reviews: list, show, create, approve, spam, delete
- Stock: adjust a variant (optionally at a `location_uuid`) and write a movement
  ledger row, with a validated `reason`, an optional `note` and, for `received`,
  an optional receipt `unit_cost` (see Stock Adjustment Reasons);
  `GET /stock/movements` history (variant/location/reason/date filters, plus
  `write_off=1`); each row carries the movement's `unit_cost` snapshot and `note`
- Stock locations: list, show, create, revision-guarded update, make default,
  archive/unarchive; every tenant gets a lazily created default location (`MAIN`)
  and legacy stock is adopted into it on first touch. The default, and a
  location that still holds stock, cannot be archived. Archived locations reject
  claims, adjustments, restocks and incoming transfers but can be drained by
  transferring stock out. An unknown or another tenant's location in a request
  body is a 422 on that field.
- Stock transfers: `POST /stock/transfers` moves lines between locations
  atomically, idempotent through `idempotency_key` (max 64 chars; 201 fresh,
  200 replay, 409 key reused with a different body, 422 with `shortages`);
  `GET /stock/transfers/{uuid}`
- Where locations apply: admin adjustments and draft orders take a location,
  and a refund, cancel or expiry restock returns stock to the location the line
  claimed from; storefront checkout claims from the default location and cart
  availability reads the tenant total. Restricted `AdminMountProfile` mounts do
  not expose the location keys until the host adds them to its allowlist.
- Upgrading to 1.15: run migration 024 with stock writers stopped (or before any
  pre-1.15 instance serves again). The backfill freezes per-location levels at
  the totals, and older code writes totals only: a restock by old code leaves
  stock that no location can sell, a sale by old code leaves drift warnings.
  `commerce:diagnose` reports any total/level drift. On replicated MySQL the
  backfill needs `binlog_format=ROW` (the MySQL 8 default). Shared row locks use
  `LOCK IN SHARE MODE` on MySQL (MySQL 5.7 and 8.x both accept it).
- Discounts: list, show, create, update, guarded delete (409 while redeemed)
- Orders: list, show, cancel, mark paid, fulfill, notes (add + list),
  invoice data. Admin order lines include the line's `unit_cost` snapshot.
- Refunds: issue per order (idempotency-key required), per-order list,
  cross-order list (`status`/`order`/`from`/`to`) and show
- Digital delivery: variant downloads CRUD, grant revoke,
  refund-access override
- Customers: list and show (aggregates over orders by user/email identity)
- Shipping: zones (+locations, +methods), classes; Tax: rate tables — full
  CRUD, consumed by the delegating shipping/tax providers
- Reports: `GET /reports/sales`, `/reports/products`, `/reports/customers`
  (day/week/month windows), `/reports/stock` (low/out-of-stock thresholds, optional `?location_uuid`).
  `/reports/products` rows include cost and gross margin (see Cost and Margin).

Every route action carries OpenAPI annotations; a CI test walks the full route
manifest and fails on any unannotated action.

## Marketplace (optional, off by default)

A two-level switch gates everything: the install master switch
(`COMMERCE_MARKETPLACE_ENABLED`, default `false`) and a per-workspace
activation guarded by a catalog adoption gate (no product may lack a seller).
While the master switch is off, the marketplace/seller route groups are never
registered and ordinary request paths execute **zero marketplace-table
queries** — behavior is byte-identical to a non-marketplace install.

- **Sellers & memberships** — seller lifecycle
  (`onboarding|active|suspended|closed`) with an audited, reasoned
  suspend/reactivate/close; memberships with a fixed role vocabulary
  (`seller_owner|seller_admin|seller_staff|seller_analyst`) and a last-owner
  anti-lockout guard; guarded catalog adoption/transfer (never a raw patch).
- **Partitioned checkout & seller orders** — one customer order fans out into
  immutable per-seller partitions with exactly reconciled money attribution
  (largest-remainder allocation; `Σ` per-seller = order total, hard-asserted
  in the checkout transaction), independent parent-derived fulfillment, and a
  payment-confirmation PII gate.
- **Commission & settlement ledger** — append-only per-account ledger with
  deterministic idempotency and per-account locks; immutable per-line
  commission snapshots (policy resolved product → seller → workspace →
  config); balances always derived by `SUM`, never stored.
- **Payouts, reserves, chargebacks, debt** — manual payouts with derived-
  balance overdraw refusal, or provider transfers through the contracts
  `PayoutCollector` port (reserve/execute/finalize saga, retry/reconcile
  sweeps, reversal handling); rolling reserves consumed reserve-first;
  provider-reported chargebacks (full auto-expand or operator line
  attribution) and their reversals; negative balances tracked as debt that
  freezes payouts.
- **Seller API keys** — seller-scoped machine credentials whose effective
  access is declared key scopes ∩ the subject's live role capabilities ∩ a
  dedicated grantable catalog, revalidated per request; grace-window
  rotation and whole-lineage revocation; key management is JWT-interactive
  only (a key can never mint or manage keys).
- **Seller outbound webhooks** — a transactional per-seller outbox written
  inside the same transaction as the business change (no
  committed-state-without-event window), payloads allow-list projected per
  seller; encrypted-at-rest AAD-bound signing secrets returned exactly once;
  strict SSRF-safe delivery (framework `SafeOutboundTargetResolver`, one
  resolve + IP pin, HTTPS only); crash-safe claim leases with token-checked
  finalization; retries with backoff, dead-letter, seller replay, and
  per-endpoint auto-disable; suspend pauses delivery with the remaining
  delay frozen, close cancels.

Surfaces: sellers operate under `/commerce/seller/{sellerUuid}/...` (catalog,
inventory, orders + fulfillment, financial reports, balance, reserves, payout
readiness, API keys, webhooks — capability-gated per role; a suspended
seller's members keep a minimum read/fulfill surface); platform operators
under `/commerce/admin/marketplace/...` (sellers, memberships, adoption and
transfer, commission and reserve policy, chargebacks, manual holds, payouts,
debt forgiveness). Marketplace tables are tenancy-adopted and
`commerce:diagnose`-covered exactly like the core tables.

**Seller costs.** A seller may enter a `cost_price` and `barcode` when creating
a variant, and change or clear them through
`PATCH /commerce/seller/{sellerUuid}/variants/{variantUuid}`, which accepts only
those two keys (any other key is a 422 naming it). Entering a cost is optional;
a variant without one counts as unknown cost in reports, never as zero. The
platform operator can read every cost a seller enters (admin reads are not
filtered by seller); a seller sees only the costs of their own variants. When a
product moves to a new owner (adoption or transfer), every variant's
`cost_price` is cleared so the new owner never sees the previous owner's cost;
the barcode is kept, and past order lines keep their own cost snapshots.

Requires `glueful/framework` ≥ 1.96.0 (its query-builder row locks and `RowLock` from 1.95, and route switches from 1.96). Provider payouts and dispute ingestion
additionally need a `PayoutCollector` implementation (e.g. `glueful/payvia`
≥ 2.1.0); without one, payouts stay manual.

## Configuration

```php
return [
    'currency' => env('COMMERCE_CURRENCY', 'USD'),

    // Config fallbacks — used only until DB zone/rate rows exist or an app
    // binds its own providers.
    'tax' => [
        'flat_rate_bps' => (int) env('COMMERCE_TAX_BPS', 0),
        // Prices include tax (see Tax-Inclusive Prices).
        'prices_include_tax' => (bool) env('COMMERCE_TAX_PRICES_INCLUDE_TAX', false),
    ],
    'shipping' => [
        'methods' => [
            ['id' => 'standard', 'label' => 'Standard shipping', 'amount' => 500, 'free_over' => 5000],
        ],
    ],

    'cart' => ['ttl_days' => (int) env('COMMERCE_CART_TTL_DAYS', 30)],

    // Route switch: off removes the storefront routes (see Storefront API).
    'storefront' => ['enabled' => (bool) env('COMMERCE_STOREFRONT_ENABLED', true)],

    'rate_limits' => [
        'cart' => [(int) env('COMMERCE_CART_RATE_LIMIT', 60), 60],
        'checkout' => [(int) env('COMMERCE_CHECKOUT_RATE_LIMIT', 30), 60],
        'orders' => [(int) env('COMMERCE_ORDER_RATE_LIMIT', 60), 60],
        'downloads' => [(int) env('COMMERCE_DOWNLOADS_RATE_LIMIT', 60), 60],
        'catalog' => [(int) env('COMMERCE_CATALOG_RATE_LIMIT', 120), 60],
        'review_submit' => [(int) env('COMMERCE_REVIEW_SUBMIT_RATE_LIMIT', 5), 60],
    ],

    // Digital-delivery signed URLs.
    'downloads' => ['url_ttl' => (int) env('COMMERCE_DOWNLOADS_URL_TTL', 300)],

    'orders' => [
        'expiry_minutes' => (int) env('COMMERCE_ORDER_EXPIRY_MINUTES', 60),
        'number_format' => env('COMMERCE_ORDER_NUMBER_FORMAT', 'ORD-{seq}'),
    ],

    'tenancy' => ['enabled' => (bool) env('COMMERCE_TENANCY_ENABLED', false)],

    // Null-tolerant: invoice-data serializes each key as null, never omitted.
    'seller' => [
        'name' => env('COMMERCE_SELLER_NAME'),
        'address' => env('COMMERCE_SELLER_ADDRESS'),
        'tax_id' => env('COMMERCE_SELLER_TAX_ID'),
    ],

    'email' => [
        // Master switch: OFF by default, even when an email channel is active.
        'enabled' => (bool) env('COMMERCE_EMAIL_ENABLED', false),
        'templates' => [
            'order_placed' => true,
            'order_paid' => true,
            'order_fulfilled' => true,
            'order_refunded' => true,
            'order_note' => true,
        ],
    ],

    // App-defined manual stock-adjustment reasons; see Stock Adjustment Reasons.
    'stock' => ['adjustment_reasons' => []],

    'reports' => [
        // Low-stock report threshold (0..100000); per-request ?threshold= override.
        'low_stock_threshold' => (int) env('COMMERCE_REPORTS_LOW_STOCK_THRESHOLD', 2),
    ],
];
```

Marketplace tuning lives under `marketplace.*` (see `config/commerce.php` for
the full annotated set): the master switch (`COMMERCE_MARKETPLACE_ENABLED`),
workspace-default commission (`COMMERCE_COMMISSION_KIND|BPS|FIXED`), reserve
release sweep batching, API-key denial-audit retention
(`COMMERCE_API_KEYS_AUTH_DENIED_RETENTION_DAYS`, default 90), and the webhook
delivery envelope (`COMMERCE_WEBHOOKS_*`: retry budget and backoff, per-attempt
timeout, claim lease — validated strictly greater than the timeout — response
cap, consecutive-failure disable threshold, secret rotation overlap, retention,
sweep batching). All defaults are operational tuning only; no marketplace
behavior turns on without the master switch.

## Tax-Inclusive Prices

In much of the world, shelf prices include VAT or GST: a price of 12.00 means the customer pays
12.00, of which 2.00 is 20% VAT. Set `COMMERCE_TAX_PRICES_INCLUDE_TAX=true`
(`commerce.tax.prices_include_tax`, default `false`) and Commerce treats every price it is given
as gross: variant prices, fixed-amount discounts and shipping rates. Tax is then extracted from
what the customer pays instead of being added to it.

| 20% VAT, a 12.00 item, 6.00 shipping | `tax_total` | `grand_total` |
|---|---|---|
| Off (default): tax added on top | 3.60 | 21.60 |
| On: tax contained in the prices | 3.00 | 18.00 |

- **Every pricing path follows it**: storefront checkout quote and placement, admin draft
  re-pricing and draft finalization. A basket has one price in a shop.
- **Per business.** It is read through `CommerceSettings`, so a host that binds a
  `CommerceSettingsOverride` can set it per business at runtime. A draft takes the mode in force
  when it is finalized.
- **Frozen on the order.** `commerce_orders.prices_include_tax` records the mode the order's
  totals were computed in, and the admin and storefront order responses, invoice data
  (`order.prices_include_tax`) and payment-link views expose it. When it is `true`, `tax_total`
  is already inside `grand_total`: show "includes VAT 3.00", not a tax line to add. Orders placed
  before the setting existed read as `false`. Sales reports need no change: `grand_total −
  tax_total` is revenue net of tax in both modes.
- **Rounding.** The tax contained in a gross amount is `gross × rate / (1 + rate)`, rounded half
  up like the exclusive rounding. The database rates calculator extracts per line (and from
  shipping when a `shipping_taxable` rate matches), so the per-line `tax_amount` and its
  breakdown keep their meaning; the flat-rate fallback extracts once from the total.
- **Marketplace.** A seller's `attributed_total` does not add the tax again (the split still sums
  to `grand_total`); `allocated_tax` is the seller's share of the contained tax. Commission is
  taken on the line's price after discount and **net of the tax it contains**, so the platform
  never takes commission on tax the seller must remit.

**Custom tax calculators.** Extraction needs the calculator's rate, so it lives in the
calculator: implement the optional `Contracts\InclusiveTaxCalculator` (`quoteInclusive()` and
`quoteDetailedInclusive()`, the same shapes as `quote()` and `quoteDetailed()` but on gross
amounts). The built-in calculators implement it. With the setting on and a bound calculator that
does not, pricing fails closed with `Tax\TaxConfigurationException` rather than adding tax to a
gross price, and `commerce:diagnose` reports `tax.status: misconfigured`.

## Manual Draft Discounts

At a counter or on the phone, an operator can take money off an admin draft order on the spot,
with no discount code: "10% off this one", "call it 50". Each discount records who gave it and
why.

- **Line discount** (one per draft line): send `manual_discount` on
  `POST /orders/drafts/{uuid}/lines` or `PATCH /orders/drafts/{uuid}/lines/{lineUuid}`.
- **Order discount** (one per draft): send `manual_discount` on `PATCH /orders/drafts/{uuid}`.
- Shape: `{"type": "amount" | "percentage", "value": int, "reason": "..."}`. An `amount` is minor
  units (gross when prices include tax), a `percentage` is basis points (1 to 10000), and the
  reason is required (1 to 255 characters). Sending it again replaces it; `null` removes it. The
  actor is the authenticated admin, never a body field. A malformed discount is a 422 on
  `manual_discount.type`, `.value` or `.reason`.

**Stacking, in a fixed order.** Line discounts come first, each clamped to its line. A discount
code then applies to what the lines have left. The order discount applies last, to what remains,
so it is the operator's final word. Nothing goes below zero, and shipping is never reduced by a
manual discount. The amounts are spread over the lines by largest remainder, so each line's
`discount_amount` (its own discount plus its share of the code and order discount) is exact and
tax is computed on what each line actually costs, in both tax modes.

**Kept, recomputed, frozen.** A line discount stays through a quantity change or `recalculate`:
a percentage follows the new price and an amount is clamped again. Removing a line removes its
discount. Finalize applies the stored discounts to the authoritative prices and freezes each
line's `discount_amount` with the order's `discount_total`; the discounts themselves stay on the
order as the record of who gave what.

**Audit.** Every set, replace and removal writes an internal `commerce_order_events` row,
`draft_discount_set` or `draft_discount_cleared`, with the scope (`order` or the line uuid), the
discount, the amount it took at that moment and the actor. The rows stay on the finalized order's
trail.

**Wire.** Admin order, draft and finalize responses carry `manual_discount`
(`{type, value, reason, actor_uuid, at}` or `null`) on the order and on each line, plus each
line's `discount_amount`. Invoice data lines carry `discount_minor`. The storefront wire carries
none of it: the reason and actor are internal.

**Who and how much.** Giving a manual discount needs the same `orders` `manage` authority as any
other draft edit. To limit it, set `COMMERCE_ORDER_DRAFT_MANUAL_DISCOUNT_MAX_BPS`
(`commerce.orders.draft_manual_discount_max_bps`, default `10000`, meaning no cap): the most that
line and order discounts together may take, in basis points of the draft's merchandise. A request
that sets a discount above it is a 422 on `manual_discount`, and finalize refuses a draft that is
over it (for example after the cap was lowered). `0` turns manual discounts off.

## Cost and Margin

A variant may carry a `cost_price`: integer minor units in the variant's
currency, `>= 0`; `null` (or never setting it) means unknown, which is never
treated as zero. Admins set it on variant create and `PATCH`, where an explicit
`null` clears it and an omitted key keeps it; sellers set it on their own
variants (see Marketplace). Bulk price updates leave it alone.

Cost is frozen as facts, never recomputed:

- **Order lines** get a `unit_cost` snapshot of the variant's cost when the
  order is placed, or when an admin draft is finalized (a draft line carries an
  advisory value until then, replaced at finalize). After that, cost edits,
  refunds and restocks never change it. It is the variant's cost only, not
  add-ons. It appears on admin order lines only: never on storefront responses,
  seller webhook payloads, or the lines handed to a `ShippingRateProvider`.
- **Stock movements** get a `unit_cost` too. `order`, `release` and
  `refund_restock` movements carry their order line's snapshot; a transfer reads
  each variant's cost once and both movements of the pair carry it; a manual
  adjustment carries the variant's current cost, except a `received` adjustment
  with an explicit receipt `unit_cost`, which is stored on the movement and
  never changes the variant's `cost_price` (how receipts move the standing cost
  is the app's valuation method).

`GET /commerce/admin/reports/products` rows (one per variant) add:

| Key | Meaning |
| --- | --- |
| `cost_minor` | Known cost of units sold in the window minus known cost of units refunded in it; `null` when no unit in the row has a known cost |
| `sold_quantity_without_cost` | Units sold in the window whose line has no cost snapshot |
| `refunded_quantity_without_cost` | Units refunded in the window whose line has no cost snapshot |
| `gross_margin_minor` | `revenue_minor − attributed_refunded_minor − cost_minor`; `null` whenever either unknown count is above 0 |

Refunds reverse cost in the refund's window, the same window their amount lands
in. The two unknown counts are reported separately and never netted: an
unknown-cost sale of 3 and an unknown-cost refund of 3 report 3 and 3, and no
margin. Orders and movements written before migration 025 have unknown cost
(no backfill).

## Stock Adjustment Reasons

Manual adjustments (the admin and seller adjust endpoints and
`commerce:stock:adjust`) accept only these reasons, each bound to a direction:

| Reason | Direction | Write-off |
| --- | --- | --- |
| `adjustment` (default for the endpoints), `manual` (default for the CLI), `count_correction` | either | |
| `received` (may carry a receipt `unit_cost`), `found` | increase | |
| `returned_to_supplier` | decrease | |
| `damaged`, `expired`, `spoiled`, `lost`, `theft`, `internal_use` | decrease | yes |

`order`, `release`, `refund_restock`, `transfer_in` and `transfer_out` are
system reasons, written only by Commerce itself. An unknown or system reason is
a 422 on `reason`; a direction-bound reason with a delta of the wrong sign is a
422 on `delta` (`either` reasons still accept a delta of 0); `unit_cost` is
accepted only with `received` and must be `>= 0`, else a 422 on `unit_cost`.
`note` is optional free text, trimmed (blank becomes `null`), at most 255
characters after trimming. A refused adjustment writes nothing. The seller `stock.adjusted`
webhook keeps its shape (no note, no cost).

Apps add their own reasons under `commerce.stock.adjustment_reasons`:

```php
'stock' => [
    'adjustment_reasons' => [
        'sample' => ['direction' => 'decrease', 'write_off' => true],
        'recount' => ['direction' => 'either'],
    ],
],
```

A name is `[a-z0-9_]`, at most 24 characters, and may not reuse a system or
built-in reason. `direction` is required (`increase`, `decrease` or `either`);
`write_off` is optional, defaults to `false`, and is allowed only with
`decrease`. An invalid entry fails boot outside production with an error naming
the key (`commerce.stock.adjustment_reasons.<name>`). In production boot only
logs it, and every manual adjustment (admin, seller and CLI) is then refused
and writes nothing until the config is fixed: the endpoints answer 500 (the
message is logged, not shown), and the CLI prints the message and exits with a
failure. `GET /stock/movements` keeps working; only its `write_off=1` filter
fails closed.

`GET /commerce/admin/stock/movements?write_off=1` returns only write-off
reasons (built-in plus configured `write_off: true`), combined with the other
filters.

## Barcodes and Scan Lookup

A variant may carry one `barcode`: trimmed, 1–64 printable ASCII characters
with no spaces; an empty string clears it. There is no GTIN check digit, so
in-store and internal codes work. Barcodes are not unique: on a marketplace two
sellers can sell the same item under the same GTIN. The barcode is public and
appears on storefront variant reads.

`GET /commerce/admin/variants/lookup?code=` (the same permission as the admin
product list) matches `code` (trimmed, at most 64 characters) exactly and
case-sensitively against barcodes in the tenant, then, only when no barcode
matches, against SKUs. It returns
`{matched_on: "barcode" | "sku" | null, items: [...]}`; a miss is a 200 with no
items, and several matches come back for the till to choose (at most 50, oldest
first). Each item
carries `variant_uuid`, `product_uuid`, `product_name`, `product_status`, `sku`,
`barcode`, `price`, `currency`, `status`, `quantity` (`null` for untracked
stock), `admin_draft_eligible` and `admin_draft_ineligible_reason`
(`digital | marketplace | unavailable`), and never cost. Variants of deleted
products are not matched. Archived products and inactive variants are returned
but ineligible (`unavailable`), so a scan says "archived" rather than "unknown
code".

Admin draft orders apply the same rule everywhere: an archived product, or a
variant whose status is not `active`, is `unavailable` on the admin product
list, in the lookup, when adding or updating a draft line (422), and at
finalize (a 409 per-line conflict). Draft-status products stay eligible.
The storefront cart and checkout apply it too: adding such a variant, or
changing its quantity, is a 422 on `variant_uuid`, and a line whose product was
archived (or whose variant was deactivated) after it was added is a 422 on
`lines.{n}` at cart view, quote and checkout — the same "no longer available"
answer a deleted product gets.

## Digital Delivery

Variants carry downloadable files (private blobs). Grants are issued
transactionally when an order is paid: snapshot-derived, idempotent per
`(order, download)`, token-hashed. Access flows through
`GET /commerce/downloads/{token}` (grant checks + short-lived signed blob URL);
a `BlobAccessPolicy` contributor backstops direct blob access. Refunded orders
lose access unless an admin sets a per-grant override. `commerce:downloads:backfill`
heals grants for orders paid before a download was attached.

## Tenancy Adoption

Single-store installs use `tenant_uuid = ''`. If enabling tenancy after data
exists, adopt sentinel rows into one tenant before serving tenant-scoped traffic:

```bash
php glueful commerce:tenancy:adopt --tenant=<tenant-uuid>
```

The command runs in one transaction, refuses mixed tenant data, and rekeys all
commerce tenant-owned tables including sequences. `commerce:diagnose` does not
print sentinel row counts; `DiagnosticsReport::build()` returns them under
`tenancy.sentinel_rows` for hosts that want to check for orphaned rows.

Stock locations are per tenant, so adoption also refuses when both the sentinel
store and the target tenant already have stock locations, archived ones
included: archived rows still carry movement history and uuids that cannot be
merged. Nothing moves when it refuses.

## Maintenance Commands

- `commerce:orders:expire`
- `commerce:carts:prune`
- `commerce:stock:adjust <variant-uuid> <delta> [--reason=manual] [--note=] [--unit-cost=]`
  — same reason rules as the endpoints; `delta` must be a whole number, and a
  negative one needs `--` before it (`commerce:stock:adjust <uuid> --reason=damaged -- -2`)
- `commerce:downloads:backfill`
- `commerce:customers:link-guests`
- `commerce:tenancy:adopt`
- `commerce:diagnose [--strict]` — prints contract bindings and whether tenancy is enabled, then its findings: variants with no stock row, and stock-location integrity findings (total/level drift, levels at missing locations, stock at archived locations, tenants with stock but no default); exits 0 by default even with findings, and `--strict` exits 1 on any finding (for cron or CI gates)

Marketplace (host-cron; all no-ops while the master switch is off):

- `commerce:marketplace:reconcile` — read-only ledger coherence scan (missing/duplicate/mismatched postings)
- `commerce:marketplace:payouts:retry-sweep` / `commerce:marketplace:payouts:reconcile-sweep`
- `commerce:marketplace:payouts:run-batch`
- `commerce:marketplace:payout-accounts:sync` — provider destination readiness
- `commerce:marketplace:reserves:release-sweep` — release matured rolling reserves
- `commerce:marketplace:webhooks:sweep` — reclaim expired delivery leases, re-enqueue due rows
- `commerce:marketplace:webhooks:purge` — retention purge of terminal delivery history
- `commerce:marketplace:api-keys:purge-denials` — denial-audit retention

## Running the Tests

```bash
vendor/bin/phpunit                                   # SQLite (in-memory)
COMMERCE_TEST_DB_DRIVER=pgsql vendor/bin/phpunit     # PostgreSQL lane
COMMERCE_TEST_DB_DRIVER=mysql vendor/bin/phpunit     # MySQL lane
```

The server lanes run the whole suite plus the server-only tests (the
stock-location race tests spawn child PHP processes that hold row locks).
They need an empty database that the tests may migrate and write to; each
fixture lives under its own tenant. Run one suite at a time against a given
database.

| Lane | Variables (default) |
| --- | --- |
| `pgsql` | `DB_PGSQL_HOST` (127.0.0.1), `DB_PGSQL_PORT` (5432), `DB_PGSQL_DATABASE` (glueful_test), `DB_PGSQL_USERNAME` (postgres), `DB_PGSQL_PASSWORD` (empty), `DB_PGSQL_SCHEMA` (public) |
| `mysql` | `DB_MYSQL_HOST` (127.0.0.1), `DB_MYSQL_PORT` (3306), `DB_MYSQL_DATABASE` (glueful_test), `DB_MYSQL_USERNAME` (root), `DB_MYSQL_PASSWORD` (empty) |

The MySQL lane expects InnoDB at REPEATABLE READ (the default) and supports
MySQL 5.7 and 8.0, for example:

```bash
COMMERCE_TEST_DB_DRIVER=mysql DB_MYSQL_PORT=3307 DB_MYSQL_PASSWORD=secret \
  vendor/bin/phpunit tests/Integration/Inventory/StockLocationRaceTest.php
```

## Migrating from WooCommerce

`docs/woocommerce-migration-comparison.md` tracks feature-by-feature coverage.
Commerce matches Woo's merchant-observable semantics where migrated stores
depend on them (zone first-match ordering, tax rate priority, low-stock
defaults) without adopting Woo's architecture; subscriptions, memberships, and
bundles are deliberate non-goals.
