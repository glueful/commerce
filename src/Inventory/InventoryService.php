<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Events\EventService;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Events\StockTransferred;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Marketplace\SellerRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookOutboxPublisher;
use Glueful\Helpers\Utils;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Glueful\Validation\ValidationException;

/**
 * `$variants`/`$products` (MV1 Task 4): APPENDED OPTIONAL collaborators, the
 * SAME "legacy direct construction stays source-compatible" convention
 * {@see \Glueful\Extensions\Commerce\Catalog\CatalogService}'s marketplace
 * collaborators use -- every pre-existing direct-construction call site
 * (tests included) keeps working unchanged. They back
 * {@see self::quantityForSeller()}/{@see self::adjustForSeller()} only.
 *
 * `$sellers`/`$webhooks` (MV5c-2 Task 4, design spec §2.3/§2.4): the SAME
 * convention, backing {@see self::adjust()}'s own `stock.adjusted` capture --
 * the ONLY real insertion point for this event type (design spec §2.3:
 * checkout decrements and refund/cancel/expiry restocks -- none of which
 * ever call this class at all, they call {@see StockRepository} directly --
 * never emit it). `adjust()` never claims a `LedgerAccountLock` (stock
 * adjustment posts no ledger entries), so there is no lock-order constraint
 * on where the capture call lands inside its transaction.
 *
 * `$locations` (stock locations spec §7.4): the SAME convention, resolving the
 * location {@see self::adjustAt()} writes at (null = the tenant default; an
 * unknown, foreign or archived location is a 422 on `location_uuid`).
 *
 * `$transfers`/`$locationRepository` (spec §7.6): the SAME convention, backing
 * {@see self::transfer()} -- the idempotency ledger and the source-location
 * lookup (an archived source may be drained, so it cannot go through
 * {@see StockLocationResolver::resolveActive()}).
 */
final class InventoryService
{
    public function __construct(
        private StockRepository $stock,
        private CurrentTenantResolver $tenants,
        private ?VariantRepository $variants = null,
        private ?ProductRepository $products = null,
        private ?SellerRepository $sellers = null,
        private ?SellerWebhookOutboxPublisher $webhooks = null,
        private ?MarketplaceMode $marketplaceMode = null,
        private ?StockLocationResolver $locations = null,
        private ?StockTransferRepository $transfers = null,
        private ?StockLocationRepository $locationRepository = null,
    ) {
        $this->variants ??= new VariantRepository();
        $this->products ??= new ProductRepository();
        $this->sellers ??= new SellerRepository();
        $this->marketplaceMode ??= new MarketplaceMode();
        $this->locationRepository ??= new StockLocationRepository();
        $this->locations ??= new StockLocationResolver($this->locationRepository);
        $this->transfers ??= new StockTransferRepository();
    }

    /**
     * Seller-scoped stock read (design spec §2.8, MV1 Task 4): tenant AND
     * seller predicated at the SERVICE layer via
     * {@see self::requireSellerOwnedVariant()} -- a variant belonging to a
     * different seller's product is the same non-revealing 404 as an
     * unknown one.
     */
    public function quantityForSeller(ApplicationContext $context, string $sellerUuid, string $variantUuid): int
    {
        $tenant = $this->tenants->tenantUuid($context);
        $this->requireSellerOwnedVariant($context, $tenant, $sellerUuid, $variantUuid);

        return $this->stock->quantity($context, $tenant, $variantUuid);
    }

    /**
     * Seller-scoped stock adjustment (design spec §2.8, MV1 Task 4): the
     * SAME ownership check as {@see self::quantityForSeller()}, then
     * delegates to the existing {@see self::adjust()} ledger write.
     */
    public function adjustForSeller(
        ApplicationContext $context,
        string $sellerUuid,
        string $variantUuid,
        int $delta,
        string $reason = 'adjustment',
        ?string $reference = null,
    ): int {
        $tenant = $this->tenants->tenantUuid($context);
        $this->requireSellerOwnedVariant($context, $tenant, $sellerUuid, $variantUuid);

        return $this->adjust($context, $variantUuid, $delta, $reason, $reference);
    }

    /**
     * The shared seller-ownership check {@see self::quantityForSeller()} and
     * {@see self::adjustForSeller()} funnel through: resolves the variant's
     * parent product (tenant-scoped) and confirms it is LIVE and owned by
     * $sellerUuid.
     */
    private function requireSellerOwnedVariant(
        ApplicationContext $context,
        string $tenant,
        string $sellerUuid,
        string $variantUuid
    ): void {
        $variant = $this->variants->findByUuid($context, $tenant, $variantUuid);
        if ($variant === null) {
            throw new NotFoundException('Resource not found.');
        }

        $product = $this->products->findLiveByUuid($context, $tenant, (string) $variant['product_uuid']);
        if ($product === null || (string) ($product['seller_uuid'] ?? '') !== $sellerUuid) {
            throw new NotFoundException('Resource not found.');
        }
    }

