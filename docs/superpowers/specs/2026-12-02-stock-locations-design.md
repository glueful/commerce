# Stock Locations (Multi-Location Inventory) — Design

**Status:** revision 3 — builder-checked; review fixes (transaction boundaries, adoption
serialization, drift contract) applied; **approved by owner 2026-12-02** (with the §7.3
locking-read requirement)
**Repo scope:** commerce only. Additive; single-location installs must behave as today.
**Target release:** 1.15.0 (minor, additive schema + API)

## 1. Intent and why

PrimeTech eLog (an inventory + POS product being rebuilt from WordPress/WooCommerce/ATUM onto
Glueful) needs tenants that run **more than one stock-holding place**: several shops, a
warehouse plus shops, or warehouse-only businesses (wholesalers, distributors). Today Commerce
holds exactly one quantity per variant per tenant (`commerce_stock`, unique
`(tenant_uuid, variant_uuid)`), so a tenant cannot know or protect how much is in each place.

Locations belong **in Commerce**, not in the consuming app, because the oversell guard lives
here: `StockRepository::decrement()` is a single guarded `UPDATE … WHERE quantity >= ?`. If an
app kept per-location counts beside Commerce, Commerce would still only guard the tenant total
and a location could sell stock it does not have. Thallo storefronts with several branches
benefit from the same primitive.

## 2. Goals

1. A tenant can define stock locations (shop, warehouse, other) and pick one as default.
2. Stock is held and guarded **per location**: a sale/claim at a location fails if that location
   is short, even when the tenant total would cover it.
3. Stock can be **transferred** between locations atomically and idempotently (total unchanged).
4. Admin/walk-in (draft) orders claim stock from a chosen location; cancel / expiry / refund
   restock return it to the **same** location it came from.
5. Every movement records its location; movement history and the stock report can be filtered
   by location.
6. Existing tenants are migrated to a single default location holding their current stock,
   with no behavior change.

## 3. Non-goals (this release)

- Nested locations (zones, shelves, bins).
- Batch/lot numbers and expiry dates (FEFO). Planned later as an extra key on the level row.
- In-transit stock. Transfers are immediate; multi-step dispatch/receive documents are the
  app's job (eLog keeps the transfer document; it calls Commerce's transfer at receive time).
- Storefront allocation across locations. Storefront checkout claims from the default location.
- Per-location prices, per-location reorder points, cost price. (Reorder points live in eLog.)
- Marketplace seller per-location stock. Seller endpoints and the seller `stock.adjusted`
  webhook (`SellerWebhookPayloadProjector::stockAdjusted`) are unchanged and keep reporting
  the variant total; seller adjustments act on the default location.
- Idempotency for single-variant `stock.adjust` (unchanged from today).

## 4. Anti-goals (failure even if it "works")

- Any change in behavior or response shape for an install that never creates a second
  location. New response fields are additive only.
