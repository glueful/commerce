# Cost Price, Barcodes and Write-off Reasons — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give variants a private cost price and a public barcode, freeze cost onto order lines and stock movements, validate manual stock-adjustment reasons (with write-offs and notes), add a scan lookup for walk-in sales, and report cost and gross margin — without cost ever reaching a shopper.

**Architecture:** Migration 025 adds nullable columns only. Cost is resolved once in `PurchasableLineResolver` (shared by cart checkout and draft finalization) and written as an immutable `unit_cost` beside `unit_price`. `StockRepository::recordMovement()`, the single movement writer, snapshots cost and stores the note. One resolver, `StockReasons`, owns the manual/system/write-off reason sets (built-in plus config) and is enforced in `InventoryService::adjustAt()`, the one path behind the admin, seller and CLI adjustments. Shopper-facing responses stay on closed allowlists.

**Tech Stack:** PHP 8.3, Glueful framework ^1.95.0 (query builder, `RowLock`, schema builder alter-index), PHPUnit 10.5, SQLite (default lane), MySQL and PostgreSQL (`COMMERCE_TEST_DB_DRIVER` lanes).

**Spec:** `docs/superpowers/specs/2026-12-03-cost-barcode-write-off-design.md` (approved 2026-12-03). Section refs (§n) point into it — read it before starting. Owner decisions are in its §10.

**Approved with this plan (2026-12-03):** P1 + P2 ship first as 1.16.1. The seller variant PATCH (T3) accepts only `cost_price` / `barcode` and re-checks ownership under the product lock, with a reassignment race test. Invalid production config fails closed, with production-mode tests on all three adjustment entry points (T6/T8). The scan lookup omits cost (T10). Movement cost comes from the line snapshot for order/release/refund movements and from one per-variant snapshot per transfer (T7, spec §5.3). P2c protects identity fields but keeps supported relationship edits (P2c).

## Global Constraints

- **Additive.** An install that sets no cost, no barcode and no non-default reason keeps today's behavior. The only response-shape changes are the additive keys in spec §7, the prerequisite fixes P1/P2 (which remove leaked keys), and the reason validation in spec §5.5.
- **Unknown cost is `NULL`, never `0`.** No code path coalesces a missing cost to zero, in storage, projections or reports.
- **Snapshots are immutable.** `commerce_order_lines.unit_cost` and `commerce_stock_movements.unit_cost` are written once; refunds, restocks and later cost edits never rewrite them.
- **Cost never reaches a shopper.** Every storefront response stays on an explicit allowlist; `cost_price` and `unit_cost` are on none of them. Admin reads (whole rows) and seller reads (own variants only) do show cost (spec §5.1, decision 1).
- **`StockRepository` stays the only movement writer.** New movement fields go through `recordMovement()` / `restock()`.
- **Published-migration posture.** Migrations 001–024 are immutable; all schema goes in 025.
- **New method parameters are appended and optional**, so existing call sites and tests stay source-compatible.
- **Provider code** uses `use` imports and short class names, not inline FQCNs.
- **Workflow:** work on `dev`; commit only at the review checkpoints below, and only when the owner says so; never push. Explicit `git add` paths (never `CLAUDE.md`). No attribution trailers.
- **Release:** P1 + P2 are fixes to published behavior and can ship alone as **1.16.1** (recommended; P2 is a tenant-isolation bug). Tasks 1–13 ship as **1.17.0**.

## Dependency graph

```
P1 (cart allowlist, done) ─────────────────────────────┐
P2a variant patch allowlist ──┐                        │
P2b product patch allowlist   ├─ P2c raw-body sweep    │
                              │                        │
   ══ Checkpoint A (1.16.1) ══╪════════════════════════╪═══════════
                              ▼                        │
T1 migration 025 ──► T2 variant cost/barcode writes ──► T3 seller variant PATCH
        │                 │        └──► T4 read exposure + catalog leak tests
        │                 │        └──► T10 scan lookup
        │                 ▼                            ▼
        └──────────► T5 order-line cost snapshot ◄─────┘ (needs P1)
                          │
T6 StockReasons + config  │
        │                 ▼
        └──────────► T7 movement cost + note ──► T8 adjust entry points (admin/seller/CLI)
                                            └──► T9 movements endpoint
                          T5 ──► T11 product sales report
   ══ Checkpoint B after T4 · C after T9 · D after T11 ══
T12 docs + CHANGELOG ──► T13 three-lane verification ══ Checkpoint E (1.17.0) ══
```

T6 has no schema dependency and can run in parallel with T1–T5. T10 and T11 are independent of each other.

## Review checkpoints

Each checkpoint: full SQLite suite green, `composer run phpcs`, PHPStan with a cleared cache (`vendor/bin/phpstan clear-result-cache && vendor/bin/phpstan analyse --memory-limit=1G`), an independent code review of the diff since the last checkpoint against the listed focus, then a commit batch **when the owner approves**.

| Checkpoint | After | Review focus |
| --- | --- | --- |
| **A** | P1, P2 | No storefront/seller/admin write accepts identity columns (`tenant_uuid`, `uuid`, `id`, `product_uuid`, `seller_uuid`); every raw-body update path has an allowlist and a tenant-isolation test. Candidate 1.16.1. |
| **B** | T1–T4 | Migration up/down/idempotence on SQLite; `cost_price` validation (`>= 0`, null clears, omitted keeps); barcode normalisation; storefront never returns `cost_price`; seller PATCH accepts only `cost_price`/`barcode`, re-checks ownership after the product lock, and the reassignment race test fails if the check moves before it. |
| **C** | T5–T9 | Line and movement snapshots written once and never rewritten; draft advisory cost replaced at finalize; order/release/refund movements equal their line's cost; one snapshot per transferred variant; system reasons unclaimable; direction rules; `received`+`unit_cost` never touches `cost_price`; invalid config fails closed in production on all three entry points. |
| **D** | T10–T11 | Lookup tenant isolation and eligibility flags; report formula `revenue − attributed_refunded − cost`; unknown sale/refund quantities never netted; out-of-window refunds. |
| **E** | T12–T13 | Docs match behavior; three lanes green; migration applies and reverts on all three engines. |

## Review Focus (cases that must have a test)

1. A variant PATCH carrying `tenant_uuid` / `product_uuid` → the row's tenant and product are unchanged (P2a).
2. A seller product PATCH carrying `tenant_uuid` → unchanged, and the product is still listed for that seller (P2b).
3. A cost edit after checkout → the order line's `unit_cost` is unchanged (T5).
4. A draft line added at cost 300, cost changed to 400, then finalized → the line's `unit_cost` is 400 (T5).
5. `spoiled` with a positive delta → 422 on `delta`, nothing written (T8).
6. A manual adjustment with reason `transfer_in` → 422 on `reason` (T8).
7. Config `['sample' => ['direction' => 'either', 'write_off' => true]]` → boot error naming `commerce.stock.adjustment_reasons.sample` (T6).
8. A seller `received` adjustment with `unit_cost` on another seller's variant → 404, no movement, no level change (T8).
9. An unknown-cost sale of 3 and an unknown-cost refund of 3 in one window → `sold_quantity_without_cost = 3`, `refunded_quantity_without_cost = 3`, margin `null` (T11).
10. A barcode shared by two sellers' variants → lookup returns both (T10).