    /**
     * Adjusts stock at a location (null = default) and returns the tenant
     * total afterwards, unchanged in meaning for existing callers.
     */
    public function adjust(
        ApplicationContext $context,
        string $variantUuid,
        int $delta,
        string $reason = 'adjustment',
        ?string $reference = null,
        ?string $locationUuid = null,
    ): int {
        return $this->adjustAt($context, $variantUuid, $delta, $reason, $reference, $locationUuid)['quantity'];
    }

    /**
     * {@see self::adjust()} with the location outcome: `quantity` is the
     * tenant TOTAL, `location_quantity` the level at the resolved
     * `location_uuid`. A negative delta the location cannot cover is a 422 on
     * `quantity`, and nothing is written.
     *
     * @return array{quantity: int, location_quantity: int, location_uuid: string}
     */
    public function adjustAt(
        ApplicationContext $context,
        string $variantUuid,
        int $delta,
        string $reason = 'adjustment',
        ?string $reference = null,
        ?string $locationUuid = null,
    ): array {
        $tenant = $this->tenants->tenantUuid($context);

        // StockWriteScope, never db()->transaction(): standalone it opens the outermost
        // transaction (retry + replay there); inside a caller's transaction it only
        // savepoints its own work and leaves the manager's depth alone (spec §7.0).
        // Business refusals go through refuse(): run() throws them once the work is
        // undone and, standalone, after the transaction, never as a transaction failure.
        /** @var array{quantity: int, location_quantity: int, location_uuid: string} */
        return StockWriteScope::run($context, function () use (
            $context,
            $tenant,
            $variantUuid,
            $delta,
            $reason,
            $reference,
            $locationUuid
        ): array {
            // Resolved once and passed down. Stock arriving (delta > 0) is a receipt: an
            // explicit location is share-locked until commit so it cannot be archived
            // under this adjustment (spec §7.6). A `null` location is the default read
            // with that shared lock whatever the delta (R20), and a needed adoption puts
            // the opening balance exactly there; a claim at an explicit location takes
            // no location lock (R6).
            $location = StockWriteScope::refuseInvalid(fn (): string => $delta > 0 || $locationUuid === null
                ? $this->locations->resolveReceipt($context, $tenant, $locationUuid)
                : $this->locations->resolveActive($context, $tenant, $locationUuid));
            $lockedDefault = $locationUuid === null ? $location : null;

            if ($delta < 0) {
                $ok = $this->stock->decrementAtResolvedLocation(
                    $context,
                    $tenant,
                    $variantUuid,
                    abs($delta),
                    $location,
                    $lockedDefault
                );
                if (!$ok) {
                    StockWriteScope::refuse(ValidationException::forField('quantity', 'Stock cannot go below zero.'));
                }
            } elseif ($delta > 0) {
                $this->stock->incrementAtResolvedLocation(
                    $context,
                    $tenant,
                    $variantUuid,
                    $delta,
                    $location,
                    $lockedDefault
                );
            }

            $this->stock->recordMovement($context, $tenant, $variantUuid, $delta, $reason, $reference, $location);

            $quantityAfter = $this->stock->quantity($context, $tenant, $variantUuid);
            $locationQuantity = $this->stock->quantity($context, $tenant, $variantUuid, $location);

            // The outbox capture (which may register an afterCommit callback) comes after
            // every business refusal above. It is not strictly the only callback: when this
            // runs nested, decrement()/increment() have already registered their
            // stock.changed callback, and recordMovement()/captureStockAdjusted() can still
            // throw infrastructure errors. A caller that swallows such an error and commits
            // then fires that callback once more -- a harmless extra catalog purge.
            $this->captureStockAdjusted($context, $tenant, $variantUuid, $delta, $quantityAfter, $reason, $reference);

            return [
                'quantity' => $quantityAfter,
                'location_quantity' => $locationQuantity,
                'location_uuid' => $location,
            ];
        });
    }

