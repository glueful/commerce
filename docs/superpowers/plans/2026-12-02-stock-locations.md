# Stock Locations Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add multi-location stock to Commerce: per-location levels under the existing per-variant total, location-aware claims/restocks, idempotent transfers, and the admin API to manage them.

**Architecture:** `commerce_stock` stays the per-variant total; new `commerce_stock_levels` holds per-location quantities and `StockRepository` (the single write chokepoint) updates both under one transaction boundary. Callers that pass no location resolve the tenant's default location, so single-location installs behave as today. Orders stamp the claimed location on each line so every restock returns stock to where it came from.

**Tech Stack:** PHP 8.3, Glueful framework (query builder, `Connection::transaction`, `TransactionManager`), PHPUnit 10.5, SQLite (default lane) + PostgreSQL (race lane, `COMMERCE_TEST_DB_DRIVER=pgsql`).

**Spec:** `docs/superpowers/specs/2026-12-02-stock-locations-design.md` (revision 3, approved). Section refs below (§n) point into it — read it before starting.

## Global Constraints

- Additive only: an install that never creates a second location keeps today's behavior and response shapes; new response fields are additive keys.
- `StockRepository` is the only production writer of `commerce_stock` and `commerce_stock_levels`.
- New quantity-method parameters are **appended optional** (`?string $locationUuid = null`); every existing call site and test stays source-compatible.
- Transaction rule §7.0: standalone → `db($context)->transaction()`; already in a transaction → savepoint only for undoing own partial work; never catch `RetryableTransactionFailureInterface` failures in stock code.
- Inner savepoints in stock/location code always go through `StockWriteScope::run` (Task 2), never a nested `db()->transaction()` — that path changes the manager's depth and retries only the inner callback.
- Duplicate-key handling: savepoint-guarded insert (via `StockWriteScope::run`), catch `Glueful\Database\Exceptions\ConstraintViolationException` (not the Unique subclass — SQLite reports the parent; see `DraftAttemptRepository` docblock), roll back the savepoint, re-read with a locking read.
- Locking reads: append ` FOR UPDATE` only for drivers `pgsql`/`mysql` (pattern: `OrderRepository::findByUuidForUpdate`); SQLite serializes writers.
- Boolean columns are bound as parameters (`tracked = ?`, `true`), never literal `1` (PostgreSQL).
- Every mutable location row update is revision-guarded (affected-row-checked `revision = ?`).
- Default location: name `Main`, code `MAIN`, kind `store`. `kind` ∈ `store|warehouse|other`; `status` ∈ `active|archived`.
- Movement reasons added: `transfer_out`, `transfer_in`. Existing reasons unchanged.
- Release: Commerce **1.15.0** (minor).
- Work on branch `feat/stock-locations`; one commit per task.

## Review Focus

1. A draft whose `stock_location_uuid` was archived **after** the draft was created → finalize must refuse with a validation error, not claim from the archived location or 500. (Test in Task 6.)
2. Adjusting a location the variant has never had a level row at, with a negative delta → "Stock cannot go below zero" 422, not a 500 or a negative row. (Test in Task 4.)
3. Location `code` entered as `wh1` then `WH1` → the second is a duplicate (codes are trimmed and upper-cased before storage). (Test in Task 3.)
4. A transfer whose lines repeat the same variant (`[{A,2},{A,3}]`) → treated as one line of 5, both for the availability check and the ledger hash, so a retry with the lines in a different order replays. (Test in Task 7.)
5. A transfer including an untracked (digital) variant, or `from == to` → 422 naming the field, nothing moved, no ledger row. (Test in Task 7.)

---

### Task 1: Migration 024, schema verifier, table registration

**Files:**
- Create: `migrations/024_CreateStockLocations.php` (class `Glueful\Extensions\Commerce\Database\Migrations\CreateStockLocations`)
- Modify: `src/Schema/CommerceSchemaVerifier.php` (add basename + `stockLocationShapePresent()`)
- Modify: `src/Support/DiagnosticsReport.php:180` `commerceTables()` (add the three tables; they carry `tenant_uuid`, so no `tenantTables()` exclusion)
- Modify: `tests/Support/CommerceTestCase.php` `MIGRATIONS` (append `CreateStockLocations::class`)
- Test: `tests/Integration/Migrations/StockLocationsMigrationTest.php`

**Interfaces:**
- Produces: tables `commerce_stock_locations`, `commerce_stock_levels`, `commerce_stock_transfers` and nullable columns `commerce_stock_movements.location_uuid`, `commerce_orders.stock_location_uuid`, `commerce_order_lines.stock_location_uuid`, exactly as spec §6.1–§6.4.

- [ ] **Step 1: Write the failing tests** — run migrations 001–023 only, seed: tenant `''` with a tracked variant `var000000001` (quantity 7) and an untracked `var000000002`; tenant `ten00000001` with tracked `var000000003` (quantity 4); one movement per tracked variant; one order + line per tenant. Then run 024.

