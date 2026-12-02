<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Database\Exceptions\SerializationFailureException;
use Glueful\Extensions\Commerce\Catalog\StorefrontCatalogChangeDispatcher;
use Glueful\Extensions\Commerce\Events\StorefrontCatalogChanged;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Helpers\Utils;
use Glueful\Validation\ValidationException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The single write chokepoint for `commerce_stock.quantity` and
 * `commerce_stock_levels.quantity` -- every stock mutation in this codebase
 * (direct operator/seller adjustment via
 * {@see \Glueful\Extensions\Commerce\Inventory\InventoryService::adjust()},
 * checkout decrement, and refund/cancel/expiry restock) lands here, never
 * on a raw table write of its own. `$catalogEvents` (Slice-2 Task 1, design
 * spec §9) is an APPENDED OPTIONAL collaborator -- the SAME "every
 * pre-existing direct-construction call site (tests included) stays
 * source-compatible" convention this codebase uses throughout -- backing
 * {@see self::captureStockChanged()} ONLY. This is deliberately the
 * `StorefrontCatalogChanged(reason: stock.changed)` insertion point rather
 * than each individual caller: every caller above reaches quantity changes
 * exclusively through {@see self::decrement()}/{@see self::increment()}/
 * {@see self::incrementChecked()}, so instrumenting them here is the one
 * chokepoint a future caller cannot bypass by construction, unlike
 * per-caller capture.
 *
 * Stock locations (spec §7.1-§7.3; `$locations`/`$logger` are appended
 * optional collaborators under the same convention). A tracked variant's
 * stock is held per location in `commerce_stock_levels`, under the tenant
 * total in `commerce_stock`:
 * - Every claim is bounded by BOTH the location's level and the total. The
 *   invariant total = SUM(levels) is verified by diagnostics, not on each
 *   write, so drift is not blanket-rejected: a decrement is refused (and
 *   `commerce.stock.drift` logged) only when the level covers it but the
 *   total does not.
 * - A `null` location means the tenant's default location; `quantity()`
 *   with `null` keeps meaning the tenant total.
 * - Untracked variants have no level rows and keep their total-only
 *   behaviour.
 * - A tracked row with no level rows at all is adopted on its next write
 *   (see {@see self::adopt()}).
 * - Each multi-statement write runs in {@see StockWriteScope::run()}, so a
 *   refused write undoes its own partial work and retryable failures
 *   propagate to the outermost transaction. Lock order: a receipt at an
 *   explicit location first share-locks that location row (spec §7.6), then,
 *   within a variant, level row(s) before the total row (adoption is the one
 *   exception, see {@see self::adopt()}). Claims take no location lock.
 */
final class StockRepository
{
    private const DRIFT_LOG_MESSAGE = 'commerce.stock.drift';

    private StockLocationResolver $locations;
    private LoggerInterface $logger;