    /**
     * Idempotent level-only transfer between two locations (spec §6.3, §7.6).
     * The per-variant total never changes. A retry with the same key and body
     * replays the stored transfer and moves nothing; the same key with a
     * different body is a {@see StockTransferConflictException}.
     *
     * The whole operation runs in one {@see StockWriteScope::run()}: standalone
     * that is the outermost transaction, inside a caller's transaction a
     * savepoint. Either way the ledger row, the level moves and the movements
     * are kept or undone together, so any validation failure or shortage
     * leaves no ledger row behind.
     *
     * @param list<array{variant_uuid: mixed, quantity: mixed}>|array<mixed> $lines
     * @return array{transfer: array<string,mixed>, replayed: bool}
     * @throws ValidationException 422 on `lines`, or on `from` / `to` for an unknown,
     *         foreign (or, for `to`, archived) location
     * @throws StockTransferShortageException 422 on `lines` with per-line shortages
     * @throws StockTransferConflictException the key is bound to a different request
     */
    public function transfer(
        ApplicationContext $context,
        string $from,
        string $to,
        array $lines,
        string $idempotencyKey,
        ?string $reference = null,
    ): array {
        $normalized = $this->normalizeTransferLines($lines);
        if ($from === $to) {
            throw ValidationException::forField('to', 'Source and destination must be different locations.');
        }

        $tenant = $this->tenants->tenantUuid($context);
        $hash = hash('sha256', json_encode(
            ['from' => $from, 'to' => $to, 'lines' => $normalized],
            JSON_THROW_ON_ERROR
        ));

        // See adjustAt(): StockWriteScope keeps a caller's transaction depth intact, and
        // every business refusal below goes through refuse(), so it is thrown only after
        // the work is undone (standalone: after the transaction), never logged as a failure.
        /** @var array{transfer: array<string,mixed>, replayed: bool} */
        return StockWriteScope::run($context, function () use (
            $context,
            $tenant,
            $from,
            $to,
            $normalized,
            $idempotencyKey,
            $reference,
            $hash
        ): array {
            $claim = $this->transfers->claimOrReplay($context, $tenant, $idempotencyKey, $hash, [
                'uuid' => Utils::generateNanoID(),
                'from_location_uuid' => $from,
                'to_location_uuid' => $to,
                'lines' => $normalized,
                'reference' => $reference,
            ]);
            if ($claim['state'] === 'mismatch') {
                StockWriteScope::refuse(new StockTransferConflictException(
                    'This idempotency key was already used for a different transfer.'
                ));
            }
            if ($claim['state'] === 'replay') {
                return ['transfer' => $claim['transfer'], 'replayed' => true];
            }

            // An archived source is allowed (spec §6.1: drained by transfer-out). An
            // unknown or foreign one is a request-body field error (ruling R12).
            $source = $this->locationRepository->find($context, $tenant, $from);
            if ($source === null) {
                StockWriteScope::refuse(ValidationException::forField('from', 'Unknown stock location.'));
            }
            // The destination is a receipt: share-locked until commit (spec §7.6).
            StockWriteScope::refuseInvalid(
                fn (): string => $this->locations->resolveReceipt($context, $tenant, $to, 'to')
            );

            foreach ($normalized as $line) {
                if ($this->stock->trackedState($context, $tenant, $line['variant_uuid']) !== true) {
                    StockWriteScope::refuse(ValidationException::forField(
                        'lines',
                        'Variant ' . $line['variant_uuid'] . ' does not track stock.'
                    ));
                }
            }

            // Every line is attempted so every shortage is reported. `available` is what
            // the source held when that line's move was refused, read under the lock in
            // the move itself (adoption-aware), never a later plain read.
            $shortages = [];
            foreach ($normalized as $line) {
                $available = $this->stock->moveLevelOrShortage(
                    $context,
                    $tenant,
                    $line['variant_uuid'],
                    $line['quantity'],
                    $from,
                    $to
                );
                if ($available !== null) {
                    $shortages[] = [
                        'variant_uuid' => $line['variant_uuid'],
                        'requested' => $line['quantity'],
                        'available' => $available,
                    ];
                }
            }
            if ($shortages !== []) {
                StockWriteScope::refuse(new StockTransferShortageException($shortages));
            }

            $transferUuid = (string) $claim['transfer']['uuid'];
            foreach ($normalized as $line) {
                $this->stock->recordMovement(
                    $context,
                    $tenant,
                    $line['variant_uuid'],
                    -$line['quantity'],
                    'transfer_out',
                    $transferUuid,
                    $from
                );
                $this->stock->recordMovement(
                    $context,
                    $tenant,
                    $line['variant_uuid'],
                    $line['quantity'],
                    'transfer_in',
                    $transferUuid,
                    $to
                );
            }

            // Registered after the last possible refusal: a savepoint rollback cannot
            // un-register a callback the manager already holds.
            $payload = [
                'transfer_uuid' => $transferUuid,
                'tenant_uuid' => $tenant,
                'from' => $from,
                'to' => $to,
                'lines' => $normalized,
                'reference' => $reference,
            ];
            db($context)->afterCommit(function () use ($context, $payload): void {
                $container = container($context);
                if ($container->has(EventService::class)) {
                    $container->get(EventService::class)->dispatch(new StockTransferred($payload));
                }
            });

            return ['transfer' => $claim['transfer'], 'replayed' => false];
        });
    }