```php
public function testBackfillCreatesOneDefaultPerTenantWithStock(): void
// two rows in commerce_stock_locations; each code 'MAIN', name 'Main', kind 'store',
// status 'active', default_marker 1, revision 0
public function testBackfillCopiesTrackedTotalsIntoDefaultLevels(): void
// levels: ('', var000000001, MAIN-of-'') = 7; (ten00000001, var000000003, its MAIN) = 4;
// no level row for untracked var000000002
public function testBackfillStampsMovementsOrdersAndLinesWithTheTenantDefault(): void
// every pre-existing movement/order/line row has the tenant's MAIN uuid
public function testUpIsIdempotentAndDownDropsEverything(): void
// running up() twice leaves the same row counts; down() removes the 3 tables and 3 columns
public function testSecondDefaultForSameTenantIsRejectedByUniqueIndex(): void
// inserting another default_marker=1 row for '' throws ConstraintViolationException;
// inserting default_marker=NULL rows twice succeeds
public function testVerifierRecognisesMigration024(): void
// (new CommerceSchemaVerifier)->verify($connection, '024_CreateStockLocations.php') === true;
// basename present in migrationBasenames()
```

- [ ] **Step 2: Run to verify failure** — `vendor/bin/phpunit tests/Integration/Migrations/StockLocationsMigrationTest.php` → FAIL (class `CreateStockLocations` not found).
- [ ] **Step 3: Implement the migration** — house style (`hasTable`/`hasColumn` guards, `down()` drops in reverse). Indexes: locations unique `uuid`, unique `(tenant_uuid, code)`, unique `(tenant_uuid, default_marker)`; levels unique `uuid`, unique `(tenant_uuid, variant_uuid, location_uuid)`, index `(tenant_uuid, location_uuid)`; transfers unique `uuid`, unique `(tenant_uuid, idempotency_key)`. Backfill steps 2–5 of spec §9 are set-based statements; generate location uuids with `Utils::generateNanoID()` per tenant in PHP (tenant count is small), then one `INSERT … SELECT` for levels and one `UPDATE … WHERE tenant_uuid = ?` per tenant for movements/orders, and for lines `UPDATE commerce_order_lines SET stock_location_uuid = ? WHERE order_uuid IN (SELECT uuid FROM commerce_orders WHERE tenant_uuid = ?)`.
- [ ] **Step 4: Wire verifier + table list + test base**, then run the new test → PASS.
- [ ] **Step 5: Run the whole suite** — `vendor/bin/phpunit` → PASS (nothing reads the new tables yet).
- [ ] **Step 6: Commit** — `feat(inventory): stock locations schema (migration 024)`.

---

### Task 2: `StockWriteScope` — the §7.0 transaction boundary

**Files:**
- Create: `src/Inventory/StockWriteScope.php`
- Test: `tests/Integration/Inventory/StockWriteScopeTest.php`

**Interfaces:**
- Produces:
  - `StockWriteScope::run(ApplicationContext $context, callable $work): mixed`
    - **No active transaction** (`db($context)->getTransactionManager()->isActive() === false`) → `db($context)->transaction($work)`. That call is the outermost boundary; it owns retry and the framework's own rollback-failure recovery.
    - **Active transaction** → a **raw savepoint that never touches `TransactionManager`'s depth**: `$pdo = db($context)->getPDO()`; name `stock_ws_<n>` from a static counter (distinct from the manager's `trans_N` names); `$pdo->exec("SAVEPOINT {$name}")`, run `$work`, `RELEASE SAVEPOINT {$name}`. On any throwable: attempt `ROLLBACK TO SAVEPOINT {$name}` (then `RELEASE`), **swallow a failure of that rollback**, and rethrow the **original** throwable. No retry in this branch.
    - Why raw: `TransactionManager::begin()` increments the manager's depth, and its public `rollback()` throws *before* decrementing when the savepoint has vanished (MySQL aborts the whole transaction on deadlock). The outermost frame would then roll back at depth 2, its recovery would leave depth 1, and its retry would `begin()` a savepoint instead of a fresh transaction. Leaving the depth untouched means the outermost frame always sees depth 1, its `rollbackForFailure()` really rolls back to depth 0 and clears that attempt's callbacks, and the replay starts a fresh transaction.
    - Rule for callers: `$work` must not call `db()->transaction()` (stock code uses `StockWriteScope::run` for every inner savepoint, including duplicate-key inserts), and must register `afterCommit` callbacks only **after** its last possible `abort()` — a business-outcome savepoint rollback cannot un-register a callback held at the outer level.
  - `StockWriteScope::abort(mixed $result): never` — throws an internal `StockWriteAborted` that `run()` catches **after** rolling back (savepoint or whole standalone transaction) and returns `$result` from `run()`. This is how "location short" undoes partial work without an exception escaping.

- [ ] **Step 1: Write the failing tests** (build the test `Connection` with an explicit `'retry'` config allowing at least 2 attempts so replay is observable)