---

## Prerequisites

### P1: Storefront cart and quote allowlist — DONE (regression coverage only)

Landed in the working tree before this plan (CHANGELOG `[Unreleased]` → Fixed).

**Files (already changed):** `src/Http/Storefront/StorefrontCartProjection.php` (new), `src/Http/Storefront/CartController.php`, `src/Http/Storefront/CheckoutController.php`, `tests/Integration/Http/StorefrontTest.php`, `tests/Unit/Http/Storefront/StorefrontCartProjectionTest.php` (new).

- [ ] **Step 1: Confirm the regression tests exist and pass** — `vendor/bin/phpunit --filter 'StorefrontCartProjectionTest|testCartResponsesExposeOnlyTheStorefrontCartShape|testCheckoutQuoteLinesExposeOnlyTheStorefrontLineShape|testStorefrontCartEchoesOnlyTheWhitelistedAddonFields'` → 6 tests pass.
- [ ] **Step 2: Add the forward-looking guard** to `StorefrontCartProjectionTest`: `testCostFieldsAreNeverPassedThrough` — a line carrying `unit_cost` and a cart carrying `cost_price` project without them. (T5 later puts `unit_cost` on priced lines; this test must already be green.)
- [ ] **Step 3: Cover the remaining cart endpoints** in `StorefrontTest`: `testEveryCartMutationReturnsTheStorefrontShape` — `addLine`, `updateLine`, `removeLine`, `applyDiscount`, `removeDiscount` each return `cart` keys = `StorefrontCartProjection::CART_FIELDS` and line keys ⊆ `LINE_FIELDS`.

### P2: Patch allowlists for catalog writes (security)

Verified on 2026-12-03 against the current tree: `PATCH /commerce/admin/variants/{uuid}` passes the raw body to `CatalogService::updateVariant()` → `VariantRepository::update()` with no column filter, so `{"tenant_uuid": "…"}` moves the variant to another tenant and `{"product_uuid": "…"}` reparents it. `PATCH /seller/{sellerUuid}/products/{uuid}` reaches `ProductRepository::update()` the same way (`seller_uuid` and commission fields are handled; `tenant_uuid` is not), so **a marketplace seller can move their product into another tenant**. An unknown key is a 500.

#### P2a: Variant patch allowlist

**Files:**
- Modify: `src/Catalog/CatalogService.php` — `updateVariant()` filters `$changes` through a new `private const VARIANT_PATCH_FIELDS = ['sku', 'option_values', 'price', 'compare_at_price', 'currency', 'status', 'shipping_class_uuid']` before validation; `applyGuardedVariantPatch()` receives only those keys.
- Test: `tests/Integration/Catalog/VariantPatchAllowlistTest.php`

- [ ] **Step 1: Write the failing tests**
```php
public function testIdentityColumnsInAVariantPatchAreIgnored(): void
// createProduct (tenant ''); updateVariant($v, ['price' => 200, 'tenant_uuid' => 'tenantOTHER1',
// 'product_uuid' => 'someproduct1', 'uuid' => 'x', 'id' => 999]);
// row: tenant_uuid '', product_uuid unchanged, uuid unchanged, price 200
public function testAnUnknownKeyIsIgnoredNotA500(): void
// updateVariant($v, ['price' => 300, 'no_such_column' => 1]) → no exception; price 300
public function testTheAdminVariantEndpointIgnoresIdentityColumns(): void
// AdminProductController::updateVariant with a JSON body {"tenant_uuid": "tenantOTHER1"} → 200,
// variant still readable in tenant ''
```
- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Integration/Catalog/VariantPatchAllowlistTest.php` → FAIL (tenant changes; unknown key throws).
- [ ] **Step 3: Implement** the allowlist (`array_intersect_key($changes, array_flip(self::VARIANT_PATCH_FIELDS))`). Update the `UpdateVariantData` docblock: unknown keys are ignored.
- [ ] **Step 4: Run** the new test → PASS; then `vendor/bin/phpunit tests/Integration/Catalog tests/Integration/Http` → PASS.

#### P2b: Product patch allowlist (admin and seller)

**Files:**
- Modify: `src/Catalog/CatalogService.php` — `updateProduct()` keeps its `seller_uuid` rejection and commission extraction, then filters the remainder through `private const PRODUCT_PATCH_FIELDS` = the properties `UpdateProductData` declares (`slug`, `name`, `description`, `type`, `status`, `options`, `metadata`, `tax_class`). Before fixing the list, grep the admin/seller product tests for every key they PATCH; any legitimate key missing from the DTO is added to both the DTO and the constant (and noted in the CHANGELOG).
- Test: `tests/Integration/Catalog/ProductPatchAllowlistTest.php`

- [ ] **Step 1: Write the failing tests**
```php
public function testAnAdminProductPatchIgnoresIdentityColumns(): void
// updateProduct($p, ['name' => 'X', 'tenant_uuid' => 'tenantOTHER1', 'deleted_at' => '2026-01-01 00:00:00',
// 'catalog_revision' => 99]) → name X; tenant '', deleted_at NULL, catalog_revision unchanged by the payload
public function testASellerProductPatchCannotMoveTheProductToAnotherTenant(): void
// product owned by seller000001; updateSellerProduct(..., ['name' => 'X', 'tenant_uuid' => 'tenantOTHER1'])
// → tenant ''; listSellerProducts(seller000001) still contains it
public function testTheSellerProductEndpointIgnoresIdentityColumns(): void
// SellerCatalogController::update with {"tenant_uuid": "tenantOTHER1", "name": "X"} → 200, tenant ''
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** the test, then `tests/Integration/Catalog`, `tests/Integration/Http`, `tests/Integration/Marketplace` → PASS.

#### P2c: Sweep the remaining raw-body update endpoints

Every controller call that passes `$this->input($request)` into a write (list from `grep -rn -F 'input($request)' src/Http`): tags, addons, media, tax rates, downloads, stock locations, categories, shipping classes, shipping zones and methods, attributes and attribute values, discounts, draft orders (create/update/recalculate/lines), marketplace sellers, account addresses.

**Files:** the corresponding services/repositories as needed; Test: `tests/Integration/Security/RawBodyIdentityColumnsTest.php`