- Any production stock write that bypasses `StockRepository` (the single write chokepoint stays
  the only writer of both tables). Importers (eLog's WooCommerce/ATUM import included) must load
  opening stock through `InventoryService`, never by inserting `commerce_stock` rows.
- The tenant total drifting from the sum of its location levels without diagnostics reporting
  it — and, when it does drift, ever selling more than **either** the location level or the
  total allows.
- A refund/cancel/expiry restocking to a different location than the sale claimed from.
- A retried transfer moving stock twice.

## 5. Approaches considered

| | Approach | Trade-off | Verdict |
|---|---|---|---|
| A | Make `commerce_stock` one row per `(tenant, variant, location)`; every caller passes a location | Cleanest single source of truth, but every reader breaks (cart availability, catalog in-stock `LEFT JOIN` would duplicate products, product stock projections, stock report, `isTracked`/`quantity` `first()` lookups) and the race tests need rewriting | Rejected — blast radius |
| **B** | **Keep `commerce_stock` as the per-variant total; add `commerce_stock_levels` per location; `StockRepository` updates both in one transaction; callers that don't name a location use the default** | Existing readers/tests stay valid; per-location guard is exact. Cost: the total is a maintained sum (denormalized) | **Chosen by owner** |
| C | Locations in the consuming app | Commerce would only guard the total; locations can oversell | Rejected |

## 6. Data model

### 6.1 `commerce_stock_locations` (new, tenant-scoped)

| Column | Notes |
|---|---|
| `id` bigint PK auto, `uuid` string(12) unique | house style |
| `tenant_uuid` string(12) default `''` | sentinel tenant as elsewhere |
| `name` string(120) | |
| `code` string(32) | operator short code (e.g. `WH1`); unique `(tenant_uuid, code)` |
| `kind` string(16) | `store` \| `warehouse` \| `other` (informational; no behavior in Commerce) |
| `address` json nullable | free-form; Commerce does not interpret it |
| `status` string(16) | `active` \| `archived` |
| `default_marker` smallint nullable | `1` on the default location, `NULL` otherwise; unique `(tenant_uuid, default_marker)` — NULLs are distinct on SQLite/PG/MySQL, so this enforces **at most one default per tenant** portably (same NULL-distinct technique migration 022 uses for `order_number`) |
| `revision` int default 0 | affected-row-checked revision claim on every update (house rule) |
| `created_at`, `updated_at` | |

Rules:
- The default location cannot be archived.
- A location holding any non-zero level cannot be archived (checked at archive time under the
  location-row lock; receipts share-lock their destination row — see §7.6).
- Archived locations reject claims, adjustments, restocks and transfers **into** them; transfers
  **out of** them are allowed so any stock that lands there can be drained.
- Archive is reversible: `unarchive` returns it to `active`.
- Changing the default is one revision-guarded transaction: clear old marker, set new marker.

### 6.2 `commerce_stock_levels` (new, tenant-scoped)

| Column | Notes |
|---|---|
| `id`, `uuid` | house style |
| `tenant_uuid` string(12) default `''` | |
| `variant_uuid` string(12) | |
| `location_uuid` string(12) | |
| `quantity` bigint not null default 0 | never negative (guarded writes) |
| `created_at`, `updated_at` | |

Unique `(tenant_uuid, variant_uuid, location_uuid)`; index `(tenant_uuid, location_uuid)`.

`tracked` stays on `commerce_stock` (a property of the variant). Level rows exist only for
tracked variants and are created on first increment at a location.

**Invariant:** for every tracked variant, `commerce_stock.quantity = SUM(levels.quantity)`.

### 6.3 `commerce_stock_transfers` (new, tenant-scoped idempotency ledger)

| Column | Notes |
|---|---|
| `id`, `uuid` | the transfer's own id, returned to the caller |
| `tenant_uuid` | |
| `idempotency_key` string(64) | caller-supplied; unique `(tenant_uuid, idempotency_key)` |
| `request_hash` string(64) | sha256 of the canonicalized request (from, to, sorted lines) |
| `from_location_uuid`, `to_location_uuid` | |
| `lines` json | `[{variant_uuid, quantity}]` as applied |
| `reference` string(64) nullable | caller's document id (e.g. eLog transfer note), informational |
| `created_at` | |

Same key + same hash → replay: return the stored transfer, move nothing. Same key + different
hash → 409 conflict. The ledger row is inserted in the same transaction as the stock writes
(savepoint-guarded insert per §7.0; a unique violation means "already applied": roll back to the
savepoint and re-read the existing row with a **locking read**, which returns the latest
committed version — a plain re-read can miss it under MySQL REPEATABLE READ).

### 6.4 Changes to existing tables

- `commerce_stock_movements`: add `location_uuid` string(12) nullable. A transfer writes two
  movements per line (`transfer_out` at source, `transfer_in` at destination) with
  `reference_uuid` = the transfer's `uuid` (fits the existing string(12) column).
- `commerce_orders`: add `stock_location_uuid` string(12) nullable — the location a draft/admin
  order claims from. Storefront orders get the default location stamped at checkout.
- `commerce_order_lines`: add `stock_location_uuid` string(12) nullable — stamped at claim
  time for tracked lines; it is what restock paths read. Migration backfills existing lines
  (§9), so `NULL` afterwards only means an untracked line; restock paths still treat `NULL` as
  "default location" defensively.

## 7. Behavior

### 7.0 Transaction boundaries (applies to every stock write below)

`SavepointManager` only issues `SAVEPOINT`; it never starts a transaction. And only the
**outermost** `Connection::transaction()` owns the retry budget and can replay a whole operation
(on MySQL a deadlock rolls back the entire transaction, so an inner savepoint no longer exists to
retry from). Therefore every multi-statement stock write follows one rule:

- **No transaction open** (standalone call, e.g. a console adjustment): run the work in
  `db($context)->transaction(…)`. That call is the outermost boundary and owns deadlock /
  lock-contention retry.
- **Transaction already open** (checkout, finalize, refund, `InventoryService`): open a plain
  savepoint used **only** to undo this method's own partial work on a business outcome
  (location short, total short, duplicate insert). No retry at this level.
- **Never catch retryable failures** (deadlock, lock timeout, serialization failure) inside
  stock code. They propagate unchanged to the outermost transaction, which replays the entire
  operation (whole checkout / finalize / transfer), not just the stock step.
- **Never nest `Connection::transaction()` around a stock write.** The framework retries a
  retryable failure at every transaction frame, nested ones included, and a nested frame retries
  at the savepoint level: in the same transaction and the same (possibly stale) MySQL snapshot.
  For an app-raised retryable failure the savepoint survives, so the nested frame replays into
  the same failure, burns the retry budget it shares with the outermost frame (with production
  backoff sleeps, while holding locks), and the outermost frame can no longer replay the
  operation from a fresh transaction. Nested stock work goes through `StockWriteScope::run()`,
  whose savepoints never retry.
- Duplicate-key handling (level rows, default location, transfer ledger) = savepoint-guarded
  insert, on unique violation roll back to the savepoint and re-read with a locking read. Never
  `ensureRow`'s catch-and-re-read without a savepoint (unsafe inside a PostgreSQL transaction).

### 7.1 `StockRepository` (still the only production writer)

All quantity methods gain an optional trailing `?string $locationUuid = null` (appended,
source-compatible with every existing call site and test — the house convention). `null`
resolves to the tenant's default location.

**Stock contract:** every claim is bounded by **both** the location's level and the tenant
total; neither can go negative. Consistency between the two (total = sum of levels) is
**verified by diagnostics** (§10), not checked on each write — a full `SUM()` on the checkout
path is deliberately avoided. Consequently drift is not blanket-rejected: with total 10 and
levels summing to 5, selling 1 at a location holding ≥ 1 succeeds with no warning. A write is
refused (and a drift warning logged) only when the location check passes but the total check
then fails.

- `decrement(…, $locationUuid)`, under the §7.0 boundary rule:
  1. Ensure the variant has level rows (lazy adoption, §7.3).
  2. Guarded level update `quantity = quantity - ? WHERE … AND quantity >= ?`. 0 rows → undo
     (savepoint) and return `false` (location short). No warning: an ordinary business outcome.
  3. Existing guarded total update. 0 rows → undo (reverting step 2), return `false`, and log a
     drift warning (location had stock the total says the tenant lacks). Callers keep today's
     409/422 "insufficient stock" outcome rather than a 500.
- `increment` / `incrementChecked(…, $locationUuid)`: lazy adoption, create the level row if
  missing (§7.0 duplicate handling, or a driver upsert), guarded level `+=`, then total `+=`.
  Rejects an archived location (restock paths handle the fallback, §7.5).
- `quantity(…, $locationUuid = null)`: `null` keeps today's meaning (**tenant total** from
  `commerce_stock`) so every existing reader is unchanged; a location returns that level (0 if
  no row).