```php
public function testStandaloneRunCommitsInItsOwnTransaction(): void
// outside any transaction: run() inserts a row; afterwards getLevel() === 0 and row exists
public function testStandaloneAbortRollsBackEverythingAndReturnsResult(): void
// insert row, then abort(false) → run() returns false, row absent, getLevel() === 0
public function testNestedAbortUndoesOnlyItsOwnWork(): void
// outer begin(); insert row X; run(insert Y; abort('short')) === 'short'; getLevel() still 1;
// outer commit(); X present, Y absent
public function testNestedRunNeverChangesManagerDepth(): void
// inside an outer transaction: getLevel() before, inside $work, and after run() are all 1
public function testNestedRetryableFailureReplaysWholeOuterOperation(): void
// outer db()->transaction(closure O) where O inserts row A, calls run(fn => throw DeadlockException)
// on the FIRST attempt only. Assert: O invoked exactly twice, inner closure invoked once per O
// attempt, final getLevel() === 0, exactly one row A exists.
public function testVanishedSavepointStillAllowsCleanOuterReplay(): void
// simulates MySQL's whole-transaction abort: on the first attempt the inner work executes
// "RELEASE SAVEPOINT stock_ws_<n>" itself (so the scope's ROLLBACK TO fails) and then throws
// DeadlockException. Assert: the caught/replayed outcome is the DeadlockException (not the
// rollback error), O replays and commits, final getLevel() === 0.
public function testFailedAttemptAfterCommitCallbacksNeverFire(): void
// O registers db()->afterCommit(counter++) BEFORE calling run(); first attempt throws
// DeadlockException from run(), second attempt succeeds → counter === 1 (only the
// successful attempt's callback fired)
public function testRollbackFailureDoesNotMaskOriginalException(): void
// nested: work releases its own savepoint then throws RuntimeException('original') →
// caught exception message is 'original'; outer transaction still usable (insert + commit ok)
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Integration/Inventory/StockWriteScopeTest.php` → FAIL (class missing).
- [ ] **Step 3: Implement** `StockWriteScope` (final, static methods; internal exception class is `@internal`, same file or `src/Inventory/StockWriteAborted.php`).
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** — `feat(inventory): StockWriteScope transaction boundary`.

---

### Task 3: Locations — repository, default resolver, service

**Files:**
- Create: `src/Inventory/Locations/StockLocationRepository.php`
- Create: `src/Inventory/Locations/StockLocationResolver.php`
- Create: `src/Inventory/Locations/StockLocationService.php`
- Modify: `src/CommerceServiceProvider.php` (factories for the three)
- Test: `tests/Integration/Inventory/StockLocationServiceTest.php`

**Interfaces:**
- Consumes: `StockWriteScope` (Task 2).
- Produces:
  - `StockLocationRepository::find(ctx, string $tenant, string $uuid): ?array`, `findForUpdate(...)`, `findDefault(ctx, string $tenant, bool $forUpdate = false): ?array`, `insert(ctx, array $row): void`, `updateGuarded(ctx, string $tenant, string $uuid, int $revision, array $changes): bool`, `paginate(ctx, string $tenant, ?string $status, int $page, int $perPage): array{items: list<array>, total: int}`, `unitsHeld(ctx, string $tenant, string $uuid): int`.
  - `StockLocationResolver::defaultFor(ApplicationContext $c, string $tenant): string` — lazy create per §7.2 (savepoint insert; on `ConstraintViolationException` re-read `findDefault(..., forUpdate: true)`); per-request memo keyed by tenant; `forget(string $tenant): void` clears it.
  - `StockLocationResolver::freshDefaultFor(ApplicationContext $c, string $tenant): string` — same, bypassing the memo (used by adoption, Task 4).
  - `StockLocationResolver::resolveActive(ApplicationContext $c, string $tenant, ?string $locationUuid, string $field = 'location_uuid'): string` — `null` → default; unknown/other tenant → `NotFoundException`; archived → `ValidationException::forField($field, 'Location is archived.')`.
  - `StockLocationResolver::restockDestination(ApplicationContext $c, string $tenant, ?string $lineLocationUuid): string` — null, unknown or archived → default.
  - `StockLocationService::create(ctx, array $input): array`, `update(ctx, string $uuid, int $revision, array $input): array`, `makeDefault(ctx, string $uuid): array`, `archive(ctx, string $uuid): array`, `unarchive(ctx, string $uuid): array`. Codes are `strtoupper(trim())`, 1–32 chars `[A-Z0-9_-]`.

- [ ] **Step 1: Write the failing tests**