    public function __construct(
        private ?StorefrontCatalogChangeDispatcher $catalogEvents = null,
        ?StockLocationResolver $locations = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->locations = $locations ?? new StockLocationResolver(new StockLocationRepository());
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Creates the variant's stock row and, for a tracked variant, its
     * default-location level row (quantity 0) so it never needs adoption.
     * An idempotent duplicate (row already present) gets no level row here:
     * a pre-existing unlevelled balance is left to adoption, which carries the
     * total over; an empty level would hide it.
     */
    public function ensureRow(ApplicationContext $context, string $tenant, string $variantUuid, bool $tracked): void
    {
        try {
            db($context)->table('commerce_stock')->insert([
                'uuid' => Utils::generateNanoID(),
                'tenant_uuid' => $tenant,
                'variant_uuid' => $variantUuid,
                'quantity' => 0,
                'tracked' => $tracked ? 1 : 0,
            ]);
        } catch (\Throwable $e) {
            // Suppress only a verified idempotent duplicate. Any unrelated database
            // failure must abort catalog creation rather than turning the variant into
            // an implicitly-untracked, unlimited-stock item.
            $existing = $this->trackedState($context, $tenant, $variantUuid);
            if ($existing === null) {
                throw $e;
            }
            if ($existing !== $tracked) {
                throw new \RuntimeException('Existing stock tracking mode does not match the variant.', 0, $e);
            }

            return;
        }

        if ($tracked) {
            $this->createLevel($context, $tenant, $variantUuid, $this->locations->defaultFor($context, $tenant), 0);
        }
    }

    /**
     * Claims `$quantity` at the location (null = default) and from the total.
     * `false` when the location is short (no warning) or when the location
     * covers it but the total does not (drift: `commerce.stock.drift` is
     * logged); either way nothing is written. An untracked or missing stock
     * row is `false` at once, with no locking read.
     */
    public function decrement(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        ?string $locationUuid = null
    ): bool {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Quantity must be greater than zero.');
        }

        // An untracked (or missing) row can never be claimed. Decided by a plain read,
        // before any scope or locking read: adoption's `FOR UPDATE` on the stock row
        // would otherwise run first and block other writers of the row for nothing.
        // (The scope's undo would release it: PostgreSQL and MySQL 5.7/8.0 both drop
        // row locks taken after a savepoint on ROLLBACK TO SAVEPOINT, measured.)
        if ($this->trackedState($context, $tenant, $variantUuid) !== true) {
            return false;
        }

        return (bool) StockWriteScope::run($context, function () use (
            $context,
            $tenant,
            $variantUuid,
            $quantity,
            $locationUuid
        ): bool {
            $this->adopt($context, $tenant, $variantUuid);
            $location = $locationUuid ?? $this->locations->defaultFor($context, $tenant);

            if ($this->takeFromLevel($context, $tenant, $variantUuid, $location, $quantity) === 0) {
                StockWriteScope::abort(false);
            }

            // Portability: `tracked` is a genuine boolean column (migrations/002) — bind it as a
            // parameter rather than a literal `1` (see StockReportRepository's docblock for why a
            // literal integer comparison against a boolean column fails on PostgreSQL with
            // "operator does not exist: boolean = integer", even though it compiles fine on
            // SQLite/MySQL's integer-affinity booleans).
            $affected = db($context)->table('commerce_stock')->executeModification(
                <<<'SQL'
UPDATE commerce_stock
SET quantity = quantity - ?, updated_at = ?
WHERE tenant_uuid = ? AND variant_uuid = ? AND tracked = ? AND quantity >= ?
SQL,
                [
                    $quantity,
                    $this->now($context),
                    $tenant,
                    $variantUuid,
                    true,
                    $quantity,
                ]
            );

            if ($affected === 0) {
                // The location had stock the total says the tenant lacks (spec §7.1).
                $this->logger->warning(self::DRIFT_LOG_MESSAGE, [
                    'tenant_uuid' => $tenant,
                    'variant_uuid' => $variantUuid,
                    'location_uuid' => $location,
                ]);
                StockWriteScope::abort(false);
            }

            $this->captureStockChanged($context, $tenant, $variantUuid);

            return true;
        });
    }

    /**
     * Adds `$quantity` at the location (null = default; an unknown or archived
     * location is a 422 on `location_uuid`) and to the total. A missing stock
     * row stays a silent no-op and an untracked variant only has its total
     * raised, exactly as before levels. An explicit location is checked under a
     * shared lock ({@see StockLocationResolver::resolveReceipt()}).
     */
    public function increment(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        ?string $locationUuid = null
    ): void {
        $this->add($context, $tenant, $variantUuid, $quantity, $locationUuid, false, false);
    }

    /**
     * {@see self::increment()} at a location the caller has ALREADY resolved
     * with {@see StockLocationResolver::resolveReceipt()} inside the same open
     * transaction, so it is active and share-locked until commit; it is not
     * resolved again. For {@see InventoryService::adjustAt()}, which needs the
     * resolved location itself.
     *
     * @internal
     */
    public function incrementAtResolvedLocation(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        string $resolvedLocationUuid
    ): void {
        $this->add($context, $tenant, $variantUuid, $quantity, $resolvedLocationUuid, false, true);
    }

    /**
     * Affected-row-checked increment: only succeeds while the row still exists and is
     * tracked. Used by refund restocking so a stock row disappearing (or losing tracking)
     * between validation and completion aborts the refund instead of silently no-op'ing.
     * The location is handled as in {@see self::increment()}.
     */
    public function incrementChecked(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        ?string $locationUuid = null
    ): bool {
        return $this->add($context, $tenant, $variantUuid, $quantity, $locationUuid, true, false);
    }

    /**
     * Level-only move between two locations of one variant (transfers): the
     * total is untouched, so no `stock.changed` is captured. `false` when
     * `$from` holds less than `$quantity`; nothing is written then. The caller
     * validates both locations.
     */
    public function moveLevel(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        string $from,
        string $to
    ): bool {
        return $this->moveLevelOrShortage($context, $tenant, $variantUuid, $quantity, $from, $to) === null;
    }