**Rule — protect identity, keep supported relationships.** The protected set is the row's *identity*: `id`, `uuid`, `tenant_uuid`, plus the key that names the resource the row belongs to and that has no supported edit (a zone method's `zone_uuid`, a draft line's `order_uuid`, an attribute value's `attribute_uuid`). Foreign keys the endpoint **supports changing** stay editable with their existing validation — e.g. a category's `parent_uuid`, a variant's `shipping_class_uuid`, a product's category/tag sets through their own endpoints. A fix never makes a supported relationship immutable; for each endpoint, list its supported fields from its DTO, docs and existing tests before writing the allowlist.

- [ ] **Step 1:** For each endpoint, write one data-provider case: send the endpoint's minimal valid body plus `tenant_uuid`, `uuid`, `id` (and the owning-resource key where one exists and is not a supported edit) → the stored row keeps its identity and stays readable in its tenant. For each endpoint that supports a relationship edit, add a case proving it still works and is still validated (e.g. category `parent_uuid` to a valid parent succeeds; to a missing or other-tenant parent stays a 422).
- [ ] **Step 2: Run** → note which cases fail; those are the paths without an allowlist.
- [ ] **Step 3:** Fix each failing path the same way as P2a: a `*_PATCH_FIELDS` constant built from that endpoint's supported fields, relationship fields included. Paths that already validate field by field stay as they are.
- [ ] **Step 4: Run** the sweep test and the full suite → PASS.
- [ ] **Step 5: CHANGELOG `[Unreleased]` → Fixed (security):** catalog and other admin/seller update endpoints ignore identity and unknown columns; name the seller product case explicitly.

#### P3: Seller catalog response allowlist — DONE (folded into 1.16.1)

Found by the checkpoint A review and confirmed by probe: every seller catalog response returned raw product/variant rows (`id`, `tenant_uuid`, `catalog_revision`, `deleted_at`, rating rollup, and the operator-only product `commission_*` override). Fixed with `src/Http/Seller/SellerCatalogProjection.php` (`PRODUCT_FIELDS`, `VARIANT_FIELDS`) applied to index/show/store/update/storeVariant. Tests: `tests/Integration/Http/SellerCatalogShapeTest.php`, `SellerMiddlewareTest::testSellerProductCreateReturnsTheSellerShape`.

**Consequence for T3/T4:** the seller shape is now a closed list, so T3/T4 must add `cost_price` and `barcode` to `SellerCatalogProjection::VARIANT_FIELDS` (sellers see their own variant's cost — spec §5.1) and extend `SellerCatalogShapeTest` accordingly. `commission_*` stays out.

**══ Checkpoint A** — review focus above; owner decides whether to release 1.16.1 now.

---

## Feature tasks (1.17.0)

### Task 1: Migration 025, schema verifier, test base — DONE

**Depends on:** —
**Files:**
- Create: `migrations/025_AddCostBarcodeAndMovementDetail.php` (class `Glueful\Extensions\Commerce\Database\Migrations\AddCostBarcodeAndMovementDetail`)
- Modify: `src/Schema/CommerceSchemaVerifier.php` (basename + `costBarcodeShapePresent()`)
- Modify: `tests/Support/CommerceTestCase.php` `MIGRATIONS` (append the class)
- Test: `tests/Integration/Migrations/CostBarcodeMigrationTest.php`; `tests/Unit/Schema/SchemaManifestTest.php` (expected basenames)

**Interfaces — produces:**
`commerce_variants.cost_price` bigint NULL, `commerce_variants.barcode` string(64) NULL, index `idx_commerce_variants_tenant_barcode` on `(tenant_uuid, barcode)`, `commerce_order_lines.unit_cost` bigint NULL, `commerce_stock_movements.unit_cost` bigint NULL, `commerce_stock_movements.note` string(255) NULL (spec §6).

- [x] **Step 1: Write the failing tests**
```php
public function testUpAddsTheFiveColumnsAndTheBarcodeIndex(): void
public function testExistingRowsKeepNullsNoBackfill(): void
// seed a variant, an order line and a movement with migrations 001–024; run 025;
// cost_price, barcode, unit_cost, note are all NULL (never 0 / '')
public function testUpIsIdempotent(): void           // up() twice → no error, same columns
public function testDownRemovesColumnsAndIndex(): void
public function testVerifierRecognisesMigration025(): void
```
- [x] **Step 2: Run** `vendor/bin/phpunit tests/Integration/Migrations/CostBarcodeMigrationTest.php` → FAIL (class not found).
- [x] **Step 3: Implement** in migration 024's style: per column, `if (!$schema->hasColumn(...)) $schema->alterTable(...)`; the index in its own guarded `alterTable`. `down()` drops the index first, then the columns (SQLite uses the framework's table rebuild). No foreign keys, no backfill.
- [x] **Step 4: Wire** the verifier (`migrationBasenames()` + a `match` arm checking all five columns), `CommerceTestCase::MIGRATIONS`, and the manifest test → PASS.
- [x] **Step 5: Run** the full suite → PASS (nothing reads the columns yet).

**Done notes:** also covers up/down/re-up on PostgreSQL and MySQL (`testUpDownAndUpAgainOnTheServerLane`, skipped on SQLite). The index uses payvia 006's drop-then-create guard (the schema builder has no `hasIndex()`). `ReleasedMigrations` now pins 024 (shipped in v1.15.0, hash checked against the tag); 025 is pinned when 1.17.0 ships.

### Task 2: Variant `cost_price` and `barcode` on admin writes — DONE

**Depends on:** T1, P2a
**Files:**
- Create: `src/Catalog/VariantFieldRules.php` — `costPrice(mixed $value, string $field): ?int` (int `>= 0` or null; anything else → `ValidationException` on `$field`), `barcode(mixed $value, string $field): ?string` (trim; `''` → null; must match `/^[\x21-\x7E]{1,64}$/`; else 422).
- Modify: `src/Catalog/CatalogService.php` — both variant inserts (`createProduct` loop, `createVariant`) write `cost_price` / `barcode` through the rules; `validateVariants()` validates them per index (`variants.{n}.cost_price`); `updateVariant()` adds both to `VARIANT_PATCH_FIELDS` and normalises them when present (explicit `null` clears, omitted keeps).
- Modify: `src/Http/DTOs/CreateVariantData.php`, `ProductVariantData.php`, `UpdateVariantData.php` (`?int $cost_price`, `?string $barcode`, documented as admin/seller-only, cost never public).
- Modify: `src/Http/Admin/AdminProductController.php` `variantPayload()` / `productVariantPayload()`.
- Test: `tests/Unit/Catalog/VariantFieldRulesTest.php`, `tests/Integration/Catalog/VariantCostBarcodeTest.php`