- New `levels(…, $variantUuid)` → per-location breakdown; batched variant per product list.
- `recordMovement(…, $locationUuid)`: stamps the resolved location.
- `captureStockChanged` (storefront `stock.changed`) fires only when the **total** changes, so
  transfers are storefront-silent.

### 7.2 Default location resolution

`StockLocationResolver::defaultFor(tenant)` returns the default location uuid, creating it
lazily (name "Main", code `MAIN`, kind `store`) if the tenant has none — insert relying on the
`(tenant_uuid, default_marker)` unique, duplicate handled per §7.0. Called from `ensureRow` and
from every claim that resolves `null`; receipts, `null`-location adjustments and adoption use
`freshDefaultFor`, the same lookup with a shared row lock (§7.3, §7.6). Nothing is memoized
(R5): every call reads the default afresh, since it can change at any time.

`ensureRow` creates the default-location level row (quantity 0) for a tracked variant in the
same transaction as the `commerce_stock` row, so variants created after this release never need
adoption.

### 7.3 Lazy adoption of un-levelled stock

A tracked `commerce_stock` row with **no** level rows at all (pre-migration rows on some path,
or rows written directly by a test fixture) is adopted on its next write. Adoption must be
serialized per tenant/variant, because two concurrent first writes could otherwise both see "no
levels", resolve **different** defaults (a default change in between), and each insert the full
opening balance at a different location — the `(tenant, variant, location)` unique would not
stop that.