    /**
     * {@see self::moveLevel()} that reports a shortage: `null` once moved,
     * otherwise what `$from` held when the move was refused, and nothing is
     * written. That figure is read with a locking (current) read inside this
     * move's own savepoint, after lazy adoption (§7.3) and before the undo, so
     * it is the value the refusal was decided on: for an unadopted variant the
     * default holds the whole total and any other location 0, and on MySQL
     * REPEATABLE READ it is never an older snapshot.
     */
    public function moveLevelOrShortage(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        string $from,
        string $to
    ): ?int {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Quantity must be greater than zero.');
        }
        if ($from === $to) {
            throw new \InvalidArgumentException('A stock move needs two different locations.');
        }

        /** @var int|null */
        return StockWriteScope::run($context, function () use (
            $context,
            $tenant,
            $variantUuid,
            $quantity,
            $from,
            $to
        ): ?int {
            $this->adopt($context, $tenant, $variantUuid);

            if ($this->takeFromLevel($context, $tenant, $variantUuid, $from, $quantity) === 0) {
                $held = $this->levelRow($context, $tenant, $variantUuid, $from, true);
                StockWriteScope::abort($held === null ? 0 : (int) $held['quantity']);
            }
            $this->addToLevel($context, $tenant, $variantUuid, $to, $quantity);

            return null;
        });
    }

    public function isTracked(ApplicationContext $context, string $tenant, string $variantUuid): bool
    {
        $row = db($context)->table('commerce_stock')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', $variantUuid)
            ->first();

        return $row !== null && (int) ($row['tracked'] ?? 0) === 1;
    }

    /**
     * Distinguishes "row missing" from "row exists but untracked" — `isTracked()` collapses
     * both to `false`, which is safe for callers that only ever skip on either outcome. Refund
     * restocking needs the distinction: a missing row is an integrity violation (the variant's
     * stock record disappeared between validation and completion), while `tracked = false` is a
     * legitimate, unchanged no-op (mirrors cancel()'s releaseStock).
     *
     * @return bool|null null when no stock row exists for this tenant/variant.
     */
    public function trackedState(ApplicationContext $context, string $tenant, string $variantUuid): ?bool
    {
        $row = db($context)->table('commerce_stock')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', $variantUuid)
            ->first();

        return $row === null ? null : (int) ($row['tracked'] ?? 0) === 1;
    }

    /**
     * `null` = the tenant total (unchanged meaning for every existing reader);
     * a location = that location's level, 0 when it has no row.
     */
    public function quantity(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        ?string $locationUuid = null
    ): int {
        if ($locationUuid !== null) {
            $level = $this->levelRow($context, $tenant, $variantUuid, $locationUuid, false);

            return $level === null ? 0 : (int) $level['quantity'];
        }

        $row = db($context)->table('commerce_stock')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', $variantUuid)
            ->first();

        return $row === null ? 0 : (int) ($row['quantity'] ?? 0);
    }

    /**
     * What a {@see self::decrement()} at `$locationUuid` could actually take
     * right now, for reporting "available" in a short-stock conflict.
     *
     * Not the raw level: a refused decrement undoes its own lazy adoption
     * (§7.3), so an unadopted variant's level reads 0 afterwards although its
     * legacy balance is claimable at the default; and under drift (§7.1) a claim
     * is bounded by BOTH the level and the tenant total, so a level above the
     * total overstates it. Therefore:
     *  - no level rows (unadopted/untracked): the total when `$locationUuid` is
     *    the tenant default (where adoption would place it), otherwise 0;
     *  - otherwise `min(level at the location, total)`.
     *
     * A read of stock: never adopts, writes no stock or level row, takes no
     * lock. For an unadopted variant it compares against the tenant default via
     * {@see StockLocationResolver::defaultFor()}, which may lazily create the
     * default location when the tenant has none. Callers that need the answer
     * to agree with a claim run it in the claim's own transaction.
     */
    public function claimableAt(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        string $locationUuid
    ): int {
        $total = $this->quantity($context, $tenant, $variantUuid);

        $levels = $this->levels($context, $tenant, $variantUuid);
        if ($levels === []) {
            return $locationUuid === $this->locations->defaultFor($context, $tenant) ? $total : 0;
        }

        $level = 0;
        foreach ($levels as $row) {
            if ($row['location_uuid'] === $locationUuid) {
                $level = $row['quantity'];
                break;
            }
        }

        return min($level, $total);
    }

    /**
     * Whitelisted product->variant stock read projection (single-page product
     * editor plan, Task A4): the product's variants are the FROM side,
     * `commerce_stock` LEFT-joined on `variant_uuid` (never the reverse) so a
     * variant with NO matching stock row still surfaces as one result row with
     * `tracked`/`quantity` both `null` -- the only way this query can reveal a
     * missing stock row in ONE read instead of one existence check per variant
     * (Global Constraints: "the read fails loudly"). Callers (see
     * {@see \Glueful\Extensions\Commerce\Catalog\CatalogService::stockForProduct()})
     * turn any `null` row into a thrown {@see StockIntegrityException} --
     * this repository method itself never fabricates a default and never
     * throws.
     *
     * The join carries no additional tenant predicate on `commerce_stock`
     * itself: `variant_uuid` is a globally unique NanoID (the SAME invariant
     * {@see \Glueful\Extensions\Commerce\Reports\StockReportRepository}'s class
     * docblock documents for its own three-table join), so scoping
     * `commerce_variants.tenant_uuid = ?` on the FROM side alone is sufficient.
     * Filtering `commerce_stock.tenant_uuid` in a WHERE clause instead would
     * silently turn this LEFT JOIN into an INNER JOIN, hiding exactly the
     * missing-row rows this read exists to surface.
     *
     * Selects ONLY `commerce_variants.uuid`/`commerce_stock.tracked`/
     * `commerce_stock.quantity` -- never a raw row. Ordered
     * `commerce_variants.position ASC`, then `uuid ASC` as a deterministic
     * tie-break.
     *
     * @return list<array{variant_uuid: string, tracked: ?bool, quantity: ?int}>
     */
    public function stockProjectionsForProduct(
        ApplicationContext $context,
        string $tenant,
        string $productUuid
    ): array {
        $rows = db($context)->table('commerce_variants')
            ->leftJoin('commerce_stock', 'commerce_stock.variant_uuid', '=', 'commerce_variants.uuid')
            ->select([
                'commerce_variants.uuid AS variant_uuid',
                'commerce_stock.tracked AS tracked',
                'commerce_stock.quantity AS quantity',
            ])
            ->where('commerce_variants.tenant_uuid', '=', $tenant)
            ->where('commerce_variants.product_uuid', '=', $productUuid)
            ->orderBy('commerce_variants.position', 'ASC')
            ->orderBy('commerce_variants.uuid', 'ASC')
            ->get();

        return array_map(static function (array $row): array {
            return [
                'variant_uuid' => (string) $row['variant_uuid'],
                'tracked' => $row['tracked'] === null ? null : (bool) $row['tracked'],
                'quantity' => $row['quantity'] === null ? null : (int) $row['quantity'],
            ];
        }, $rows);
    }

    /**
     * Batched sibling of {@see self::stockProjectionsForProduct()} keyed by
     * PRODUCT (admin product-list summary, 1.6.0): ONE LEFT JOIN resolving the
     * stock state of every variant belonging to any of `$productUuids`, so a
     * 25-row catalog page costs one query instead of 25.
     *
     * Same LEFT JOIN discipline and same tenant-scoping rationale as
     * {@see self::stockProjectionsForProduct()} (see its docblock): a variant
     * with NO `commerce_stock` row surfaces as `tracked: null, quantity: null`
     * -- never a fabricated `{tracked: false, quantity: 0}` -- and the caller
     * decides what that absence means. This method never throws.
     *
     * @param list<string> $productUuids
     * @return array<string,list<array{tracked: ?bool, quantity: ?int}>> keyed by product_uuid
     */
    public function stockProjectionsForProducts(
        ApplicationContext $context,
        string $tenant,
        array $productUuids
    ): array {
        if ($productUuids === []) {
            return [];
        }

        $rows = db($context)->table('commerce_variants')
            ->leftJoin('commerce_stock', 'commerce_stock.variant_uuid', '=', 'commerce_variants.uuid')
            ->select([
                'commerce_variants.product_uuid AS product_uuid',
                'commerce_stock.tracked AS tracked',
                'commerce_stock.quantity AS quantity',
            ])
            ->where('commerce_variants.tenant_uuid', '=', $tenant)
            ->whereIn('commerce_variants.product_uuid', $productUuids)
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row['product_uuid']][] = [
                'tracked' => $row['tracked'] === null ? null : (bool) $row['tracked'],
                'quantity' => $row['quantity'] === null ? null : (int) $row['quantity'],
            ];
        }

        return $grouped;
    }

    /**
     * Diagnostics-only cross-tenant integrity scan (single-page product
     * editor plan, Task A4; Global Constraints: "diagnostics report the
     * drift"): ONE LEFT JOIN across every variant in EVERY tenant --
     * `commerce_variants` LEFT JOIN `commerce_stock` on `variant_uuid` --
     * returning the exact `{tenant_uuid, product_uuid, variant_uuid}`
     * identity of every variant with no matching stock row
     * (`commerce_stock.uuid IS NULL`). Empty when the install is healthy.
     * Ordered `tenant_uuid, product_uuid, variant_uuid` (all ASC) so the
     * report is deterministic across runs. {@see \Glueful\Extensions\Commerce\Support\DiagnosticsReport}
     * is the only caller.
     *
     * @return list<array{tenant_uuid: string, product_uuid: string, variant_uuid: string}>
     */
    public function variantsMissingStock(ApplicationContext $context): array
    {
        $rows = db($context)->table('commerce_variants')
            ->leftJoin('commerce_stock', 'commerce_stock.variant_uuid', '=', 'commerce_variants.uuid')
            ->select([
                'commerce_variants.tenant_uuid AS tenant_uuid',
                'commerce_variants.product_uuid AS product_uuid',
                'commerce_variants.uuid AS variant_uuid',
            ])
            ->whereRaw('commerce_stock.uuid IS NULL')
            ->orderBy('commerce_variants.tenant_uuid', 'ASC')
            ->orderBy('commerce_variants.product_uuid', 'ASC')
            ->orderBy('commerce_variants.uuid', 'ASC')
            ->get();

        return array_map(static fn (array $row): array => [
            'tenant_uuid' => (string) $row['tenant_uuid'],
            'product_uuid' => (string) $row['product_uuid'],
            'variant_uuid' => (string) $row['variant_uuid'],
        ], $rows);
    }

    /**
     * Returns stock to the location an order line claimed it from and records
     * the movement at the ACTUAL destination. The destination is the line's
     * location while it exists and is active, otherwise the tenant default
     * (spec §7.5), so a restock never fails because a location was archived
     * after the claim. The increment and the movement are one unit: atomic when
     * called standalone, a savepoint inside the caller's transaction.
     *
     * `$checked` selects the affected-row-checked increment (refunds); the
     * result is `false` only when that checked increment failed, in which case
     * no movement is written.
     */
    public function restock(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        ?string $lineLocationUuid,
        string $reason,
        string $referenceUuid,
        bool $checked = false
    ): bool {
        return (bool) StockWriteScope::run(
            $context,
            function () use (
                $context,
                $tenant,
                $variantUuid,
                $quantity,
                $lineLocationUuid,
                $reason,
                $referenceUuid,
                $checked
            ): bool {
                // Resolved (and an explicit line location share-locked) once, here.
                $destination = $this->locations->restockDestination($context, $tenant, $lineLocationUuid);

                if (!$this->add($context, $tenant, $variantUuid, $quantity, $destination, $checked, true) && $checked) {
                    return false;
                }

                $this->recordMovement(
                    $context,
                    $tenant,
                    $variantUuid,
                    $quantity,
                    $reason,
                    $referenceUuid,
                    $destination
                );

                return true;
            }
        );
    }

    public function recordMovement(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $delta,
        string $reason,
        ?string $referenceUuid = null,
        ?string $locationUuid = null,
    ): void {
        db($context)->table('commerce_stock_movements')->insert([
            'uuid' => Utils::generateNanoID(),
            'tenant_uuid' => $tenant,
            'variant_uuid' => $variantUuid,
            'delta' => $delta,
            'reason' => $reason,
            'reference_uuid' => $referenceUuid,
            'location_uuid' => $locationUuid ?? $this->locations->defaultFor($context, $tenant),
        ]);
    }

    /**
     * Per-location breakdown of one variant, ordered by location code.
     *
     * @return list<array{location_uuid: string, quantity: int}>
     */
    public function levels(ApplicationContext $context, string $tenant, string $variantUuid): array
    {
        return $this->levelsForVariants($context, $tenant, [$variantUuid])[$variantUuid];
    }

    /**
     * Batched {@see self::levels()}: one query for a page of variants. Every
     * requested variant is a key; one without level rows (untracked, or not
     * yet adopted) maps to an empty list. A level whose location row is
     * missing is still listed (after the coded ones) rather than hidden.
     *
     * @param list<string> $variantUuids
     * @return array<string,list<array{location_uuid: string, quantity: int}>>
     */
    public function levelsForVariants(ApplicationContext $context, string $tenant, array $variantUuids): array
    {
        if ($variantUuids === []) {
            return [];
        }

        $grouped = array_fill_keys($variantUuids, []);
        $placeholders = implode(', ', array_fill(0, count($grouped), '?'));

        $rows = db($context)->table('commerce_stock_levels')->executeRaw(
            <<<SQL
SELECT l.variant_uuid AS variant_uuid, l.location_uuid AS location_uuid, l.quantity AS quantity
FROM commerce_stock_levels l
LEFT JOIN commerce_stock_locations loc ON loc.tenant_uuid = l.tenant_uuid AND loc.uuid = l.location_uuid
WHERE l.tenant_uuid = ? AND l.variant_uuid IN ({$placeholders})
ORDER BY l.variant_uuid ASC, CASE WHEN loc.code IS NULL THEN 1 ELSE 0 END ASC, loc.code ASC, l.location_uuid ASC
SQL,
            [$tenant, ...array_map('strval', array_keys($grouped))]
        );

        foreach ($rows as $row) {
            $grouped[(string) $row['variant_uuid']][] = [
                'location_uuid' => (string) $row['location_uuid'],
                'quantity' => (int) $row['quantity'],
            ];
        }

        return $grouped;
    }

    private function now(ApplicationContext $context): string
    {
        return db($context)->getDriver()->formatDateTime();
    }

    /** ` FOR UPDATE` on pgsql/mysql; SQLite already serializes writers. */
    private function lockClause(ApplicationContext $context): string
    {
        return in_array(db($context)->getDriverName(), ['pgsql', 'mysql'], true) ? ' FOR UPDATE' : '';
    }

    /**
     * Shared body of {@see self::increment()} / {@see self::incrementChecked()}.
     * `$resolved`: `$locationUuid` was already resolved with a receipt check in
     * this transaction (restock, adjustAt) and is not resolved again.
     */
    private function add(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        ?string $locationUuid,
        bool $checked,
        bool $resolved
    ): bool {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Quantity must be greater than zero.');
        }

        return (bool) StockWriteScope::run($context, function () use (
            $context,
            $tenant,
            $variantUuid,
            $quantity,
            $locationUuid,
            $checked,
            $resolved
        ): bool {
            if ($resolved && $locationUuid !== null) {
                $location = $locationUuid;
            } else {
                try {
                    // A receipt: an explicit location is share-locked until commit (§7.6).
                    $location = $this->locations->resolveReceipt($context, $tenant, $locationUuid);
                } catch (ValidationException $refusal) {
                    // Thrown by run() after the undo, never from inside the transaction.
                    StockWriteScope::refuse($refusal);
                }
            }

            $tracked = $this->trackedState($context, $tenant, $variantUuid);
            if ($tracked === null) {
                return false;
            }
            if (!$tracked) {
                // No levels for an untracked variant. increment() keeps raising its
                // total as it always has; incrementChecked() requires tracking.
                if ($checked) {
                    return false;
                }
                $changed = $this->addToTotal($context, $tenant, $variantUuid, $quantity, false) > 0;
                if ($changed) {
                    $this->captureStockChanged($context, $tenant, $variantUuid);
                }

                return $changed;
            }

            $this->adopt($context, $tenant, $variantUuid);
            $this->addToLevel($context, $tenant, $variantUuid, $location, $quantity);

            if ($this->addToTotal($context, $tenant, $variantUuid, $quantity, $checked) === 0) {
                // The row vanished or lost tracking since it was read: undo the level.
                StockWriteScope::abort(false);
            }

            $this->captureStockChanged($context, $tenant, $variantUuid);

            return true;
        });
    }

    private function addToTotal(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        bool $requireTracked
    ): int {
        // Portability: same boolean-column-vs-literal-integer rule as decrement().
        $trackedClause = $requireTracked ? ' AND tracked = ?' : '';
        $bindings = [$quantity, $this->now($context), $tenant, $variantUuid];
        if ($requireTracked) {
            $bindings[] = true;
        }

        return db($context)->table('commerce_stock')->executeModification(
            'UPDATE commerce_stock SET quantity = quantity + ?, updated_at = ? '
                . "WHERE tenant_uuid = ? AND variant_uuid = ?{$trackedClause}",
            $bindings
        );
    }

    /** Guarded level claim; returns the affected row count (0 = location short or no row). */
    private function takeFromLevel(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        string $locationUuid,
        int $quantity
    ): int {
        return db($context)->table('commerce_stock_levels')->executeModification(
            <<<'SQL'
UPDATE commerce_stock_levels
SET quantity = quantity - ?, updated_at = ?
WHERE tenant_uuid = ? AND variant_uuid = ? AND location_uuid = ? AND quantity >= ?
SQL,
            [$quantity, $this->now($context), $tenant, $variantUuid, $locationUuid, $quantity]
        );
    }

    /** Adds to the level, creating the row at `$quantity` when the location has none yet. */
    private function addToLevel(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        string $locationUuid,
        int $quantity
    ): void {
        $sql = <<<'SQL'
UPDATE commerce_stock_levels
SET quantity = quantity + ?, updated_at = ?
WHERE tenant_uuid = ? AND variant_uuid = ? AND location_uuid = ?
SQL;
        $bindings = [$quantity, $this->now($context), $tenant, $variantUuid, $locationUuid];

        if (db($context)->table('commerce_stock_levels')->executeModification($sql, $bindings) > 0) {
            return;
        }
        if ($this->createLevel($context, $tenant, $variantUuid, $locationUuid, $quantity)) {
            return;
        }
        // A concurrent writer created the row first; it now exists and is locked by us.
        if (db($context)->table('commerce_stock_levels')->executeModification($sql, $bindings) === 0) {
            throw new \LogicException('Stock level row is missing after it was created.');
        }
    }

    /**
     * Savepoint-guarded level insert (spec §7.0 duplicate handling). Returns
     * false when a concurrent writer already holds the row, re-read with a
     * locking read; rethrows a violation that is not that duplicate.
     *
     * Two scopes: the insert runs in an inner `run()`, so a duplicate is undone
     * at the inner savepoint and caught inside the outer `run()`, where the
     * re-read happens. Standalone, the outer `run()`'s framework transaction
     * therefore commits normally instead of logging "Transaction failed", and
     * the re-read runs inside it.
     */
    private function createLevel(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        string $locationUuid,
        int $quantity
    ): bool {
        $now = $this->now($context);

        return (bool) StockWriteScope::run($context, function () use (
            $context,
            $tenant,
            $variantUuid,
            $locationUuid,
            $quantity,
            $now
        ): bool {
            try {
                StockWriteScope::run($context, function () use (
                    $context,
                    $tenant,
                    $variantUuid,
                    $locationUuid,
                    $quantity,
                    $now
                ): void {
                    db($context)->table('commerce_stock_levels')->insert([
                        'uuid' => Utils::generateNanoID(),
                        'tenant_uuid' => $tenant,
                        'variant_uuid' => $variantUuid,
                        'location_uuid' => $locationUuid,
                        'quantity' => $quantity,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                });

                return true;
            } catch (ConstraintViolationException $violation) {
                // Parent class on purpose: SQLite reports a duplicate as the bare
                // constraint code (see DraftAttemptRepository). The inner savepoint is
                // already rolled back.
                if ($this->levelRow($context, $tenant, $variantUuid, $locationUuid, true) === null) {
                    throw $violation;
                }

                return false;
            }
        });
    }

    /**
     * @return array<string,mixed>|null
     */
    private function levelRow(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        string $locationUuid,
        bool $forUpdate
    ): ?array {
        $lock = $forUpdate ? $this->lockClause($context) : '';

        return db($context)->table('commerce_stock_levels')->executeRawFirst(
            'SELECT quantity FROM commerce_stock_levels '
                . "WHERE tenant_uuid = ? AND variant_uuid = ? AND location_uuid = ?{$lock}",
            [$tenant, $variantUuid, $locationUuid]
        );
    }

    private function hasLevels(ApplicationContext $context, string $tenant, string $variantUuid, bool $forUpdate): bool
    {
        $lock = $forUpdate ? $this->lockClause($context) : '';

        return db($context)->table('commerce_stock_levels')->executeRawFirst(
            'SELECT location_uuid FROM commerce_stock_levels '
                . "WHERE tenant_uuid = ? AND variant_uuid = ? LIMIT 1{$lock}",
            [$tenant, $variantUuid]
        ) !== null;
    }

    /**
     * Lazy adoption of un-levelled stock (spec §7.3): a tracked stock row with
     * no level rows at all gets one level at the default location holding the
     * whole total. Serialized per variant:
     * 1. cheap unlocked check: any level row → nothing to do;
     * 2. lock the variant's `commerce_stock` row;
     * 3. re-check levels with a locking (current) read -- on MySQL REPEATABLE
     *    READ a plain SELECT keeps the old snapshot and could miss a level a
     *    concurrent adopter just committed;
     * 4. still none: insert the opening balance at the default, read with a
     *    shared lock ({@see StockLocationResolver::freshDefaultFor()}): a current
     *    read that makeDefault must wait for, but that never blocks another
     *    variant's adopter;
     * 5. before inserting, check that this transaction's PLAIN reads see the
     *    same default ({@see StockLocationResolver::snapshotSeesDefault()}).
     *    Callers resolve a `null` location with a plain read; on MySQL
     *    REPEATABLE READ that is the transaction's first snapshot, which can
     *    predate a committed makeDefault, so the opening balance would land at
     *    the current default and the caller's own write at the replaced one (a
     *    sale then finds nothing at the old default). A mismatch throws a
     *    retryable {@see SerializationFailureException} before anything is
     *    written, and the outermost transaction replays on a fresh snapshot.
     *    Never on PostgreSQL READ COMMITTED (each statement reads fresh, and the
     *    shared lock keeps the default from moving under us).
     * This takes the total-row lock before a level row (the one exception to
     * the level-then-total order). That inversion can deadlock: an adopter
     * whose cheap check in step 1 was stale (a level row appeared meanwhile)
     * goes on to lock the total row while a normal writer holds that level and
     * waits for the same total. The database then aborts one of them with a
     * retryable deadlock, which propagates unchanged (never caught here) and is
     * replayed by the outermost transaction frame; on replay the adopter sees
     * the level and returns at step 1.
     * Callers run it inside their own {@see StockWriteScope::run()}.
     */
    private function adopt(ApplicationContext $context, string $tenant, string $variantUuid): void
    {
        if ($this->hasLevels($context, $tenant, $variantUuid, false)) {
            return;
        }

        $lock = $this->lockClause($context);
        $stock = db($context)->table('commerce_stock')->executeRawFirst(
            "SELECT quantity, tracked FROM commerce_stock WHERE tenant_uuid = ? AND variant_uuid = ?{$lock}",
            [$tenant, $variantUuid]
        );
        if ($stock === null || (int) ($stock['tracked'] ?? 0) !== 1) {
            return;
        }

        if ($this->hasLevels($context, $tenant, $variantUuid, true)) {
            return;
        }

        $default = $this->locations->freshDefaultFor($context, $tenant);
        if (!$this->locations->snapshotSeesDefault($context, $tenant, $default)) {
            // Step 5: the caller resolves a `null` location by a plain read, which this
            // transaction's snapshot answers with a default that has since been replaced
            // (MySQL REPEATABLE READ). Adopting here would put the opening balance at the
            // current default and the caller's write at the old one. Nothing is written
            // yet; the outermost transaction replays the whole operation on a fresh
            // snapshot (spec §7.0), where both reads agree.
            throw new SerializationFailureException(
                'Stock adoption: the default location changed after this transaction\'s snapshot was taken.'
            );
        }

        $this->createLevel($context, $tenant, $variantUuid, $default, (int) $stock['quantity']);
    }

    /**
     * `StorefrontCatalogChanged(reason: stock.changed)` capture (Slice-2 Task
     * 1, design spec §9): the ONLY call sites, from every successful
     * quantity-changing write above -- never {@see self::ensureRow()}'s
     * initial zero-quantity row insert, which is part of product/variant
     * CREATE's own `product.created`/`variant.changed` signal, not a stock
     * change. Off (no bound {@see StorefrontCatalogChangeDispatcher}) is a
     * zero-query no-op, preserving byte-parity for every pre-Task-1 direct-
     * construction call site (tests included). Resolves the owning product
     * INSIDE this call (never trusted from a caller) so this is the one
     * place that can never be bypassed or forgotten by a future stock
     * writer; a variant whose product cannot be resolved fires the event
     * with a null `productUuid` rather than skipping it entirely.
     */
    private function captureStockChanged(ApplicationContext $context, string $tenant, string $variantUuid): void
    {
        if ($this->catalogEvents === null) {
            return;
        }

        // No variant→product lookup here (slice-2 review F1): this chokepoint
        // runs on EVERY stock write in every install, so resolving
        // product_uuid would add one SELECT per line on the hot checkout
        // path vs 1.2.1. Purge consumers act on the tenant, never the
        // product, so `stock.changed` carries a null productUuid by design —
        // exactly like the broad taxonomy reasons.
        $this->catalogEvents->dispatch($context, $tenant, null, StorefrontCatalogChanged::REASON_STOCK_CHANGED);
    }
}