- [x] **Step 1: Failing tests**
```php
// VariantFieldRulesTest
testCostAcceptsZeroAndPositiveIntegersAndNull(); testCostRejectsNegativeFloatAndString();
testBarcodeTrimsAndEmptyBecomesNull(); testBarcodeRejectsWhitespaceInsideAndOver64Chars();
testBarcodeAcceptsInternalCodesWithoutCheckDigit(); // '2000000000015', 'ABC-123.x'
// VariantCostBarcodeTest
testCreateProductStoresCostAndBarcodePerVariant();
testCreateProductRejectsANegativeCostAtItsIndex(); // 422 on variants.1.cost_price
testUpdateVariantNullClearsCostAndOmittedKeepsIt();
testAddingAVariantStoresCostAndBarcode();
testBulkPriceLeavesCostUntouched();
```
- [x] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS, then `tests/Integration/Catalog tests/Integration/Http` → PASS.

**Done notes:** extra tests beyond the list: invalid barcode rejected at its index on create, an invalid cost on PATCH writes nothing (price included), and the admin HTTP create / add-variant / PATCH-null round trip. The seller `variantPayload()` is left for T3.

### Task 3: Seller writes — create, and a narrow variant PATCH — DONE

**Depends on:** T2
Sellers can create variants today but have **no variant update route**. Goal 1 (set *and clear* by the owning seller) needs one. This task adds the narrowest version, **approved 2026-12-03**: `PATCH /seller/{sellerUuid}/variants/{variantUuid}` accepting **only** `cost_price` and `barcode`. Any other key is a 422 naming it, so a seller learns that price and SKU are not editable here instead of seeing them silently dropped.

**Files:**
- Modify: `src/Http/Seller/SellerCatalogController.php` — `variantPayload()` passes `cost_price` / `barcode`; new `updateVariant(Request, sellerUuid, variantUuid)`.
- Modify: `src/Catalog/CatalogService.php` — `updateSellerVariant(ApplicationContext, string $sellerUuid, string $variantUuid, array $changes)`. Ownership (variant → live product → `seller_uuid` match, else a non-revealing 404) is checked **inside** the same transaction as the write, **after** `claimCatalogRevision()` takes the product-row lock and on a post-lock re-read, the way `applyGuardedVariantPatch()` already re-reads. A check made before the lock is only an early exit, never the authority. Implement by giving `applyGuardedVariantPatch()` an optional post-lock guard callback (`?callable $assertOwnership`) that the seller path supplies. Verify that seller reassignment (marketplace adoption/transfer) updates `commerce_products.seller_uuid` under the same product-row lock; if it does not, make it claim the catalog revision too, so the two serialise.
- Create: `src/Http/DTOs/SellerUpdateVariantData.php` (documentation schema).
- Modify: `routes.php` — register the route beside `storeVariant` with `$catalogWrite`.
- Test: `tests/Integration/Marketplace/SellerVariantCostTest.php`

- [x] **Step 1: Failing tests**
```php
testSellerCreatesAVariantWithCostAndBarcode();
testSellerPatchesCostAndBarcodeOnOwnVariant();
testSellerPatchNullClearsCost();
testSellerPatchOnAnotherSellersVariantIs404AndChangesNothing();
testSellerPatchWithPriceOrSkuIs422NamingTheField();
testSellerSeesOnlyOwnVariantCosts();      // seller show/index of own product includes cost_price;
                                          // no seller endpoint returns another seller's variant
testOperatorSeesSellerEnteredCost();      // admin product show includes the seller's cost_price
testOwnershipIsRecheckedAfterTheProductLock();
// deterministic: the guard callback runs on the post-lock re-read — reassign the product to seller B
// between the pre-check and the lock (a test hook on the repository), then seller A's PATCH is 404 and
// nothing is written
```
Plus a PostgreSQL race test (`tests/Integration/Marketplace/SellerVariantReassignmentPgsqlTest.php`, skipped unless `COMMERCE_TEST_DB_DRIVER=pgsql`, using `ServerRaceLane`): the parent session reassigns the product to seller B inside an open transaction holding the product lock. A child process runs seller A's variant PATCH, which blocks on the lock. The parent commits, and the child must answer 404 with the variant's `cost_price` / `barcode` unchanged. It must fail if the ownership check is moved before the lock.
- [x] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS, plus `tests/Integration/Marketplace` → PASS (seller route inventory/doc-walk tests updated for the new route).