Initialization protocol:

1. Cheap check (no lock): does the variant have any level row? Yes → skip adoption.
2. Otherwise lock the variant's `commerce_stock` row (`SELECT … FOR UPDATE` on PostgreSQL/MySQL;
   SQLite serializes writers already).
3. Under that lock, re-check for level rows with a **current (locking) read** — e.g.
   `SELECT … FOR SHARE`/`LOCK IN SHARE MODE` or `FOR UPDATE` on the level rows. On MySQL
   REPEATABLE READ, holding the total-row lock does not refresh the transaction's read
   snapshot, so a plain `SELECT` here could miss a level row another adopter just committed and
   insert a second opening balance. If one now exists → another writer adopted; skip.
4. Still none: insert one level row at the default with quantity = the locked total, then
   continue with the write. The default is the one the caller already resolved under the
   shared lock when the caller writes there (1.15.0, R20/L1: a `null`-location receipt or
   adjustment, a restock falling back to the default), so the opening balance and the write
   land at the same location by construction; otherwise adoption reads the default itself with
   the shared lock (fresh, not memoized). A `StockRepository::decrement()` with a `null`
   location resolves its location only after adoption, from the default adoption used.
5. (1.15.0, R24) Checkout, and finalize of a draft without a stock location, are the callers
   that read the default by a **plain** read before claiming: they stamp it on the order lines
   and pass it to the claim as an explicit location (`decrementAtDefault()`), and adoption then
   reads the default again with the shared lock. If the two differ, a `makeDefault` committed
   after the plain read, and the opening balance would land at the new default and the claim at
   the old one, which holds nothing (a spurious out-of-stock). So when adoption's default differs
   from the caller's plain-read default it throws a retryable `SerializationFailureException`
   before writing anything; the outermost transaction replays the whole checkout/finalize from a
   fresh transaction (§7.0). What holds per engine:
   - PostgreSQL READ COMMITTED: each statement reads fresh, so the window is only between the
     plain read and adoption's shared-lock read. A `makeDefault` committing inside it is caught
     and replayed; the replay's plain read sees the new default.
   - MySQL 5.7/8.0 REPEATABLE READ: the plain read answers from the transaction's snapshot, so
     the window is everything after the snapshot was taken (the first read of the checkout or
     finalize transaction). A `makeDefault` committed in it is caught and replayed; the replay
     is a new transaction with a new snapshot taken after that commit, so its plain read sees
     the new default.
   - On every engine the replay terminates: each replay that refuses again needs yet another
     `makeDefault` committed in its own window, and the outermost frame's `RetryBudget` caps the
     attempts (the framework default is 3 in all); the last `SerializationFailureException` then
     reaches the caller with nothing written.
   - (R7, narrowed by R25) Another adopter of the same legacy variant committing inside that
     window is caught too, as far as the engine lets the claim see it: when adoption's cheap
     check (step 1) found no level rows but its locking re-check (step 3) finds some, the claim
     reads the default with the shared lock (the same S(default) step 4 takes on this path,
     after the total row and the level range) and, only when it differs from the plain-read
     default, throws the same retryable failure before writing; the replay sees the levels at
     step 1 and claims at a freshly read default. At an unchanged default the claim goes on and
     claims from the level the other adopter created. On MySQL REPEATABLE READ step 1 reads the transaction's snapshot,
     which is no later than the plain default read, so every adoption committed after that read
     is caught. On PostgreSQL READ COMMITTED step 1 is a fresh statement: only an adoption
     committing after it (the claim then waits for it on the total row) is caught. If both a
     `makeDefault` and another session's adoption at the new default commit between the plain
     read and the claim's step 1, the claim sees an adopted variant and claims at the old
     default; when that holds nothing, the sale is refused as out of stock (residual, PostgreSQL
     only). A claim that merely waited behind a concurrent first sale of the same variant at an
     unchanged default is not replayed (R25). What still slips through needs two `makeDefault`s
     inside the window (the default moved, the other session adopted at the new one, and the
     default moved back to the plain-read one before the re-read): the claim then goes to the
     plain-read default, which holds nothing, and the sale is refused as out of stock (nothing
     is written). The stock now sits at the other location, so a retry refuses too, exactly as
     for any levelled variant whose stock is not at the default.
   - A variant whose levels step 1 already sees does not adopt, so nothing is checked: the claim
     is at the plain-read default, which on MySQL may be the snapshot's previous default (R6,
     §7.6).
   - Every other adopting write passes `null` (its location is the default adoption returns) or
     an explicit location it chose (the opening balance belongs at the default regardless), so it
     needs no check.