    /**
     * Validates the RAW lines first (so `[{A,5},{A,-2}]` is rejected rather than
     * netted to a move of 3), then sums duplicate variants (a sum past
     * PHP_INT_MAX is a 422 on `lines`) and sorts by variant uuid: a
     * deterministic lock order and an order-insensitive request hash.
     *
     * @param array<mixed> $lines
     * @return list<array{variant_uuid: string, quantity: int}>
     */
    private function normalizeTransferLines(array $lines): array
    {
        if ($lines === [] || !array_is_list($lines)) {
            throw ValidationException::forField('lines', 'At least one line is required.');
        }

        $merged = [];
        foreach ($lines as $line) {
            $variant = is_array($line) ? ($line['variant_uuid'] ?? null) : null;
            $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;
            if (!is_string($variant) || $variant === '' || !is_int($quantity) || $quantity <= 0) {
                throw ValidationException::forField(
                    'lines',
                    'Each line needs a variant_uuid and a whole quantity greater than zero.'
                );
            }
            // Duplicate lines are summed; a sum past PHP_INT_MAX would turn into a float
            // (a TypeError, i.e. a 500, further down), so it is refused here. There is no
            // house maximum-quantity rule to apply instead.
            $sum = $merged[$variant] ?? 0;
            if ($quantity > PHP_INT_MAX - $sum) {
                throw ValidationException::forField('lines', 'The total quantity of a variant is too large.');
            }
            $merged[$variant] = $sum + $quantity;
        }

        ksort($merged, SORT_STRING);
        $normalized = [];
        foreach ($merged as $variant => $quantity) {
            $normalized[] = ['variant_uuid' => (string) $variant, 'quantity' => $quantity];
        }

        return $normalized;
    }

    /**
     * `stock.adjusted` outbox capture (MV5c-2 Task 4, design spec §2.3/§2.4):
     * the direct operator/seller adjustment ONLY -- this is the only call
     * site in this class (and, by construction, the only real place in this
     * codebase this event type is ever emitted from: every checkout
     * decrement and every refund/cancel/expiry restock moves stock through
     * {@see StockRepository} directly, never through this method). Resolves
     * the owning seller INSIDE this transaction (never claimed/known by a
     * caller here -- {@see self::adjustForSeller()}'s own ownership check
     * runs entirely BEFORE this transaction opens); a non-marketplace/
     * unattributed variant (no owning seller) silently emits nothing.
     */
    private function captureStockAdjusted(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $delta,
        int $quantityAfter,
        string $reason,
        ?string $reference
    ): void {
        if ($this->webhooks === null) {
            return;
        }

        // Off-invariance (design spec §6): marketplace master-off is a
        // config-only, zero-database-query no-op -- checked BEFORE the
        // variant/product SELECTs this method runs purely to build the
        // payload, so a non-marketplace install pays nothing per adjust().
        // (The publisher's own capture() re-checks this, but only after we
        // would have already issued those two reads -- hence the guard here.)
        if (!$this->marketplaceMode->installEnabled($context)) {
            return;
        }

        $variant = $this->variants->findByUuid($context, $tenant, $variantUuid);
        if ($variant === null) {
            return;
        }

        $product = $this->products->findLiveByUuid($context, $tenant, (string) $variant['product_uuid']);
        $sellerUuid = $product !== null ? ($product['seller_uuid'] ?? null) : null;
        if ($sellerUuid === null || $sellerUuid === '') {
            return;
        }
        $sellerUuid = (string) $sellerUuid;

        $this->sellers->claimRevision($context, $tenant, $sellerUuid);

        $this->webhooks->capture($context, $tenant, 'stock.adjusted', [
            'data' => [
                $sellerUuid => [
                    'product_uuid' => (string) $variant['product_uuid'],
                    'variant_uuid' => $variantUuid,
                    'sku' => (string) ($variant['sku'] ?? ''),
                    'delta' => $delta,
                    'quantity_after' => $quantityAfter,
                    'reason' => $reason,
                    'reference' => $reference,
                    'occurred_at' => db($context)->getDriver()->formatDateTime(),
                ],
            ],
            'claimed_sellers' => [$sellerUuid],
            'source_ref' => $variantUuid,
        ]);
    }
}