```php
public function testDefaultIsCreatedLazilyOnce(): void
// defaultFor(ctx,'') twice → same uuid; exactly one row, code 'MAIN', default_marker 1
public function testCreateNormalisesCodeAndRejectsCaseDuplicate(): void   // Review Focus 3
// create code ' wh1 ' → stored 'WH1'; create 'WH1' again → ValidationException on 'code'
public function testUpdateIsRevisionGuarded(): void
// update with stale revision → conflict (409); fresh revision → revision+1
public function testMakeDefaultMovesTheMarker(): void
// old default_marker NULL, new 1; defaultFor() after forget() returns new uuid
public function testArchiveRefusesDefaultAndStockedLocations(): void
// archive default → 409; location with a level row quantity 3 → 409; empty non-default → archived
public function testUnarchiveRestoresActive(): void
public function testUnitsHeldSumsLevelsAtTheLocation(): void
public function testResolveActiveRejectsArchivedAndForeignLocations(): void
// archived → ValidationException field 'location_uuid'; other tenant's uuid → NotFoundException
public function testRestockDestinationFallsBackToDefaultForArchived(): void
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Integration/Inventory/StockLocationServiceTest.php` → FAIL.
- [ ] **Step 3: Implement** the three classes; tenant comes from the existing `CommerceTenantResolution`/tenant resolver the other services use (`$this->tenants->tenantUuid($context)`). Conflict errors use the same exception the existing revision-guarded services throw (follow `CatalogService` update's stale-revision path).
- [ ] **Step 4: Run** → PASS; also `vendor/bin/phpunit tests/Integration/ServiceProviderWiringTest.php` → PASS.
- [ ] **Step 5: Commit** — `feat(inventory): stock locations and default resolution`.

---

### Task 4: Location-aware `StockRepository` (levels, adoption, drift contract)

**Files:**
- Modify: `src/Inventory/StockRepository.php`
- Modify: `src/Inventory/InventoryService.php` (`adjust` gains location)
- Modify: `src/CommerceServiceProvider.php:1120` `makeStockRepository`, `:1127` `makeInventoryService`
- Test: `tests/Integration/Inventory/StockLocationLevelsTest.php`

**Interfaces:**
- Consumes: `StockWriteScope::run/abort`, `StockLocationResolver::defaultFor/freshDefaultFor/resolveActive`.
- Produces (all appended-optional; existing signatures otherwise unchanged):
  - constructor: `__construct(?StorefrontCatalogChangeDispatcher $catalogEvents = null, ?StockLocationResolver $locations = null)` (null → `new StockLocationResolver(new StockLocationRepository())`).
  - `ensureRow(ctx, $tenant, $variantUuid, bool $tracked): void` — also creates the default-location level row (quantity 0) for tracked variants (§7.2).
  - `decrement(ctx, $tenant, $variantUuid, int $quantity, ?string $locationUuid = null): bool`
  - `increment(ctx, $tenant, $variantUuid, int $quantity, ?string $locationUuid = null): void`
  - `incrementChecked(ctx, $tenant, $variantUuid, int $quantity, ?string $locationUuid = null): bool`
  - `quantity(ctx, $tenant, $variantUuid, ?string $locationUuid = null): int` — null = total (unchanged).
  - `recordMovement(ctx, $tenant, $variantUuid, int $delta, string $reason, ?string $referenceUuid = null, ?string $locationUuid = null): void` — null → default.
  - `levels(ctx, string $tenant, string $variantUuid): list<array{location_uuid: string, quantity: int}>` ordered by location code.
  - `levelsForVariants(ctx, string $tenant, list<string> $variantUuids): array<string, list<array{location_uuid: string, quantity: int}>>`
  - `moveLevel(ctx, string $tenant, string $variantUuid, int $quantity, string $from, string $to): bool` — level-only move for transfers (Task 7); total untouched; `false` when `from` short.
  - `InventoryService::adjustAt(ApplicationContext $context, string $variantUuid, int $delta, string $reason = 'adjustment', ?string $reference = null, ?string $locationUuid = null): array{quantity: int, location_quantity: int, location_uuid: string}` — `quantity` is the **total**.
  - `InventoryService::adjust(ctx, $variantUuid, int $delta, string $reason = 'adjustment', ?string $reference = null, ?string $locationUuid = null): int` — delegates to `adjustAt()` and returns its `quantity` (unchanged meaning for existing callers).

Algorithms (spec §7.1, §7.3): `decrement` = `StockWriteScope::run` { adopt; guarded level `-=` (0 rows → `abort(false)`); guarded total `-=` (0 rows → log warning `commerce.stock.drift` with tenant/variant/location, `abort(false)`); `captureStockChanged` }. Adoption = cheap existence check; else `SELECT … FROM commerce_stock WHERE tenant_uuid=? AND variant_uuid=? FOR UPDATE` (pgsql/mysql), re-check levels with a locking read (` FOR UPDATE` on the levels select), then insert one level at `freshDefaultFor()` with quantity = locked total. Level-row creation for increments uses the Global-Constraints duplicate handling.

- [ ] **Step 1: Write the failing tests**

```php
public function testEnsureRowSeedsDefaultLevelForTrackedOnly(): void
public function testDecrementAtLocationGuardsTheLocationNotJustTheTotal(): void
// default 5, WH1 0 (total 5): decrement(…, 1, WH1) === false; total still 5; default still 5
public function testIncrementAtNewLocationCreatesLevelAndRaisesTotal(): void
// increment 3 at WH1 → levels {MAIN:0, WH1:3}, total 3
public function testNullLocationKeepsSingleLocationBehaviour(): void
// existing StockTest scenarios via null location: same results as before
public function testDriftPassesSilentlyWhenBothChecksPass(): void
// total 10, levels sum 5 (MAIN 5, set total directly): decrement 1 at MAIN → true, no warning logged
public function testDriftRefusesAndWarnsWhenTotalShortButLocationCovers(): void
// level MAIN 100, total set to 2: decrement 3 → false; MAIN still 100; total 2; one drift warning
public function testLocationShortRefusesWithoutWarning(): void
public function testAdoptionCreatesOneDefaultLevelForUnlevelledStock(): void
// delete the level rows of a tracked variant with total 6; decrement 1 → true; levels {MAIN:5}
public function testAdjustNegativeAtLocationWithNoRowIs422(): void   // Review Focus 2
// adjust(-1, location WH1 where no level row) → ValidationException 'quantity'; no row created
public function testRecordMovementStampsLocation(): void
public function testAdjustAtReturnsTotalAndLocationQuantity(): void
```

- [ ] **Step 2: Run** `vendor/bin/phpunit tests/Integration/Inventory/StockLocationLevelsTest.php` → FAIL.
- [ ] **Step 3: Implement** the methods above.
- [ ] **Step 4: Run** the new test → PASS.
- [ ] **Step 5: Run the whole suite** `vendor/bin/phpunit`. For any failure caused by a fixture that writes `commerce_stock` directly after seeding through `StockRepository` (spec §7.3; known: `DraftFinalizationTest::setStock()`, `LeaseAwareExpiryTest:468`, `AdminOrderCancelGuardTest:315`, `ReportTenancyTest:521`), change only the fixture so it seeds through `StockRepository`/`InventoryService`. Do not change any production assertion. Re-run → PASS.
- [ ] **Step 6: Commit** — `feat(inventory): per-location stock levels in StockRepository`.

---

### Task 5: Restock to the claimed location

**Files:**
- Modify: `src/Inventory/StockRepository.php` (add `restock`)
- Modify: `src/Orders/ExpiryService.php:158-176`, `src/Http/Admin/AdminOrderController.php:583-600` (`releaseStock`), `src/Orders/Refunds/RefundService.php:776-803`
- Test: `tests/Integration/Inventory/RestockLocationTest.php`

**Interfaces:**
- Consumes: `StockLocationResolver::restockDestination`, Task 4 methods.
- Produces: `StockRepository::restock(ApplicationContext $c, string $tenant, string $variantUuid, int $quantity, ?string $lineLocationUuid, string $reason, string $referenceUuid, bool $checked = false): bool` — resolves destination, increments (checked or not), records the movement at the **actual** destination; returns `false` only when `$checked` and the checked increment failed. The three call sites replace their `increment`/`incrementChecked` + `recordMovement` pairs with one `restock()` call, passing `$line['stock_location_uuid'] ?? null`. Refund keeps its `trackedState` null/false handling and `ConcurrentRefundException` on `false`.

- [ ] **Step 1: Write the failing tests**

```php
public function testExpiryReleasesToTheLineLocation(): void
// pending order line claimed at WH1 (stamp stock_location_uuid=WH1), expire → WH1 +qty, MAIN unchanged
public function testAdminCancelReleasesToTheLineLocation(): void
public function testRefundRestockReturnsToTheLineLocation(): void
public function testRestockAfterDefaultChangeStillUsesStampedLocation(): void
// line stamped MAIN, default moved to WH1, refund restock → MAIN
public function testRestockToArchivedLocationFallsBackToDefaultAndRecordsIt(): void
// line at WH2 (archived after emptying) → default +qty; movement.location_uuid = default
```

- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** the new test + `tests/Integration/Orders tests/Integration/Refunds tests/Integration/Http/AdminOrderCancelGuardTest.php` → PASS.
- [ ] **Step 5: Commit** — `feat(inventory): restock returns stock to the claimed location`.

---

### Task 6: Claims from a location — draft orders and checkout

**Files:**
- Modify: `src/Http/DTOs/CreateDraftOrderData.php`, `src/Http/DTOs/UpdateDraftOrderData.php` (add `#[Rule('string')] public readonly ?string $stock_location_uuid = null`)
- Modify: `src/Orders/DraftOrderService.php` (`create` :221, `update` :294 — validate via `resolveActive(..., field: 'stock_location_uuid')`, persist on the order row)
- Modify: `src/Orders/DraftFinalizationService.php` (`claimStock` :782 and movements :308 — resolve once with `resolveActive($order['stock_location_uuid'] ?? null, 'stock_location_uuid')`, pass to `decrement`/`recordMovement`, `available` = `quantity(..., $location)`, stamp `stock_location_uuid` on each tracked line in `lineChanges` :828)
- Modify: `src/Orders/CheckoutService.php:343-372` (resolve `defaultFor()` once; pass to `decrement`/`recordMovement`; put `stock_location_uuid` on the order array and each tracked line)
- Modify: `src/Orders/OrderRepository.php` `orderLineRow` :646 (+ `'stock_location_uuid' => $line['stock_location_uuid'] ?? null`) and the order insert map
- Modify: `src/Http/Admin/DraftOrderProjection.php`, `src/Http/Admin/OrderProjection.php` (additive `stock_location_uuid`)
- Test: `tests/Integration/Orders/DraftLocationClaimTest.php`, extend `tests/Integration/Orders/CheckoutTest.php`

**Interfaces:**
- Consumes: Task 3 resolver, Task 4 `decrement/recordMovement/quantity` with location.

- [ ] **Step 1: Write the failing tests**

```php
public function testDraftCreateAcceptsAndProjectsStockLocation(): void
public function testDraftRejectsArchivedOrForeignLocation(): void
public function testFinalizeClaimsFromTheDraftLocationAndStampsLines(): void
// WH1 5, MAIN 0; draft at WH1 qty 2 → finalize ok; WH1 3; lines.stock_location_uuid = WH1
public function testFinalizeShortAtLocationReportsLocationAvailable(): void
// MAIN 10, WH1 1, draft at WH1 qty 2 → DraftConflictException, conflict.available === 1, nothing claimed
public function testFinalizeRefusesLocationArchivedAfterDraftCreation(): void   // Review Focus 1
// draft at WH1, empty+archive WH1, finalize → ValidationException field 'stock_location_uuid'
public function testDraftWithoutLocationClaimsFromDefault(): void
// CheckoutTest:
public function testCheckoutClaimsFromDefaultAndStampsOrderAndLines(): void
```

- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** new tests + `vendor/bin/phpunit tests/Integration/Orders tests/Integration/Http/AdminOrderDraftApiTest.php` → PASS.
- [ ] **Step 5: Commit** — `feat(orders): claim stock from a chosen location`.

---

### Task 7: Idempotent transfers

**Files:**
- Create: `src/Inventory/StockTransferRepository.php`
- Create: `src/Events/StockTransferred.php` (mirror `src/Events/StockAdjusted.php`: `final class … extends BaseEvent`, `public readonly array $payload`)
- Modify: `src/Inventory/InventoryService.php` (add `transfer`; constructor appends `?StockLocationResolver $locations = null, ?StockTransferRepository $transfers = null`)
- Modify: `src/CommerceServiceProvider.php` (factory for the repository; `makeInventoryService`)
- Test: `tests/Integration/Inventory/StockTransferTest.php`

**Interfaces:**
- Consumes: `StockRepository::moveLevel`, `recordMovement`, `StockLocationResolver::resolveActive`, `StockWriteScope`.
- Produces:
  - `StockTransferRepository::claimOrReplay(ApplicationContext $c, string $tenant, string $idempotencyKey, string $requestHash, array $row): array{state: 'fresh'|'replay'|'mismatch', transfer: array<string,mixed>}` — same shape and catch rules as `DraftAttemptRepository::claimOrReplay`, re-read with a locking read.
  - `StockTransferRepository::find(ctx, string $tenant, string $uuid): ?array`
  - `InventoryService::transfer(ApplicationContext $context, string $from, string $to, array $lines, string $idempotencyKey, ?string $reference = null): array{transfer: array<string,mixed>, replayed: bool}` — normalize lines (sum duplicates, sort by `variant_uuid`), hash = sha256 of `json_encode(['from'=>…, 'to'=>…, 'lines'=>…])`; inside `db($context)->transaction()`: claim ledger first (replay → return stored, move nothing; mismatch → 409), validate (from≠to → `ValidationException` 'to'; destination archived; source may be archived per §6.1; untracked variant / qty ≤ 0 / empty → 'lines'), `moveLevel` per line collecting shortages (any short → `ValidationException` 'lines' with per-line `{variant_uuid, requested, available}`; transaction rolls back incl. ledger row), two movements per line with `reference_uuid` = transfer uuid; `db()->afterCommit()` dispatches `StockTransferred` via `EventService` (pattern `OrderFulfillmentService::dispatch`).

- [ ] **Step 1: Write the failing tests**

```php
public function testTransferMovesBetweenLocationsAndKeepsTotal(): void
// MAIN 10 → WH1 4: MAIN 6, WH1 4, total 10, two movements (transfer_out MAIN -4, transfer_in WH1 +4)
public function testShortLineFailsWholeTransferAndWritesNoLedger(): void
public function testReplayWithSameKeyMovesNothing(): void
// second call same key+body → replayed true, same transfer uuid, levels unchanged
public function testSameKeyDifferentBodyIsConflict(): void
public function testDuplicateVariantLinesAreMergedAndOrderInsensitive(): void   // Review Focus 4
// [{A,2},{A,3}] moves 5; retry with [{A,3},{A,2}] same key → replay
public function testRejectsSameLocationAndUntrackedVariant(): void              // Review Focus 5
public function testArchivedSourceCanBeDrainedButArchivedDestinationRefused(): void
public function testStockTransferredDispatchedAfterCommitOnly(): void
// failing transfer dispatches nothing; successful one dispatches once with payload keys
// transfer_uuid, tenant_uuid, from, to, lines, reference
public function testTransferDoesNotFireStorefrontStockChanged(): void
```

- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** — `feat(inventory): idempotent stock transfers`.

---

### Task 8: Admin API

**Files:**
- Create: `src/Http/Admin/AdminStockLocationController.php` (`index`, `store`, `show`, `update`, `makeDefault`, `archive`, `unarchive`)
- Create: `src/Http/DTOs/CreateStockLocationData.php` (`name` required ≤120, `code` required ≤32, `kind` in store|warehouse|other default `store`, `address` ?array), `UpdateStockLocationData.php` (`revision` required int; `name`/`code`/`kind`/`address` optional), `StockTransferData.php` (`from`, `to`, `idempotency_key` required ≤64, `reference` ?string ≤64, `lines` required array), `StockMovementListQuery.php` (`variant_uuid`, `location_uuid`, `reason`, `from`, `to` dates, `page`, `per_page`), `StockLocationListQuery.php` (`status`, `page`, `per_page`)
- Create: `src/Inventory/StockMovementRepository.php` — `paginate(ctx, string $tenant, array $filters, int $page, int $perPage): array{items: list<array>, total: int}`, newest first
- Modify: `src/Http/DTOs/StockAdjustmentData.php` (+ `?string $location_uuid = null`), `src/Http/DTOs/StockReportQuery.php` (+ `?string $location_uuid = null`)
- Modify: `src/Http/Admin/AdminStockController.php` (`adjust` passes location, response adds `location_uuid`, `location_quantity`; add `transfer` (201 fresh / 200 replay), `showTransfer`, `movements`)
- Modify: `src/Reports/StockReportRepository.php` `paginate(..., ?string $locationUuid = null)` — when set, INNER JOIN `commerce_stock_levels` on that location and apply threshold to the level quantity; `src/Http/Admin/AdminReportController.php:258` passes it
- Modify: `src/Catalog/CatalogService.php:1112` `stockForProduct` — add `locations` per variant from `levelsForVariants`
- Modify: `src/Http/Routing/AdminRouteCatalog.php:177` — add entries (domain `inventory`): `locations.index` GET `/locations` view json; `locations.store` POST `/locations` manage json; `locations.show` GET `/locations/{uuid}` view json; `locations.update` PATCH `/locations/{uuid}` manage json; `locations.default` POST `/locations/{uuid}/default` manage unusual; `locations.archive` POST `/locations/{uuid}/archive` manage unusual; `locations.unarchive` POST `/locations/{uuid}/unarchive` manage unusual; `stock.transfer` POST `/stock/transfers` manage unusual; `stock.transfers.show` GET `/stock/transfers/{uuid}` view json; `stock.movements` GET `/stock/movements` view json. Register `/stock/transfers` and `/stock/movements` **before** `/stock/{variantUuid}/adjust` if the router matches in order.
- Modify: `src/CommerceServiceProvider.php` (controller factories)
- Test: `tests/Integration/Http/StockLocationEndpointTest.php`, extend `tests/Integration/Http/StockReportEndpointTest.php`, `tests/Integration/Http/AdminProductReadEndpointsTest.php`

- [ ] **Step 1: Write the failing tests** (through `CommerceRouterTestCase`)

```php
public function testLocationCrudLifecycle(): void
// POST → 201 {uuid, code 'WH1', status 'active', is_default false, revision 0};
// PATCH stale revision → 409; POST /default → is_default true; archive default → 409
public function testAdjustWithLocationReturnsBothQuantities(): void
// response data: variant_uuid, quantity (total), location_uuid, location_quantity
public function testAdjustWithoutLocationResponseIsUnchangedPlusAdditiveKeys(): void
public function testTransferEndpointCreatesThenReplays(): void
// first 201, second identical 200 with same data.uuid
public function testMovementsEndpointFiltersByLocationAndVariant(): void
public function testProductStockIncludesLocationsBreakdown(): void
public function testStockReportLocationFilterExcludesNeverStockedVariants(): void
// variant stocked only at MAIN not listed for ?location_uuid=WH1; WH1 level 0 listed as out of stock
public function testNewRoutesRequireInventoryPermissions(): void
public function testRestrictedMountWithoutNewKeysDoesNotExposeThem(): void
```

- [ ] **Step 2: Run** → FAIL. **Step 3: Implement** (OpenAPI attributes per existing controllers). **Step 4: Run** new tests + `vendor/bin/phpunit tests/Integration/Http` → PASS.
- [ ] **Step 5: Commit** — `feat(http): stock location, transfer and movement admin endpoints`.

---

### Task 9: Diagnostics and tenant adoption

**Files:**
- Create: `src/Inventory/StockIntegrityScanner.php` — `levelDrift(ctx): list<array{tenant_uuid, variant_uuid, total, levels_sum}>`, `orphanLevels(ctx): list<array>`, `stockOnArchivedLocations(ctx): list<array>`, `tenantsWithoutDefault(ctx): list<string>` (all cross-tenant, deterministic order)
- Modify: `src/Support/DiagnosticsReport.php` (add a `stock_locations` section using the scanner)
- Modify: `src/Tenancy/TenantAdopter.php` (before moving rows: if sentinel has `commerce_stock_locations` rows and the target tenant already has any → throw the adopter's existing refusal exception with message `Commerce tenancy adoption refused: both the sentinel store and the target tenant have stock locations.`)
- Test: `tests/Integration/Inventory/StockIntegrityScannerTest.php`, extend `tests/Integration/Tenancy/TenantAdopterTest.php`, `tests/Integration/Tenancy/TenantScopingTest.php` (purge removes the three new tables' rows)

- [ ] **Step 1: Write the failing tests** — one per scanner method with a seeded defect and a clean install returning `[]`; `testAdoptionRefusedWhenBothHaveLocations`; `testAdoptionMovesSentinelLocationsWhenTargetHasNone`; `testPurgeRemovesLocationLevelAndTransferRows`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** + `vendor/bin/phpunit tests/Integration/Tenancy tests/Integration/Console` → PASS.
- [ ] **Step 5: Commit** — `feat(inventory): stock location diagnostics and tenancy adoption guard`.

---

### Task 10: PostgreSQL race lane

**Files:**
- Create: `tests/Integration/Inventory/StockLocationRaceTest.php`
- Create: `tests/Integration/Inventory/fixtures/stock_location_race_child.php` — same argv contract and stdout JSON shape as `tests/Integration/Orders/fixtures/draft_finalization_race_child.php`; actions `hold_decrement`, `hold_transfer`, `hold_adopt`, `change_default` (each: begin, do the action, sleep `args.sleepMs`, commit)
- Reuse helpers by copying the pgsql lane block from `DraftFinalizationTest` (`pgConfig`, `migratedConnection`, `pgsqlContext`, `launchRaceChild`, `collectRaceChild`, purge) into a small trait `tests/Support/PgsqlRaceLane.php` used by this test (do not refactor the existing test).

Each test starts with `if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') { self::markTestSkipped('Requires a PostgreSQL test lane.'); }`.

- [ ] **Step 1: Write the tests**

```php
public function testConcurrentClaimsAtOneLocationNeverOversell(): void
// WH1 1; child hold_decrement 1 at WH1; parent decrement 1 at WH1 → exactly one true; WH1 0; total consistent
public function testTransferRacingSaleAtSource(): void
// WH1 3; child hold_transfer 3 WH1→MAIN; parent decrement 1 at WH1 → parent false; WH1 0, MAIN +3
public function testOppositeTransfersBothComplete(): void
// [A,B] MAIN→WH1 vs [B,A] WH1→MAIN; both finish (deadlock retry tolerated); totals unchanged; sums == totals
public function testConcurrentSameKeyTransfersMoveStockOnce(): void
public function testAdoptionRaceWithStableDefaultCreatesExactlyOneLevel(): void
// tracked variant, total 6, level rows deleted, default MAIN never changes;
// child hold_adopt (increment +1 at default) and parent increment +1 at default, concurrently.
// Both writes target MAIN, so exactly one level row may exist: assert 1 row, MAIN = 8, total = 8.
public function testAdoptionRaceAcrossDefaultChangeAdoptsOpeningBalanceOnce(): void
// same seed (total 6, no levels, WH1 exists and is empty); child hold_adopt increments +1 at
// the default while a second child change_default moves the default to WH1, then the parent
// increments +1 at the (now possibly different) default. The two writes may legitimately land
// on different locations, so do NOT assert a row count. Assert instead:
//   - total === 8 and SUM(levels) === total (a double adoption would give SUM 14);
//   - the opening balance 6 is held by exactly one location: exactly one level row has
//     quantity >= 6, and the remaining rows sum to the increments that landed elsewhere;
//   - both increments succeeded (each child/parent reports ok).
```

- [ ] **Step 2: Run** `COMMERCE_TEST_DB_DRIVER=pgsql vendor/bin/phpunit tests/Integration/Inventory/StockLocationRaceTest.php` → PASS (fix production code, not the test, if a race is found). Also confirm SQLite lane: `vendor/bin/phpunit tests/Integration/Inventory/StockLocationRaceTest.php` → 5 skipped.
- [ ] **Step 3: Commit** — `test(inventory): PostgreSQL race coverage for stock locations`.

---

### Task 11: Docs and release

**Files:**
- Modify: `CHANGELOG.md` (1.15.0 — Added: locations, levels, transfers, movements endpoint, location filters; Changed: additive response keys; Migration: 024 backfill note; Notes: storefront still claims from default, cart reads total)
- Modify: `docs/woocommerce-migration-comparison.md` (multi-location inventory supported; storefront allocation not)
- Modify: `README.md` (inventory section: locations, transfers, idempotency key)
- Modify: `composer.json` version if the repo pins one

- [ ] **Step 1:** Update the docs.
- [ ] **Step 2:** Full verification — `vendor/bin/phpunit` → PASS; `COMMERCE_TEST_DB_DRIVER=pgsql vendor/bin/phpunit` → PASS; `composer phpcs` → no errors; `composer analyze` → no errors.
- [ ] **Step 3: Commit** — `chore(release): 1.15.0 — stock locations`.