This takes the total-row lock **before** a level row, the reverse of §7.6's normal order. An
un-adopted variant has no level rows for another writer to hold, but adoption can still be part
of a deadlock: on InnoDB, two first adoptions whose level rows fall in the same index gap, and
the three-party gap-lock cycle with product creation and `makeDefault` (R8). §7.6 describes both
and how they are detected and replayed. All concurrent adopters serialize on the total row
and exactly one inserts.

A variant that **has** level rows but whose sum ≠ total is drift: not auto-corrected, reported
by diagnostics (§10), and bounded per the §7.1 stock contract.

Test fixtures that set `commerce_stock.quantity` directly **after** stock was seeded through
`StockRepository` (e.g. `DraftFinalizationTest::setStock()`) produce drift. Per §7.1 those paths
still return "insufficient" exactly as today; any fixture that needs location-correct stock is
updated to write through `StockRepository`/`InventoryService`. Such fixture changes are allowed;
production assertions must not change.

### 7.4 `InventoryService`

- `adjust(…, ?string $locationUuid = null)`: as today, at the given/default location. Return
  value (`quantity`) stays the **total**; the HTTP response adds `location_quantity`.
- New `transfer(context, string $from, string $to, list<{variant_uuid, quantity}> $lines,
  string $idempotencyKey, ?string $reference)`:
  - One transaction, all-or-nothing, ledger first (§6.3).
  - Lines are de-duplicated (same variant summed) and processed in ascending `variant_uuid`.
  - Per line: guarded level decrement at `from`, level increment at `to` (row created if
    missing); total untouched; two movements.
  - Rejects `from == to`, unknown/other-tenant locations, archived destination, untracked
    variants, non-positive quantities, empty lines. Any short line fails the whole transfer
    with a per-line availability report.
  - Dispatches `StockTransferred` after commit.

### 7.5 Orders

- **Draft/admin orders:** `stock_location_uuid` settable on draft create/update (validated:
  active, same tenant). `DraftFinalizationService::finalize` claims every tracked line from that
  location (default if null) and stamps it on each line. A short location fails finalize with
  the existing typed per-line stock conflict; `available` reports the **location** quantity.