**Done notes:**
- Reassignment already serialises: `SellerAttributionService::assign()` claims the catalog revision before writing `seller_uuid`, so no change there.
- The race test is `SellerVariantReassignmentRaceTest` (fixture `Marketplace/fixtures/seller_variant_patch_child.php`). It runs on **both** server lanes and was verified to pass on PostgreSQL and MySQL, to fail on both when the post-lock check is removed, and to pass again once it's restored.
- The deterministic SQLite twin (`testOwnershipIsRecheckedAfterTheProductLock`) uses `HookedStatement::afterExecute` on the lock-claim UPDATE (the repositories are `final`). It too fails without the check.
- An empty seller PATCH body is a 422. Added `CatalogService::sellerVariant()` for the response, and `cost_price` / `barcode` moved into `SellerCatalogProjection::VARIANT_FIELDS` here (T3's tests need them) instead of in T4.

### Task 4: Read exposure and catalog leak tests — DONE

> **Done note:** `barcode` added to storefront `PUBLIC_VARIANT_FIELDS`; `CostLeakCatalogTest` (5 tests) failed on the three barcode assertions first, then passed. The category tree (`CategoryController::project`) carries no products, so the category test covers the tree's raw JSON **and** the product list filtered by `category` (the real category listing path). The webhook test feeds a cost-polluted data slice to `product.adopted`, `product.transferred` and `stock.adjusted`.

**Depends on:** T2
**Files:**
- Modify: `src/Http/Storefront/ProductController.php` — add `'barcode'` to `PUBLIC_VARIANT_FIELDS` (after `sku`). Do **not** add `cost_price`.
- ~~Modify `SellerCatalogProjection::VARIANT_FIELDS`~~ — done in T3 (`cost_price`, `barcode`; `SellerCatalogShapeTest` updated). `commission_*` stays out.
- Test: `tests/Integration/Http/CostLeakCatalogTest.php`

- [ ] **Step 1: Failing tests** — seed a product whose variant has `cost_price = 400`, `barcode = '5012345678900'`:
```php
testStorefrontProductListShowsBarcodeNotCost();
testStorefrontProductDetailShowsBarcodeNotCost();
testStorefrontCategoryListingNeverShowsCost();   // CategoryController::project path
testAdminProductShowIncludesCostAndBarcode();
testSellerWebhookProductPayloadsNeverCarryCost(); // every product.* projector shape
```
Assert on the raw JSON string (`assertStringNotContainsString('"cost_price"', $raw)`), not only decoded keys.
- [ ] **Step 2: Run** → the barcode assertions FAIL; the cost assertions already pass (allowlists). **Step 3: Implement.** **Step 4: Run** → PASS.

**══ Checkpoint B** — focus in the table; owner confirms the seller PATCH route (T3).

> **Checkpoint B review outcome (2026-12-03):** the independent review found that reassignment kept `cost_price`, so a new owner saw the previous owner's cost. Owner decision: clear it. `SellerAttributionService::assign()` now calls `VariantRepository::clearCostForProduct()` after the owner write, under the same lock, only when the owner actually changes. Tests: `SellerReassignmentCostTest` (5; the three clearing tests fail with the call removed). Spec §5.1 and CHANGELOG `[Unreleased]` updated. T12 adds to those `[Unreleased]` entries rather than writing them from scratch.

### Task 5: Order-line cost snapshot — DONE

> **Done note:** `ResolvedLine::$unitCost` is filled by `PurchasableLineResolver` and reaches the order line through checkout (`pricedLines()` → `orderLineRow()`), draft line writes (advisory) and draft finalize (authoritative, the last write). `AdminOrderController::linesProjection()` adds `unit_cost`; the storefront, `StorefrontOrderProjection` and seller webhook line shapes are unchanged. Deviation: the leak review found the priced lines also go to `ShippingRateProvider::quote()` (possibly third-party code), so a new `Shipping\ShippingQuoteLines::forProvider()` strips `unit_cost` before every quote call (checkout, checkout quote, draft recalculate, draft finalize). Tests: `LineCostSnapshotTest`, `CostLeakOrderTest`.

**Depends on:** T1, T2, P1
**Files:**
- Modify: `src/Orders/ResolvedLine.php` — append `public ?int $unitCost = null` (last, optional).
- Modify: `src/Orders/PurchasableLineResolver.php` — `unitCost: isset($variant['cost_price']) ? (int) $variant['cost_price'] : null`.
- Modify: `src/Cart/CartService.php` `pricedLines()` — add `'unit_cost' => $resolved->unitCost` (internal; the P1 projection drops it).
- Modify: `src/Orders/OrderRepository.php` `orderLineRow()` — `'unit_cost' => array_key_exists('unit_cost', $line) && $line['unit_cost'] !== null ? (int) $line['unit_cost'] : null`.
- Modify: `src/Orders/DraftOrderService.php` `lineChanges()` and `src/Orders/DraftFinalizationService.php` `lineChanges()` — add `'unit_cost' => $resolved->unitCost`.
- Modify: `src/Http/Admin/AdminOrderController.php` `linesProjection()` — add `unit_cost` (nullable int). Storefront `OrderController::lineRow()`, `StorefrontOrderProjection` and `SellerWebhookPayloadProjector` stay unchanged.
- Test: `tests/Integration/Orders/LineCostSnapshotTest.php`, `tests/Integration/Http/CostLeakOrderTest.php`

- [ ] **Step 1: Failing tests**
```php
// LineCostSnapshotTest
testCheckoutWritesTheVariantCostOntoEachLine();
testCheckoutWritesNullWhenTheVariantHasNoCost();    // NULL, not 0
testACostEditAfterCheckoutDoesNotChangeTheLine();   // Review Focus 3
testADraftLineCarriesAdvisoryCostThenFinalizeReplacesIt(); // Review Focus 4
testFinalizedDraftLineCostNeverChangesAgain();
testRefundLeavesUnitCostUntouched();
testMarketplacePartitionedCheckoutSnapshotsCostPerLine();
// CostLeakOrderTest (raw JSON string assertions)
testCartViewAndMutationsNeverShowUnitCost();
testCheckoutQuoteNeverShowsUnitCost();
testPlaceOrderResponseNeverShowsUnitCost();
testStorefrontOrderShowListAndGuestAccessNeverShowUnitCost();
testSellerOrderPlacedWebhookNeverShowsUnitCost();
testAdminOrderLinesShowUnitCost();
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; then `tests/Integration/Orders tests/Integration/Cart tests/Integration/Http tests/Integration/Marketplace` → PASS.

### Task 6: `StockReasons` resolver and `commerce.stock.adjustment_reasons` — DONE

> **Done note:** `StockReasons` (built-in table, system set, write-off set, `fromConfig()` / `fromContext()`) and `StockReasonConfigurationException` (message names `commerce.stock.adjustment_reasons.<name>`), the `stock.adjustment_reasons` config key, and a shared container factory. Deviation: the boot-time check calls the same builder (`StockReasons::fromContext()`) directly (through the provider's `stockReasonsFromConfig()`) instead of resolving the container service; outside production it rethrows, in production it only logs. Tests: `StockReasonsTest`, `StockReasonsBootTest`.

**Depends on:** — (parallel with T1–T5)
**Files:**
- Create: `src/Inventory/StockReasons.php`:
  - constants `SYSTEM = ['order', 'release', 'refund_restock', 'transfer_in', 'transfer_out']`; built-in manual reasons with directions (spec §5.4 table, including `spoiled`); `BUILTIN_WRITE_OFF = ['damaged', 'expired', 'spoiled', 'lost', 'theft', 'internal_use']`;
  - `static fromConfig(array $configured): self` — validates each entry: name `/^[a-z0-9_]{1,24}$/`, not a system or built-in name, `direction` ∈ `increase|decrease|either`, `write_off` bool and `true` only with `decrease`. Throws `StockReasonConfigurationException` whose message names `commerce.stock.adjustment_reasons.<name>`;
  - `isManual(string)`, `isSystem(string)`, `direction(string): string`, `isWriteOff(string): bool`, `writeOffReasons(): list<string>` (built-in + configured).
- Create: `src/Inventory/StockReasonConfigurationException.php`.
- Modify: `config/commerce.php` — `'stock' => ['adjustment_reasons' => []]` with a comment pointing to spec §5.4.
- Modify: `src/CommerceServiceProvider.php` — register `StockReasons` as a container factory (`StockReasons::fromConfig(config($context, 'commerce.stock.adjustment_reasons', []))`); in `boot()`, a guarded block resolves it once, so invalid config throws at boot outside production (house pattern: `error_log` + rethrow unless `bootEnv() === 'production'`). Because production only logs at boot, `adjustAt()` resolves the same factory, so production **fails closed**: manual adjustments refuse with the configuration error until the config is fixed.
- Test: `tests/Unit/Inventory/StockReasonsTest.php`, `tests/Integration/Inventory/StockReasonsBootTest.php`

- [ ] **Step 1: Failing tests**
```php
testBuiltInDirectionsMatchTheSpecTable();   // incl. spoiled = decrease, write-off
testSystemReasonsAreNotManual();
testConfiguredReasonIsManualWithItsDirection();
testConfiguredWriteOffJoinsTheWriteOffSet();
testWriteOffOnAnIncreaseOrEitherReasonIsRejectedNamingTheKey(); // Review Focus 7
testReusingASystemOrBuiltInNameIsRejected();
testMalformedOrOverLongNameIsRejected();
testUnknownDirectionIsRejected();
// StockReasonsBootTest
testInvalidConfigFailsBootOutsideProduction();
testInvalidConfigOnlyLogsAtBootInProduction();   // boot completes; the error is logged
testValidConfigBoots();
```
(The production-mode refusal of the three adjustment entry points is tested in T8, where they gain validation.)
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `tests/Integration/ServiceProviderWiringTest.php` → PASS.

### Task 7: Movement cost snapshot and note — DONE

> **Done note:** `MovementCost` (`fromVariant()`, `of()`, plus `ofLine()` for an order-line row, which keeps a missing/NULL snapshot unknown and casts driver string types). `recordMovement()` / `restock()` write `unit_cost` and `note`; order, release (admin cancel, expiry) and refund-restock movements pass the line's snapshot; draft finalize passes the resolved cost. Transfers read every variant's cost in one `StockRepository::costPrices()` query per transfer and give both movements of each pair the same value. Tests: `MovementCostTest`.

**Depends on:** T1, T5
**Files:**
- Create: `src/Inventory/MovementCost.php` — `MovementCost::fromVariant()` (snapshot the variant's current `cost_price`) and `MovementCost::of(?int $unitCost)` (an explicit value, `null` meaning unknown).
- Modify: `src/Inventory/StockRepository.php`:
  - `recordMovement(..., ?string $locationUuid = null, ?MovementCost $cost = null, ?string $note = null)` — `null` cost means `fromVariant()`. It writes `unit_cost` (one tenant-scoped indexed read of `commerce_variants.cost_price` for `fromVariant`) and `note`.
  - `restock(..., ?MovementCost $cost = null)` passes it through.
- Modify callers so a movement that has a line snapshot uses it (movement cost equals line cost exactly):
  - `CheckoutService` (~line 390, reason `order`) → `MovementCost::of($line['unit_cost'] ?? null)`;
  - `DraftFinalizationService` (~line 354) → `MovementCost::of($entry['resolved']->unitCost)`;
  - `RefundService` (`refund_restock`), `AdminOrderController` and `ExpiryService` (`release`) → `MovementCost::of(<the order line's unit_cost>)`;
  - transfers (`InventoryService` transfer_out/in): resolve each line's variant cost **once**, with one `whereIn` read over the transfer's variants, then pass `MovementCost::of($snapshot[$variant])` to **both** the `transfer_out` and the `transfer_in` movement. The pair never reads cost twice.
- Test: `tests/Integration/Inventory/MovementCostTest.php`

- [ ] **Step 1: Failing tests**
```php
testOrderMovementCarriesTheLineSnapshot();          // cost edited between checkout and read: movement = line
testReleaseAndRefundRestockCarryTheLineSnapshot();
testTransferPairCarriesOneSnapshotPerVariant();  // both rows equal the variant's cost; one cost read per
                                                  // variant (query counter); a repeated variant line uses one value
testUnknownCostWritesNullNeverZero();
testSystemMovementsWriteNoNote();
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; `tests/Integration/Inventory tests/Integration/Orders` → PASS.

### Task 8: Manual adjustments — validation, note, receipt cost (admin, seller, CLI) — DONE

> **Done note:** `InventoryService::adjustAt()` validates reason (system → "reserved for Commerce", unknown), direction, `unit_cost` (only `received`, `>= 0`) and `note` (trimmed, blank → null, max 255) before any write; admin, seller and CLI pass `note` / `unit_cost` through; `StockAdjustmentData` gains both fields and `reason` `max:24`. Deviations: `StockReasons` is resolved per adjustment from the container (falling back to config), not injected into `InventoryService`, so an invalid production config keeps failing closed instead of breaking construction; under invalid config the HTTP endpoints answer 500 (the exception is not mapped; the message is logged, not shown) and the CLI prints the message and exits FAILURE. Existing tests that adjusted with ad-hoc reasons were moved to valid reasons. **Checkpoint C review fixes:** a system-reason movement written without an explicit cost is now a `LogicException` in `recordMovement()` (the variant's current cost is the wrong source for those), and the CLI parses `delta` (and `--unit-cost`) as strict integers instead of casting. Tests: `AdjustmentReasonTest`, `StockAdjustEndpointsTest`, `StockAdjustCommandTest`, `AdjustmentConfigFailClosedTest` (shared cases in `tests/Support/StockAdjustmentCases.php`).

**Depends on:** T6, T7
**Files:**
- Modify: `src/Inventory/InventoryService.php`:
  - `adjustAt(..., ?string $locationUuid = null, ?string $note = null, ?int $unitCost = null)` and `adjust()` / `adjustForSeller()` pass the two new arguments through. Validation runs **before** `StockWriteScope::run`, so a refusal writes nothing:
    - `reason`: manual per `StockReasons`, else 422 on `reason` ("reserved for Commerce" for system reasons);
    - direction: `increase` needs `delta > 0`, `decrease` needs `delta < 0`, else 422 on `delta`;
    - `unit_cost` only with `received` and `>= 0`, else 422 on `unit_cost`;
    - `note`: trim, `''` → null, at most 255 characters, else 422 on `note`.
  - The movement is written with `MovementCost::of($unitCost)` when given, otherwise `fromVariant()`. `cost_price` is never written.
  - `captureStockAdjusted` (seller webhook) keeps its shape: no note, no cost.
- Modify: `src/Http/DTOs/StockAdjustmentData.php` — `reason` gets `max:24`; add `?string $note` (`string|max:255`) and `?int $unit_cost` (`integer`). Shared by the admin and seller endpoints.
- Modify: `src/Http/Admin/AdminStockController.php::adjust()` and `src/Http/Seller/SellerInventoryController.php::adjust()` — pass `note` / `unit_cost`; the seller path keeps its ownership check (`adjustForSeller`).
- Modify: `src/Console/StockAdjustCommand.php` — `--note`, `--unit-cost`; print the 422 message and return `FAILURE` on `ValidationException`.
- Tests: `tests/Integration/Inventory/AdjustmentReasonTest.php`, `tests/Integration/Http/StockAdjustEndpointsTest.php`, `tests/Integration/Console/StockAdjustCommandTest.php`

- [ ] **Step 1: Failing tests** — one data provider run against **all three entry points** (admin controller, seller controller on an owned variant, CLI via `CommandTester`):
```php
// rejected (422 / FAILURE), nothing written (no movement row, level unchanged):
unknown reason; 'transfer_in' (Review Focus 6); 'order'; 'damaged' with +1; 'spoiled' with +1 (Review Focus 5);
'received' with -1; a 25-character reason; unit_cost with 'damaged'; unit_cost -1; a 256-character note
// accepted:
'adjustment' ±; 'manual' ± (legacy CLI default); 'spoiled' -2 with note "fridge failure" → movement note stored;
'received' +10 with unit_cost 250 → movement unit_cost 250 AND variant cost_price unchanged;
a configured reason (container config override) in its direction
```
Plus `testSellerReceiptCostOnAnotherSellersVariantIs404AndWritesNothing()` (Review Focus 8) and `testSellerWebhookStockAdjustedShapeIsUnchanged()`.

**Production fail-closed** (`tests/Integration/Inventory/AdjustmentConfigFailClosedTest.php`): with the app environment set to `production` and an invalid `commerce.stock.adjustment_reasons` (e.g. `write_off: true` on an `either` reason), boot completes, then a valid-looking `adjustment` through **each** entry point (admin endpoint, seller endpoint on an owned variant, CLI) is refused with the config error naming the key. Each case asserts that nothing was written: no movement row, unchanged total and location level, and no `stock.adjusted` outbox row. Fixing the config, with no restart beyond rebuilding the container, lets the same adjustment succeed.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS; then `tests/Integration/Inventory tests/Integration/Http tests/Integration/Marketplace tests/Integration/Console` → PASS. Existing tests that adjust with ad-hoc reasons are updated to valid ones; list each change in the commit message.

### Task 9: Movements endpoint — cost, note, write-off filter — DONE

> **Done note:** rows add `unit_cost` and `note`; `StockMovementListQuery::$write_off` filters to `StockReasons::writeOffReasons()`, ANDed with the other filters (an empty set is always-false, not an error). Deviation: the reason set is resolved lazily, only when `write_off=1` is asked for, so an invalid reason config leaves the plain history readable and fails only the write-off filter closed. Tests: `StockMovementsEndpointTest`.

**Depends on:** T6, T7
**Files:**
- Modify: `src/Inventory/StockMovementRepository.php` — select and project `unit_cost` (nullable int) and `note`; new filter `write_off` (bool) → `whereIn('reason', $reasons->writeOffReasons())`, composed with AND alongside the existing filters.
- Modify: `src/Http/DTOs/StockMovementListQuery.php` — `?bool $write_off` (`FromQuery`, `boolean`).
- Modify: `src/Http/Admin/AdminStockController.php::movements()` — pass the filter; update the `ApiOperation` description's row shape.
- Test: extend `tests/Integration/Http/StockLocationEndpointTest.php` or create `tests/Integration/Http/StockMovementsEndpointTest.php`

- [ ] **Step 1: Failing tests:** rows include `unit_cost` and `note`; `write_off=1` returns `damaged` / `spoiled` / configured write-offs and excludes `received`, `adjustment`, `order`; `write_off=1&reason=spoiled` intersects; an empty write-off set never errors.
- [ ] **Step 2–4:** run → FAIL → implement → PASS.

**══ Checkpoint C** — focus in the table.

### Task 10: Admin scan lookup — DONE

> **Done note:** `VariantRepository::findByBarcode()`, `AdminVariantLookupController::lookup()`, `VariantLookupQuery` (trimmed, 1–64, whitespace-only 422) and the `variants.lookup` catalog entry (`view`, domain `products`). Items are a closed projection that also carries `product_status` (not in the original list) so a till can say why an item is ineligible; `quantity` is `null` for untracked stock; variants of tombstoned products are not matches. Route inventory: the pinned admin route manifest gains one entry through `tests/fixtures/admin_route_inventory_1_17_variant_lookup_additions.json`, and `AdminRouteCatalogTest` counts one more route. Eligibility: see the checkpoint D outcome below. Tests: `VariantLookupTest`.

**Depends on:** T2
**Files:**
- Modify: `src/Catalog/VariantRepository.php` — `findByBarcode(ctx, tenant, code): list` (exact, tenant-scoped, uses the 025 index) and reuse `findBySku`.
- Create: `src/Http/Admin/AdminVariantLookupController.php` (`lookup`) and `src/Http/DTOs/VariantLookupQuery.php` (`code`: required, trimmed, 1–64).
- Modify: `src/Http/Routing/AdminRouteCatalog.php` — entry `['variants.lookup', 'GET', '/variants/lookup', AdminVariantLookupController::class, 'lookup', 'view', 'json', 'products']`.
- Modify: `src/CommerceServiceProvider.php` `services()` — register the controller (with its `use` import).
- Create: `tests/fixtures/admin_route_inventory_1_17_variant_lookup_additions.json`; modify `tests/Integration/Http/AdminRouteMountParityTest.php` (load it) and `tests/Unit/Http/Routing/AdminRouteCatalogTest.php` (count 129 → 130).
- Test: `tests/Integration/Http/VariantLookupTest.php`

**Response (spec §5.6):** `{matched_on: 'barcode'|'sku'|null, items: [...]}`. Each item has `variant_uuid`, `product_uuid`, `product_name`, `sku`, `barcode`, `price`, `currency`, `status`, `quantity`, `admin_draft_eligible` and `admin_draft_ineligible_reason`, computed with the same `DraftLineEligibility` call the admin product list uses. Never `cost_price`: a till is not a margin screen.

- [ ] **Step 1: Failing tests:** barcode hit; SKU fallback only when there is no barcode match; a miss → 200 `{matched_on: null, items: []}`; two sellers sharing a GTIN → two items (Review Focus 10); another tenant's barcode never matches; an archived product / inactive variant comes back with `admin_draft_eligible = false`; a digital product → ineligible `digital`; a blank `code` → 422; the response never contains `cost_price`.
- [ ] **Step 2–4:** run → FAIL → implement → PASS; route parity and catalog tests → PASS.

### Task 11: Product sales report — cost and gross margin — DONE

> **Done note:** both `UNION ALL` branches gained the four cost columns in the same positions; `projectRow()` derives `cost_minor`, `gross_margin_minor` and the two unknown counts. Deviation: `cost_minor` is `null` (not 0) when no unit in the row, sold or refunded, has a known cost (spec §7 updated). The `products` report `ApiOperation` description and PHPStan row shapes are updated. Tests: `ProductSalesCostReportTest`.
>
> **Checkpoint D review outcome (2026-12-03):** the lookup marked archived products and inactive variants ineligible, but the admin draft line endpoints still accepted them. Owner decision: one sellable rule on every admin draft surface — `DraftLineEligibility::sellable()` (archived product or non-`active` variant → `unavailable`) feeds the admin product list flag, the lookup, draft line add/update (422) and finalize (409 per-line conflict). Draft-status products stay eligible; the shared resolver (storefront cart/checkout) is untouched, so `ResolvedLine` carries `productStatus` / `variantStatus` for the draft path. Spec §5.6 updated; listed in the CHANGELOG Upgrade notes.

**Depends on:** T5
**Files:**
- Modify: `src/Reports/ProductSalesReportRepository.php`:
  - sales branch adds `SUM(CASE WHEN ol.unit_cost IS NOT NULL THEN ol.unit_cost * ol.quantity ELSE 0 END) AS sold_cost_minor`, `SUM(CASE WHEN ol.unit_cost IS NULL THEN ol.quantity ELSE 0 END) AS sold_quantity_without_cost`, `0 AS refunded_cost_minor`, `0 AS refunded_quantity_without_cost`;
  - refund branch adds `0 AS sold_cost_minor`, `0 AS sold_quantity_without_cost`, `SUM(CASE WHEN ol.unit_cost IS NOT NULL THEN ol.unit_cost * rl.quantity ELSE 0 END) AS refunded_cost_minor`, `SUM(CASE WHEN ol.unit_cost IS NULL THEN rl.quantity ELSE 0 END) AS refunded_quantity_without_cost`;
  - the outer query sums all four (column order identical in both branches — `UNION ALL` is positional);
  - `projectRow()` adds `cost_minor = sold_cost − refunded_cost`, `sold_quantity_without_cost`, `refunded_quantity_without_cost`, and `gross_margin_minor = revenue − attributed_refunded − cost_minor`, or `null` when either unknown count `> 0`. The two counts are never combined.
- Modify: the admin products-report `ApiOperation` description and the PHPStan row shape.
- Test: `tests/Integration/Reports/ProductSalesCostReportTest.php` (window helpers from the existing products-report tests)

- [ ] **Step 1: Failing tests** (spec §9, each asserting all four new keys plus the existing ones):
```php
testFullyCostedSalesGiveCostAndMargin();
testAFullRefundInTheSameWindowGivesZeroCostAndZeroMargin();
testARefundWhoseSaleIsOutsideTheWindowReversesCostInTheRefundWindow();
// refund window: revenue 0, attributed_refunded = amount, cost_minor = -(unit_cost × qty),
// margin = refunded cost − refunded amount; the sale's own window is unchanged
testAnUnknownCostRefundAgainstCostedSalesMakesMarginNull();
testUnknownSaleAndUnknownRefundOfEqualQuantityDoNotCancel();   // Review Focus 9
testPartiallyCostedSalesReportTheKnownCostAndNullMargin();
testHistoricalLinesWithoutCostAreUnknownNotZero();
```
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS on SQLite; this file must also pass on MySQL and PostgreSQL in T13 (integer arithmetic only; no division).

**══ Checkpoint D** — focus in the table.

### Task 12: Documentation and CHANGELOG — DONE

> **Done note:** README gains the seller-cost paragraph in Marketplace, new sections Cost and Margin, Stock Adjustment Reasons and Barcodes and Scan Lookup, the `stock.adjustment_reasons` config key, and updated Storefront/Admin API bullets and the `commerce:stock:adjust` signature. CHANGELOG `[Unreleased]` extended (theme, Upgrade notes, Added, Changed) rather than rewritten; every claim checked against `src/`. ApiOperation descriptions reviewed for the new and changed endpoints (stock adjust, movements, lookup, seller variant PATCH, seller adjust, products report). `HttpDocumentationTest` passes.

**Depends on:** T1–T11
**Files:** `README.md`, `CHANGELOG.md`, the `ApiOperation`/`ApiResponse` descriptions touched above.

- [ ] **README:**
  - Marketplace section: operators can read seller-entered costs; seller cost entry is optional; sellers see only their own (decision 1).
  - Inventory section: the reasons table, `write_off`, the config example and its boot / fail-closed behavior, notes, receipt cost leaving the standing cost unchanged.
  - Catalog section: barcode semantics (no GTIN check; not unique on marketplaces) and the scan lookup.
  - Reports section: the margin formula and unknown-cost rules.
- [ ] **CHANGELOG `[Unreleased]`:** Added (cost price, snapshots, reasons + notes + write-off filter, barcode + lookup, report cost/margin, seller variant PATCH if confirmed); Changed (reason validation; `StockAdjustmentData` fields); **Upgrade Notes** (accepted reasons, the `commerce.stock.adjustment_reasons` key, migration 025 is additive with no backfill, historical cost is unknown).
- [ ] **Docs walk:** `vendor/bin/phpunit tests/Integration/Http/HttpDocumentationTest.php` → PASS (every new route documented).

### Task 13: Final verification — three lanes — DONE

> **Done note (2026-12-03):** phpcs clean; PHPStan (cleared cache) no errors. SQLite 4078 tests / 25066 assertions / 199 skipped (baseline 197 + the two server-only tests added in T1 and T3). MySQL 4078 / 26038 / 144 skipped. PostgreSQL 4078 / 27494 / 1 skipped. Skips match the baseline on both server lanes. `CostBarcodeMigrationTest` passed in all three runs; `idx_commerce_variants_tenant_barcode` (tenant_uuid, barcode) present on MySQL. Leak sweep: the only `cost_price` mention under `src/Http/Storefront` is the `ProductController` allowlist docblock. Before T13, `ResolvedLine`'s new `productStatus`/`variantStatus` were moved to the end with `'active'` defaults, keeping the "appended and optional" rule.

**Depends on:** T12

- [ ] **Static gates:** `composer run phpcs` → clean; `vendor/bin/phpstan clear-result-cache && vendor/bin/phpstan analyse --memory-limit=1G` → no errors.
- [ ] **SQLite:** `vendor/bin/phpunit` → all pass.
- [ ] **MySQL** (MAMP 5.7, database `glueful_test`):
```bash
COMMERCE_TEST_DB_DRIVER=mysql DB_MYSQL_HOST=127.0.0.1 DB_MYSQL_PORT=3306 DB_MYSQL_DATABASE=glueful_test \
DB_MYSQL_USERNAME=root DB_MYSQL_PASSWORD=root vendor/bin/phpunit
```
- [ ] **PostgreSQL** (database `glueful_test`):
```bash
COMMERCE_TEST_DB_DRIVER=pgsql DB_PGSQL_HOST=127.0.0.1 DB_PGSQL_PORT=5432 DB_PGSQL_DATABASE=glueful_test \
DB_PGSQL_USERNAME=postgres DB_PGSQL_PASSWORD= vendor/bin/phpunit
```
- [ ] **Migration on each engine:** `CostBarcodeMigrationTest` (up, idempotent re-run, down) passes in all three runs; on MySQL confirm the nullable `barcode` index exists (`SHOW INDEX FROM commerce_variants`).
- [ ] **Leak sweep:** `grep -rn "cost_price\|unit_cost" src/Http/Storefront` → no matches beyond `StorefrontCartProjection`'s docblock.
- [ ] Record the three result lines (tests / assertions / skipped) in the Checkpoint E summary. Skipped counts per lane must match the pre-change baseline (SQLite 197, MySQL 144, PostgreSQL 1), or each new skip is explained.

**══ Checkpoint E** — owner approves the commit batch; release 1.17.0 via the release flow (CHANGELOG version heading, `composer.json` version, README requirement). The owner tags, publishes and pushes.