- **Storefront checkout:** claims from the default location; stamps it on order + lines. Cart
  availability keeps reading the tenant total, so a cart can accept a quantity that only exists
  at a non-default location and checkout then fails with the existing insufficient-stock error.
  Accepted for this release (storefront multi-location is a non-goal); documented in
  `docs/woocommerce-migration-comparison.md`.
- **Restock paths** — `ExpiryService`, admin cancel release (`AdminOrderController`),
  `RefundService` restock: increment at the line's `stock_location_uuid` (default if null). If
  that location is archived, restock goes to the default location; the movement records the
  actual destination.
- Line processing order in checkout/finalize is **not** changed (preserves which line is
  reported first in `InsufficientStockException`).

### 7.6 Concurrency

- Lock order within one variant: level row(s) first, then the total row (sole exception:
  adoption, §7.3).
- Transfers sort lines by `variant_uuid`; checkout/finalize keep their existing order. Remaining
  multi-line deadlock windows (e.g. transfer [A,B] vs sale [B,A]) are accepted, not engineered
  away: per §7.0 the failure propagates to the outermost `Connection::transaction`, which rolls
  back and replays the **whole** operation within its retry budget.
- Archive vs. receipt is closed by a location-row lock (1.15.0, A9). A receipt at an explicit
  location (increment / incrementChecked, adjust with a positive delta, transfer-in, restock to a
  line's location) reads that location row with a **shared** lock (`FOR SHARE` on PostgreSQL,
  `LOCK IN SHARE MODE` on MySQL 5.7 and 8.x) when it checks the location is active, and holds it to
  commit. `archive` takes the row `FOR UPDATE` **before** its "holds no stock" check. So either
  the archive waits for an in-flight receipt and then sees its stock (archive refused, stock
  received), or the receipt waits for an in-flight archive and then reads the row archived
  (archived, receipt refused). Stock never lands on an archived location through these paths.
  Shared locks never block each other, so receipts at one location do not serialize. A receipt
  with no location (and a restock that falls back to the default, and a `null`-location
  adjustment of either sign) reads the **default** row with the same shared lock and checks it is
  active under it (R20): `makeDefault` needs that row `FOR UPDATE`, so it waits for the receipt,
  and the old default can only be archived after the default has moved, i.e. after the receipt
  committed, when archive's check sees its stock. The read is a current read, so under MySQL
  REPEATABLE READ a receipt never lands at a default replaced after its snapshot. Claims (sales,
  decrements, transfer-out) of an already-levelled variant take no location lock; one that adopts
  a legacy variant share-locks the default (step 5 below, §7.6). A `null`-location claim of a variant that
  already has levels resolves the default by a plain read: under MySQL REPEATABLE READ that can
  be the snapshot's previous default, a legitimate serialization of the sale before the default
  change, and claims at an archived location are allowed (R6). Checkout and a finalize without a
  draft location claim at the default they read by a plain read; for a variant that still needs
  adopting, a default moved since that read is replayed rather than split (§7.3 step 5, R24), and
  so is an adoption by another session that the claim's locking re-check finds at a default that
  has since moved (R7/R25; complete on MySQL, partial on PostgreSQL, see §7.3 step 5).
- Lock order: a receipt's location row (shared) before any level row, level row(s) before the
  total row. Adoption (§7.3) inverts both: it locks the total row `FOR UPDATE` first, then reads
  the variant's (empty) level range with a locking read, then share-locks the default row. A
  `null`-location receipt or adjustment has already share-locked the default before any stock row
  (R20), and its adoption reuses that lock and never resolves the default a second time; an
  explicit-location write, a claim that adopts, and a plain-default claim whose locking re-check
  finds another session's fresh adoption (R25) take the default's shared lock after the total
  row and the level range, in that order. So a transaction that waits for the default row can hold a stock row (the cycle cases
  below). Location lifecycle operations (`archive`, `unarchive`,
  `update`) lock one location row and never wait on a stock or level row afterwards; `makeDefault`
  locks the target and then the current default. A multi-statement transaction that already
  holds stock rows and then makes a receipt at another location (e.g. a multi-line refund
  restocking to two locations) can still form a cycle with a concurrent `makeDefault` and a
  receipt or adoption at the current default; on MySQL, whose row-lock queue is FIFO, a waiting
  `archive`/`makeDefault` can also make a later shared request wait. Product creation is in the
  same class (1.15.0, A29/R8): `ensureRow` share-locks the default and then inserts the new
  variant's quantity-0 level row. On InnoDB that insert can fall into the gap an adopter of a
  legacy variant locked with its locking read of its (empty) level range; that adopter's own
  shared request for the default then queues behind a waiting `makeDefault`, which waits for
  product creation's shared lock: a three-party cycle (product creation → adopter → `makeDefault`
  → product creation). Two first adoptions of different legacy variants whose (empty) level
  ranges fall in the same index gap can also deadlock: gap locks are compatible, so both locking
  range reads succeed, and then each one's level insert waits for the other's gap lock.
  A third three-party cycle (R25, InnoDB, FIFO queue): a claim of a legacy variant that holds the
  variant's total row and its level range (as X) asks for the default's shared lock for its
  locking re-check and queues behind a waiting `makeDefault`; that `makeDefault` waits for the
  shared lock of a `null`-location receipt, and the receipt waits for the claim's rows. It is
  detected by the database and replayed like the R8 cycle.
  PostgreSQL has no gap locks, so the two gap-lock cases are InnoDB only. Such deadlocks are detected
  by the database and retryable, and are replayed by the outermost transaction like the other
  accepted windows above. Diagnostics still report any non-zero level on an archived location.

### 7.7 Events

- `src/Events/StockAdjusted.php` is not dispatched today and stays that way (out of scope).
- New internal `StockTransferred` event (payload: transfer uuid, tenant, from, to, lines,
  reference), dispatched after commit like other Commerce domain events. Not a seller webhook.

## 8. Admin API

| Key (domain) | Method / path | Notes |
|---|---|---|
| `locations.index` (inventory) | GET `/locations` | filter `status`; house pagination |
| `locations.store` (inventory) | POST `/locations` | |
| `locations.show` (inventory) | GET `/locations/{uuid}` | includes total units held |
| `locations.update` (inventory) | PATCH `/locations/{uuid}` | revision-guarded |
| `locations.default` (inventory) | POST `/locations/{uuid}/default` | |
| `locations.archive` (inventory) | POST `/locations/{uuid}/archive` | refused if default or holds stock |
| `locations.unarchive` (inventory) | POST `/locations/{uuid}/unarchive` | |
| `stock.adjust` (inventory, existing) | POST `/stock/{variantUuid}/adjust` | + optional `location_uuid`; response + `location_quantity` |
| `stock.transfer` (inventory) | POST `/stock/transfers` | body `{from, to, idempotency_key, reference?, lines:[{variant_uuid, quantity}]}` |
| `stock.transfers.show` (inventory) | GET `/stock/transfers/{uuid}` | |
| `stock.movements` (inventory) | GET `/stock/movements` | read-only history; filters `variant_uuid`, `location_uuid`, `reason`, `from`/`to` dates; house pagination |
| `products.stock.index` (existing) | GET `/products/{uuid}/stock` | + additive `locations: [{location_uuid, quantity}]` per variant |
| `reports.stock` (reports, existing) | GET `/reports/stock` | + optional `location_uuid`: threshold applied to that location's level; variants with **no** level row at that location are excluded (a shop that never carried an item is not "low stock") |

`AdminMountProfile` restricted mounts use explicit allowlists, so new keys stay unmounted in
embedding hosts until added.

## 9. Migration `024_CreateStockLocations`

House style: `hasTable`/`hasColumn` guards, idempotent, working `down()`.

1. Create the three new tables; add the three nullable columns.
2. For each distinct `tenant_uuid` in `commerce_stock` (including `''`): create the default
   location (`MAIN`).
3. For each **tracked** `commerce_stock` row: insert a level row at that tenant's default with
   the same quantity.
4. Backfill `commerce_stock_movements.location_uuid` with the tenant default (exact: there was
   only one place).
5. Backfill `commerce_orders.stock_location_uuid` and `commerce_order_lines.stock_location_uuid`
   (lines joined through their order's tenant) with the tenant default — exact for the same
   reason, and it pins old orders so a later default change can't redirect their restocks.
   Set-based `UPDATE … FROM`/subquery per driver, not row-by-row.

Register the new tables in `DiagnosticsReport::commerceTables()`/`tenantTables()` (so tenancy
adoption, purge and the schema verifier cover them) and in `CommerceSchemaVerifier`'s manifest.

**Tenant adoption** (`TenantAdopter`): if the target tenant already has any stock location while
sentinel-tenant locations exist, adoption is refused with a clear message (consistent with the
adopter's existing refuse-on-mixed rule). Otherwise sentinel locations move like other rows.

## 10. Diagnostics

`commerce:diagnose` gains: tracked variants whose total ≠ sum of levels (with both numbers),
levels pointing at missing locations, non-zero levels on archived locations, tenants with stock
but no default location.

## 11. Testing (house bar)

- Existing suite passes; the only permitted test edits are fixtures that write
  `commerce_stock` directly and need location-correct stock (§7.3). No production assertion
  changes.
- Drift contract: total 10 / levels 5 → selling 1 succeeds silently; location covers but total
  short → refused with drift warning and the level update undone; location short → refused,
  no warning.
- Transaction boundaries: a standalone stock write opens its own transaction (partial failure
  leaves nothing behind); a stock write inside an outer transaction lets a simulated retryable
  failure propagate and the outer operation replays in full.
- Integration: default resolution + lazy creation race; `ensureRow` creates the default level
  row; lazy adoption; adjust/transfer/claim at
  named locations; transfer idempotency (replay, conflicting reuse); archive/unarchive rules and
  transfer-out of archived; restock returns to the claimed location; archived-location restock
  fallback; migration backfill on a populated DB (incl. order lines); tenancy scoping, purge and
  adoption refusal; movements endpoint filters; stock report location filter.
- Two-connection PostgreSQL race tests: concurrent claims at the same location never oversell;
  transfer racing a sale at the source location; two transfers in opposite directions complete
  (deadlock retry tolerated); concurrent transfer retries with the same key move stock once;
  **adoption race** — two connections make the first write to an un-levelled variant while a
  third changes the default location: exactly one level row is created and the sum equals the
  total.

## 12. Decided by owner

- Multi-location lives in Commerce (not the app).
- Approach B (total + per-location levels).
- Flat locations now; bins and batch/expiry later.
- In-transit belongs to the app's transfer documents; Commerce transfers are immediate.

## 13. Builder's calls (made in this doc, open to correction)

- Transaction boundaries: own transaction when standalone, savepoint when nested, retryable
  failures always propagate to the outermost boundary (§7.0).
- Drift contract: every claim bounded by location level and total; consistency checked by
  diagnostics, not per write; refuse + warn only when the location passes and the total fails
  (§7.1).
- Lazy adoption serialized on the total row; `ensureRow` seeds the default level row; test
  fixtures may be updated (§7.2, §7.3).
- Transfers are idempotent via a ledger table and caller key (§6.3).
- Backfill old orders/lines with the default location (§9 step 5).
- Archive is reversible; drain by transfer-out; no per-write location locks (§6.1, §7.6).
- Deadlocks between multi-line operations are left to the framework retry (§7.6).
- Read-only movement history endpoint included (eLog needs the inventory log ATUM had).
- Stock report location filter excludes variants never stocked there.
- Adoption refuses when both tenants have locations.
- `StockAdjusted` stays undispatched; seller webhook unchanged.
- Column sizes, the `MAIN` default, `kind` values, order-level location for drafts.

## 14. Left to the builder

Exact class names/factories in `CommerceServiceProvider`, DTO shapes, OpenAPI attributes,
error codes/messages, and test file layout — follow existing Commerce conventions.
