<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Orders;

use Glueful\Auth\Contracts\UserProviderInterface;
use Glueful\Auth\UserIdentity;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Orders\Events\DraftOrderEvents;
use Glueful\Extensions\Commerce\Pricing\DiscountPlan;
use Glueful\Extensions\Commerce\Pricing\ManualDiscount;
use Glueful\Extensions\Commerce\Pricing\ManualDiscounts;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\ShippingQuote;
use Glueful\Extensions\Commerce\Shipping\ShippingQuoteLines;
use Glueful\Extensions\Commerce\Support\CommerceSettings;
use Glueful\Extensions\Commerce\Support\EmailNormalizer;
use Glueful\Extensions\Commerce\Tax\DiscountAllocation;
use Glueful\Extensions\Commerce\Tax\TaxResolver;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Helpers\Utils;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Glueful\Validation\ValidationException;

/**
 * Every draft-order mechanic (admin-order-creation cycle 2, Task 9, design spec
 * §2.3): create, customer/mode/shipping/discount update, line add/update/
 * remove, the explicit `recalculate` drift-acceptance operation, and cancel.
 * {@see \Glueful\Extensions\Commerce\Http\Admin\AdminOrderDraftController} stays
 * thin -- it reads input, catches three typed exceptions, and projects.
 *
 * FIVE invariants this class exists to hold:
 *
 * 1. **Revision custody.** EVERY customer/line/shipping/mode mutation goes
 *    through {@see self::compareAndSet()}: one UPDATE that both writes the
 *    change and increments `draft_revision`, guarded by `WHERE draft_revision =
 *    <expected> AND status = 'draft'`. Zero affected rows is a typed 409
 *    ({@see DraftConflictException::staleRevision()}) whether the caller sent a
 *    stale `expected_revision` or simply lost a race. Every mutation runs
 *    inside ONE transaction, so a failed CAS rolls back the line insert/delete
 *    that preceded it -- a rejected mutation leaves the draft byte-identical.
 *    `expected_revision` is OPTIONAL: absent, the CAS uses the revision read at
 *    the start of the operation (still a genuine CAS against a concurrent
 *    writer); present, it is the client's own staleness assertion. Finalize
 *    (Task 10) requires it explicitly -- that is its own contract, not this one.
 *    Add-line and update-line also take an optional `operation_id`: the
 *    request is applied once per draft and ID, a repeat returns the current
 *    draft marked as a replay, and the replay check runs before the revision
 *    check ({@see DraftOperationRepository}, migration 030).
 *
 * 2. **Money is never client-supplied.** No request field can write
 *    `subtotal`/`discount_total`/`shipping_total`/`tax_total`/`grand_total`;
 *    they are recomputed server-side on every mutation from the stored line
 *    snapshots, the live shipping QUOTE (a method id, never an amount), and the
 *    tax calculator -- the same {@see PricingEngine} composition
 *    {@see CheckoutService} uses.
 *
 * 3. **Advisory, not authoritative.** A draft's stored line snapshots and
 *    totals are advisory: they are what the operator last saw. Only
 *    {@see self::recalculate()} refreshes the snapshots to current catalog
 *    values -- an ordinary line mutation never reprices the OTHER lines, which
 *    is exactly what makes `recalculate` the meaningful "accept the drift"
 *    action and lets Task 10's finalize report drift instead of silently
 *    absorbing it. (Classification facts a line row cannot store -- product
 *    type, shipping class, tax class -- ARE read live on every totals
 *    computation, via {@see self::classify()}; they steer quoting, never price.)
 *
 * 4. **Closed eligibility, one authority.** Digital and marketplace-partitioned
 *    purchasables, archived products and non-active variants are typed
 *    rejections at mutation time via
 *    {@see DraftLineEligibility} -- the SAME class, and therefore the same
 *    closed reason strings, the admin product search publishes per row. The
 *    marketplace input is the ORDER-level composition
 *    (`installEnabled() && activeFor()`), composed per call exactly as
 *    `CheckoutService::placeOrder()` composes it ({@see self::partitioning()}).
 *
 * 5. **Identity is never invented.** A fully anonymous walk-in draft is valid:
 *    no placeholder email, no guest credential, no implicit account link. Phone
 *    is contact information only ({@see DraftPhone}); `user_uuid` is the only
 *    account-history authority and must resolve to an ACTIVE user.
 */
final class DraftOrderService
{
    /**
     * ONE neutral message for BOTH an unknown uuid and an inactive user
     * (design spec §2.3). The two must be indistinguishable to the caller:
     * distinguishing them would turn this endpoint into a user-existence
     * oracle, which is precisely what "the engine endpoint accepts a known
     * uuid under its existing order-manage authority and does not expose a
     * search surface" rules out. A missing/unbound user provider fails closed
     * onto the same message.
     */
    public const UNATTACHABLE_USER_MESSAGE = 'The selected user could not be attached to this draft.';

    /** The closed `fulfillment_mode` vocabulary (design Ruling 5). */
    public const MODES = ['in_store', 'delivery'];

    public const MODE_IN_STORE = 'in_store';
    public const MODE_DELIVERY = 'delivery';

    /**
     * The ONLY `commerce_orders` columns {@see self::compareAndSet()} will
     * write. Not a stylistic list: the CAS interpolates column names into raw
     * SQL (values stay bound), so this allowlist is what makes that safe, and
     * it also fails closed against a future field accidentally becoming
     * operator-writable.
     */
    private const MUTABLE_COLUMNS = [
        'email',
        'user_uuid',
        'customer_name',
        'phone_normalized',
        'phone_display',
        'fulfillment_mode',
        'addresses',
        'shipping_method',
        'discount_code',
        'stock_location_uuid',
        'subtotal',
        'discount_total',
        'shipping_total',
        'tax_total',
        'grand_total',
        'prices_include_tax',
        'manual_discount_type',
        'manual_discount_value',
        'manual_discount_reason',
        'manual_discount_actor_uuid',
        'manual_discount_at',
    ];

    private const MAX_CUSTOMER_NAME_LENGTH = 255;

    public function __construct(
        private OrderRepository $orders,
        private PurchasableLineResolver $lines,
        private PricingEngine $pricing,
        private ShippingRateProvider $shipping,
        private TaxCalculator $tax,
        private DiscountRepository $discounts,
        private DiscountService $discountService,
        private DraftCleanupService $cleanup,
        private CurrentTenantResolver $tenants,
        private ?MarketplaceMode $marketplace = null,
        private ?UserProviderInterface $users = null,
        private ?StockLocationResolver $locations = null,
        private ?DraftOperationRepository $operations = null,
    ) {
        $this->marketplace ??= new MarketplaceMode();
        $this->locations ??= new StockLocationResolver(new StockLocationRepository());
        $this->operations ??= new DraftOperationRepository();
    }

    // -----------------------------------------------------------------
    // reads
    // -----------------------------------------------------------------

    /**
     * The ONLY draft-inclusive listing in the engine (design spec §2.2): it
     * opts into {@see OrderRepository::paginatedFor()}'s `includeDrafts` AND
     * pins `status = draft`, so it returns drafts and nothing else. The
     * ordinary orders listing stays closed even when filtered by
     * `status=draft`.
     *
     * @return array{items: list<array<string,mixed>>, total: int}
     */
    public function paginate(ApplicationContext $context, int $page, int $perPage): array
    {
        $tenant = $this->tenants->tenantUuid($context);
        $result = $this->orders->paginatedFor(
            $context,
            $tenant,
            ['status' => OrderScope::DRAFT],
            $page,
            $perPage,
            true
        );

        // Line-count hydration (cleanup-train Task 4): this listing used to hand
        // the projection a bare order row, so every listed draft crossed the wire
        // with an EMPTY `lines` array regardless of its real contents and an admin
        // list could only render a confidently wrong "0 items" per row.
        //
        // What a list row needs is the COUNT, not the lines: ONE grouped query for
        // the whole page ({@see OrderRepository::lineCountsForOrders()}) rather
        // than N per-row reads, and no line/add-on payload multiplied by the page
        // size. The count rides on the raw row under `line_count`, which the
        // projection publishes as a DERIVED wire field -- it is not a
        // `commerce_orders` column and deliberately does not join the column
        // whitelist.
        $uuids = array_map(static fn (array $row): string => (string) $row['uuid'], $result['items']);
        $counts = $this->orders->lineCountsForOrders($context, $tenant, $uuids);

        $result['items'] = array_map(
            static function (array $row) use ($counts): array {
                $row['line_count'] = $counts[(string) $row['uuid']] ?? 0;

                return $row;
            },
            $result['items']
        );

        return $result;
    }

    /** @return array{order: array<string,mixed>, lines: list<array<string,mixed>>} */
    public function find(ApplicationContext $context, string $uuid): array
    {
        $tenant = $this->tenants->tenantUuid($context);
        $this->loadDraft($context, $tenant, $uuid);

        return $this->present($context, $tenant, $uuid);
    }

    // -----------------------------------------------------------------
    // writes
    // -----------------------------------------------------------------

    /**
     * Creates a draft. Everything is optional: the default is a fully
     * ANONYMOUS `in_store` draft (design Ruling 4) -- `email`, `user_uuid`,
     * `customer_name`, and both phone columns stay NULL, no placeholder email
     * is invented, and `guest_token_hash` stays NULL so the row grants no
     * guest access.
     *
     * `origin` and `fulfillment_mode` are written EXPLICITLY, never left to the
     * standing column defaults migration 022 kept for legacy backfill -- the
     * same discipline {@see CheckoutService}'s own insert follows, pinned by a
     * defeat-the-default test.
     *
     * @param array<string,mixed> $input
     * @return array{order: array<string,mixed>, lines: list<array<string,mixed>>}
     */
    public function create(ApplicationContext $context, array $input, ?string $actorUuid = null): array
    {
        $tenant = $this->tenants->tenantUuid($context);
        $mode = array_key_exists('fulfillment_mode', $input)
            ? $this->assertMode($input['fulfillment_mode'])
            : self::MODE_IN_STORE;
        $customer = $this->customerChanges($input);
        $uuid = Utils::generateNanoID();

        return db($context)->transaction(function () use (
            $context,
            $tenant,
            $uuid,
            $mode,
            $customer,
            $actorUuid,
            $input
        ) {
            // Persisted as given; null stays null (the default is resolved at finalize).
            $customer += $this->stockLocationChange($context, $tenant, $input);

            $this->orders->insert($context, array_merge([
                'uuid' => $uuid,
                'tenant_uuid' => $tenant,
                'order_number' => null,
                'status' => OrderScope::DRAFT,
                'email' => null,
                'user_uuid' => null,
                'guest_token_hash' => null,
                'customer_name' => null,
                'phone_normalized' => null,
                'phone_display' => null,
                'currency' => CommerceSettings::currency($context),
                'subtotal' => 0,
                'discount_total' => 0,
                'shipping_total' => 0,
                'tax_total' => 0,
                'grand_total' => 0,
                'origin' => 'admin',
                'fulfillment_mode' => $mode,
                'draft_revision' => 0,
            ], $customer));

            // An audit ROW, never a dispatched lifecycle event -- see
            // {@see DraftOrderEvents}. A draft wakes no mailer, no webhook
            // outbox, and no marketplace listener.
            $this->orders->recordEvent($context, $uuid, DraftOrderEvents::CREATED, [], $actorUuid);

            return $this->present($context, $tenant, $uuid);
        });
    }

    /**
     * The customer/mode/address/shipping/discount mutation.
     *
     * MODE SWITCH SEMANTICS (design Ruling 5, server-enforced): `in_store`
     * carries no addresses, no shipping method, and `shipping_total = 0`;
     * supplying either while `in_store` is a 422 rather than a silently
     * ignored field, and switching `delivery -> in_store` CLEARS the stored
     * addresses and shipping selection and recalculates in the same write.
     * `shipping_method` is a METHOD ID that must appear in a LIVE quote for
     * this draft's current lines and address -- an amount is never accepted
     * from a client, and an unavailable id is a 422.
     *
     * !! RULING 5's OTHER HALF -- "`delivery` REQUIRES address fields" -- IS
     * !! DELIBERATELY *NOT* ENFORCED HERE. FINALIZE IS THE ENFORCING SURFACE.
     * A draft is scratch work an operator builds in whatever order suits the
     * counter: choosing `delivery` before the customer has read out their
     * address must not be rejected, and a half-filled address must not block
     * adding the next line. So this path enforces only the NEGATIVE half of the
     * rule (nothing address- or shipping-shaped may exist while `in_store`) and
     * leaves the POSITIVE half -- a `delivery` order must actually have the
     * required address fields before it becomes an order -- to the one surface
     * that turns a draft into an order. Nothing between here and there checks
     * it, so if finalize does not, nothing does.
     *
     * DISCHARGED (Task 10): {@see DraftFinalizationService::assertFulfillable()}
     * is that enforcing surface. It refuses a `delivery` finalize whose shipping
     * address carries no `country`, and one with no server-quoted
     * `shipping_method`, before the attempt ledger or any mutation is touched.
     *
     * MANUAL ORDER DISCOUNT (manual draft discounts design §6): `manual_discount` (an object, or
     * null to remove it) sets the draft's one order discount, recorded with `$actorUuid`.
     *
     * @param array<string,mixed> $input
     * @return array{order: array<string,mixed>, lines: list<array<string,mixed>>}
     */
    public function update(ApplicationContext $context, string $uuid, array $input, ?string $actorUuid = null): array
    {
        $tenant = $this->tenants->tenantUuid($context);

        return db($context)->transaction(function () use ($context, $tenant, $uuid, $input, $actorUuid): array {
            $draft = $this->loadDraft($context, $tenant, $uuid);
            $expected = $this->expectedRevision($input, $draft);
            $changes = $this->customerChanges($input, $draft);
            $changes += $this->stockLocationChange($context, $tenant, $input);

            $manual = ManualDiscount::fromRow($draft);
            $audits = [];
            if (array_key_exists('manual_discount', $input)) {
                $previous = $manual;
                $manual = ManualDiscount::fromInput($input['manual_discount']);
                $changes += ManualDiscount::columns($manual, $actorUuid, $this->now($context));
                $audits = $this->auditFor('order', $manual, $previous);
            }

            $mode = array_key_exists('fulfillment_mode', $input)
                ? $this->assertMode($input['fulfillment_mode'])
                : (string) $draft['fulfillment_mode'];
            $changes['fulfillment_mode'] = $mode;

            $addresses = is_array($draft['addresses'] ?? null) ? $draft['addresses'] : null;
            if (array_key_exists('addresses', $input)) {
                if ($mode !== self::MODE_DELIVERY) {
                    throw ValidationException::forField(
                        'addresses',
                        'addresses apply to delivery drafts only.'
                    );
                }
                $supplied = $input['addresses'];
                if ($supplied !== null && !is_array($supplied)) {
                    throw ValidationException::forField('addresses', 'addresses must be an object.');
                }
                $addresses = $supplied;
            }

            $method = isset($draft['shipping_method']) ? (string) $draft['shipping_method'] : null;
            $methodSupplied = array_key_exists('shipping_method', $input);
            if ($methodSupplied) {
                if ($mode !== self::MODE_DELIVERY) {
                    throw ValidationException::forField(
                        'shipping_method',
                        'shipping_method applies to delivery drafts only.'
                    );
                }
                $raw = $input['shipping_method'];
                $method = $this->nullableString($raw, 'shipping_method');
            }

            // The delivery -> in_store clearing rule, applied AFTER the
            // supplied-field guards above so an operator switching modes in the
            // same request still gets an honest rejection for a contradictory
            // field rather than a silent drop.
            if ($mode === self::MODE_IN_STORE) {
                $addresses = null;
                $method = null;
            }

            $code = isset($draft['discount_code']) ? (string) $draft['discount_code'] : null;
            $codeSupplied = array_key_exists('discount_code', $input);
            if ($codeSupplied) {
                $code = $this->nullableString($input['discount_code'], 'discount_code');
            }

            $state = [
                'fulfillment_mode' => $mode,
                'addresses' => $addresses,
                'shipping_method' => $method,
                'discount_code' => $code,
                'email' => array_key_exists('email', $changes)
                    ? $changes['email']
                    : ($draft['email'] ?? null),
                'user_uuid' => array_key_exists('user_uuid', $changes)
                    ? $changes['user_uuid']
                    : ($draft['user_uuid'] ?? null),
                'manual_discount' => $manual,
            ];

            return $this->commit(
                $context,
                $tenant,
                $uuid,
                $expected,
                $changes,
                $state,
                $methodSupplied,
                $codeSupplied,
                $audits,
                $actorUuid
            );
        });
    }

    /**
     * @param array<string,mixed> $input `variant_uuid`, `quantity`, optional
     *     `addons` (raw selections), optional `manual_discount` (the line's own
     *     discount, manual draft discounts design §6), optional `expected_revision`,
     *     optional `operation_id` (see {@see self::replayOperation()})
     * @return array{
     *     order: array<string,mixed>,
     *     lines: list<array<string,mixed>>,
     *     operation?: array{id: string, line_uuid: ?string, replayed: bool}
     * }
     */
    public function addLine(ApplicationContext $context, string $uuid, array $input, ?string $actorUuid = null): array
    {
        $tenant = $this->tenants->tenantUuid($context);
        $operationId = DraftOperationRepository::operationId($input);
        $fingerprint = $operationId === null
            ? null
            : DraftOperationRepository::fingerprint(DraftOperationRepository::KIND_ADD_LINE, null, $input);

        return $this->withOperation($operationId, fn (): array => db($context)->transaction(function () use (
            $context,
            $tenant,
            $uuid,
            $input,
            $actorUuid,
            $operationId,
            $fingerprint
        ): array {
            $draft = $this->loadDraft($context, $tenant, $uuid, $operationId !== null);
            if ($operationId !== null && $fingerprint !== null) {
                $replay = $this->replayOperation($context, $tenant, $uuid, $operationId, $fingerprint);
                if ($replay !== null) {
                    return $replay;
                }
            }
            $expected = $this->expectedRevision($input, $draft);

            $variantUuid = $this->requiredString($input['variant_uuid'] ?? null, 'variant_uuid');
            $quantity = $this->assertQuantity($input['quantity'] ?? null);
            $selections = $this->assertSelections($input['addons'] ?? []);
            $manual = ManualDiscount::fromInput($input['manual_discount'] ?? null);

            $resolved = $this->resolveEligible($context, $tenant, $variantUuid, $quantity, $selections);

            $lineUuid = Utils::generateNanoID();
            db($context)->table('commerce_order_lines')->insert(array_merge(
                $this->lineRow($lineUuid, $uuid, $resolved),
                $manual === null ? [] : ManualDiscount::columns($manual, $actorUuid, $this->now($context))
            ));

            $result = $this->commitState(
                $context,
                $tenant,
                $uuid,
                $draft,
                $expected,
                $this->auditFor($lineUuid, $manual, null),
                $actorUuid
            );

            return $this->recordOperation(
                $context,
                $tenant,
                $uuid,
                $operationId,
                $fingerprint,
                DraftOperationRepository::KIND_ADD_LINE,
                $lineUuid,
                $result
            );
        }));
    }

    /**
     * A line's manual discount stays through a quantity or addon change (manual draft discounts
     * design §9 D3): a percentage follows the new extended price and an amount is re-clamped.
     *
     * @param array<string,mixed> $input optional `quantity`, optional `addons`,
     *     optional `manual_discount` (object, or null to remove), optional `expected_revision`,
     *     optional `operation_id` (see {@see self::replayOperation()})
     * @return array{
     *     order: array<string,mixed>,
     *     lines: list<array<string,mixed>>,
     *     operation?: array{id: string, line_uuid: ?string, replayed: bool}
     * }
     */
    public function updateLine(
        ApplicationContext $context,
        string $uuid,
        string $lineUuid,
        array $input,
        ?string $actorUuid = null
    ): array {
        $tenant = $this->tenants->tenantUuid($context);
        $operationId = DraftOperationRepository::operationId($input);
        $fingerprint = $operationId === null
            ? null
            : DraftOperationRepository::fingerprint(DraftOperationRepository::KIND_UPDATE_LINE, $lineUuid, $input);

        return $this->withOperation($operationId, fn (): array => db($context)->transaction(function () use (
            $context,
            $tenant,
            $uuid,
            $lineUuid,
            $input,
            $actorUuid,
            $operationId,
            $fingerprint
        ): array {
            $draft = $this->loadDraft($context, $tenant, $uuid, $operationId !== null);
            // Before the line lookup too: a replay is recognised after its line was removed.
            if ($operationId !== null && $fingerprint !== null) {
                $replay = $this->replayOperation($context, $tenant, $uuid, $operationId, $fingerprint);
                if ($replay !== null) {
                    return $replay;
                }
            }
            $expected = $this->expectedRevision($input, $draft);
            $line = $this->loadLine($context, $tenant, $uuid, $lineUuid);

            $quantity = array_key_exists('quantity', $input)
                ? $this->assertQuantity($input['quantity'])
                : (int) $line['quantity'];
            $selections = array_key_exists('addons', $input)
                ? $this->assertSelections($input['addons'])
                : $this->selectionsFromSnapshot($line['addons'] ?? []);

            $changes = [];
            $audits = [];
            if (array_key_exists('manual_discount', $input)) {
                $manual = ManualDiscount::fromInput($input['manual_discount']);
                $changes = ManualDiscount::columns($manual, $actorUuid, $this->now($context));
                $audits = $this->auditFor($lineUuid, $manual, ManualDiscount::fromRow($line));
            }

            $resolved = $this->resolveEligible(
                $context,
                $tenant,
                (string) $line['variant_uuid'],
                $quantity,
                $selections
            );

            // The line UUID is STABLE across every mutation (design spec §2.3):
            // an update rewrites the existing row rather than replacing it, so a
            // client holding a line reference never has it invalidated by an
            // edit -- and Task 10's finalize can replace advisory snapshots with
            // authoritative ones in place, with no duplicate insertion.
            db($context)->table('commerce_order_lines')
                ->where('uuid', '=', $lineUuid)
                ->where('order_uuid', '=', $uuid)
                ->update(array_merge($this->lineChanges($resolved), $changes));

            $result = $this->commitState($context, $tenant, $uuid, $draft, $expected, $audits, $actorUuid);

            return $this->recordOperation(
                $context,
                $tenant,
                $uuid,
                $operationId,
                $fingerprint,
                DraftOperationRepository::KIND_UPDATE_LINE,
                $lineUuid,
                $result
            );
        }));
    }

    /**
     * Removing a line removes its manual discount, with a `draft_discount_cleared` audit row
     * (manual draft discounts design §9 D3).
     *
     * @param array<string,mixed> $input optional `expected_revision`
     * @return array{order: array<string,mixed>, lines: list<array<string,mixed>>}
     */
    public function removeLine(
        ApplicationContext $context,
        string $uuid,
        string $lineUuid,
        array $input = [],
        ?string $actorUuid = null
    ): array {
        $tenant = $this->tenants->tenantUuid($context);

        return db($context)->transaction(function () use (
            $context,
            $tenant,
            $uuid,
            $lineUuid,
            $input,
            $actorUuid
        ): array {
            $draft = $this->loadDraft($context, $tenant, $uuid);
            $expected = $this->expectedRevision($input, $draft);
            $line = $this->loadLine($context, $tenant, $uuid, $lineUuid);

            db($context)->table('commerce_order_lines')
                ->where('uuid', '=', $lineUuid)
                ->where('order_uuid', '=', $uuid)
                ->delete();

            return $this->commitState(
                $context,
                $tenant,
                $uuid,
                $draft,
                $expected,
                $this->auditFor($lineUuid, null, ManualDiscount::fromRow($line)),
                $actorUuid
            );
        });
    }

    /**
     * THE explicit drift-acceptance operation (design spec §2.3): re-resolves
     * every line through {@see PurchasableLineResolver::resolveSelections()}
     * against CURRENT catalog state -- live variant price, current active addon
     * definitions, current product name/sku/option values -- replaces each
     * advisory snapshot with the result, re-quotes shipping, re-checks the
     * discount, recomputes totals, and CAS-increments the revision. This is how
     * a price-drift finalize conflict is cleared.
     *
     * It is deliberately FORGIVING where an ordinary update is strict: a line
     * whose variant/product no longer resolves keeps its last snapshot rather
     * than failing the whole call, and a shipping method or discount code that
     * has vanished is CLEARED rather than raising a 422. Accepting drift is the
     * entire purpose of the operation -- refusing to run because the catalog
     * moved would leave the operator with no way forward at all. Finalize
     * (Task 10) remains the authority that refuses to turn an unresolvable
     * draft into an order.
     *
     * @param array<string,mixed> $input optional `expected_revision`
     * @return array{order: array<string,mixed>, lines: list<array<string,mixed>>}
     */
    public function recalculate(ApplicationContext $context, string $uuid, array $input = []): array
    {
        $tenant = $this->tenants->tenantUuid($context);

        return db($context)->transaction(function () use ($context, $tenant, $uuid, $input): array {
            $draft = $this->loadDraft($context, $tenant, $uuid);
            $expected = $this->expectedRevision($input, $draft);

            foreach ($this->orders->linesForOrder($context, $tenant, $uuid) as $line) {
                try {
                    $resolved = $this->lines->resolveSelections(
                        $context,
                        $tenant,
                        (string) $line['variant_uuid'],
                        (int) $line['quantity'],
                        $this->selectionsFromSnapshot($line['addons'] ?? [])
                    );
                } catch (ValidationException) {
                    continue;
                }

                db($context)->table('commerce_order_lines')
                    ->where('uuid', '=', (string) $line['uuid'])
                    ->where('order_uuid', '=', $uuid)
                    ->update($this->lineChanges($resolved));
            }

            return $this->commitState($context, $tenant, $uuid, $draft, $expected);
        });
    }

    /**
     * Explicit operator cancellation. Routes through the SHARED mechanic
     * {@see DraftCleanupService::cancelDraft()} the TTL sweep also uses -- one
     * idempotent compare-and-set plus one {@see DraftOrderEvents::CANCELED}
     * audit row, and nothing else. There must not be two implementations of
     * "cancel a draft" that could drift, and this path must never dispatch an
     * `OrderCanceled` (no mail, no seller webhook, no marketplace fan-out for
     * an order no customer ever placed).
     *
     * @return array{order: array<string,mixed>, lines: list<array<string,mixed>>}
     */
    public function cancel(ApplicationContext $context, string $uuid, ?string $actorUuid = null): array
    {
        $tenant = $this->tenants->tenantUuid($context);
        $this->loadDraft($context, $tenant, $uuid);

        if (!$this->cleanup->cancelDraft($context, $tenant, $uuid, DraftOrderEvents::CANCELED, $actorUuid)) {
            // Lost the CAS to a concurrent cancel/expiry sweep: the draft is
            // already gone, which is the same non-revealing 404 an unknown uuid
            // gets.
            throw new NotFoundException('Resource not found.');
        }

        return $this->present($context, $tenant, $uuid);
    }

    // -----------------------------------------------------------------
    // eligibility
    // -----------------------------------------------------------------

    /**
     * Resolve ONE line through the shared resolver and apply the closed draft
     * eligibility check to the result.
     *
     * The resolver owns availability and purchasable-type: it throws a
     * `variant_uuid`-keyed {@see ValidationException} for an unknown variant, a
     * product that is not buyer-available, and an `external`/`grouped` type.
     * Those are translated to the SAME `unavailable` reason the admin product
     * search publishes, so the two surfaces speak one vocabulary. An
     * `addons`-keyed failure is a genuine input error and passes through as an
     * ordinary 422.
     *
     * `digital`, `marketplace` and the sellable rule (an `archived` product or a
     * non-`active` variant -> `unavailable`) are NOT the resolver's business (the
     * resolver is shared with storefront checkout) -- they are draft-specific
     * rejections decided here, from the resolved line's own
     * `type`/`sellerUuid`/statuses plus the order-level partitioning decision.
     *
     * @param list<array<string,mixed>> $selections
     */
    private function resolveEligible(
        ApplicationContext $context,
        string $tenant,
        string $variantUuid,
        int $quantity,
        array $selections
    ): ResolvedLine {
        try {
            $resolved = $this->lines->resolveSelections($context, $tenant, $variantUuid, $quantity, $selections);
        } catch (ValidationException $e) {
            $variantError = $e->firstError('variant_uuid');
            if ($variantError !== null) {
                throw DraftLineRejectedException::forReason(DraftLineEligibility::UNAVAILABLE, $variantError);
            }

            throw $e;
        }

        $reason = DraftLineEligibility::forResolvedLine($resolved, $this->partitioning($context, $tenant));
        if ($reason !== null) {
            throw DraftLineRejectedException::forReason($reason);
        }

        return $resolved;
    }

    /**
     * The ORDER-level marketplace decision, composed exactly as
     * {@see CheckoutService::placeOrder()} composes it (CheckoutService.php:328):
     * the config-only `installEnabled()` master switch FIRST -- so a
     * non-marketplace install runs ZERO `commerce_marketplace_settings` queries
     * -- and only then the workspace's own `activeFor()` activation.
     *
     * Computed PER CALL, deliberately NOT memoized on this instance. Two
     * independent reasons, either of which alone would rule a cache out:
     *  - {@see MarketplaceMode::installEnabled()}'s own contract is that
     *    behavioral consumers re-check per call, so a live settings-screen
     *    toggle takes effect immediately; `CheckoutService` never caches it
     *    either.
     *  - this service is registered `shared` in the container, so an instance
     *    can outlive one tenant's request in any long-lived process -- a memo
     *    here would not merely be stale, it would be CROSS-TENANT wrong, since
     *    `activeFor()` is tenant-scoped while the memo would not be.
     * The composition is two cheap calls (the first is zero-query and
     * short-circuits the second), so there is nothing to buy back.
     */
    private function partitioning(ApplicationContext $context, string $tenant): bool
    {
        return $this->marketplace->installEnabled($context)
            && $this->marketplace->activeFor($context, $tenant);
    }

    // -----------------------------------------------------------------
    // totals + CAS
    // -----------------------------------------------------------------

    /**
     * Recompute totals from the draft's CURRENT stored state (no field
     * changes), then CAS. Used by every line mutation and by `recalculate()`,
     * all of which change lines rather than the customer/mode block.
     *
     * @param array<string,mixed> $draft
     * @param list<array{scope: string, discount: ?ManualDiscount, previous: ?ManualDiscount}> $audits
     * @return array{order: array<string,mixed>, lines: list<array<string,mixed>>}
     */
    private function commitState(
        ApplicationContext $context,
        string $tenant,
        string $uuid,
        array $draft,
        int $expected,
        array $audits = [],
        ?string $actorUuid = null
    ): array {
        return $this->commit($context, $tenant, $uuid, $expected, [], [
            'fulfillment_mode' => (string) $draft['fulfillment_mode'],
            'addresses' => is_array($draft['addresses'] ?? null) ? $draft['addresses'] : null,
            'shipping_method' => isset($draft['shipping_method']) ? (string) $draft['shipping_method'] : null,
            'discount_code' => isset($draft['discount_code']) ? (string) $draft['discount_code'] : null,
            'email' => $draft['email'] ?? null,
            'user_uuid' => $draft['user_uuid'] ?? null,
            'manual_discount' => ManualDiscount::fromRow($draft),
        ], false, false, $audits, $actorUuid);
    }

    /**
     * The ONE write path for every draft mutation: recompute money from the
     * desired state, merge it with the caller's field changes, and apply the
     * whole thing in a single revision-CAS UPDATE.
     *
     * `$strictShipping`/`$strictDiscount` say whether the caller EXPLICITLY
     * supplied that field in this request. Explicit input is validated
     * strictly (an unavailable method id or an invalid code is a 422 and
     * nothing is written); inherited state is treated forgivingly (a method or
     * code that has since vanished is cleared) so an unrelated line mutation
     * never fails because the catalog moved underneath the draft.
     *
     * MANUAL DISCOUNTS (manual draft discounts design §4, §6): the line and order discounts
     * are stacked by {@see ManualDiscounts::plan()}; each line's `discount_amount` is written
     * (advisory, like the totals); the operator cap is enforced when this request sets a
     * manual discount; and `$audits` become `draft_discount_set`/`_cleared` rows carrying
     * the clamped amount.
     *
     * @param array<string,mixed> $changes already-validated field changes
     * @param array<string,mixed> $state desired mode/addresses/method/code/identity/manual_discount
     * @param list<array{scope: string, discount: ?ManualDiscount, previous: ?ManualDiscount}> $audits
     * @return array{order: array<string,mixed>, lines: list<array<string,mixed>>}
     */
    private function commit(
        ApplicationContext $context,
        string $tenant,
        string $uuid,
        int $expected,
        array $changes,
        array $state,
        bool $strictShipping,
        bool $strictDiscount,
        array $audits = [],
        ?string $actorUuid = null
    ): array {
        $lines = $this->pricedLines($context, $tenant, $uuid);

        $code = $state['discount_code'];
        $discount = null;
        if (is_string($code) && $code !== '') {
            $discount = $this->resolveDiscount($context, $tenant, $code, $lines, $state, $strictDiscount);
            if ($discount === null) {
                $code = null;
            }
        }

        $method = $state['shipping_method'];
        $quote = null;
        if ($state['fulfillment_mode'] === self::MODE_DELIVERY && is_string($method) && $method !== '') {
            $quote = $this->selectQuote($context, $lines, $state['addresses'], $method, $strictShipping);
            if ($quote === null) {
                $method = null;
            }
        } else {
            $method = $state['fulfillment_mode'] === self::MODE_DELIVERY ? $method : null;
        }

        $shippingAddress = is_array($state['addresses']['shipping'] ?? null) ? $state['addresses']['shipping'] : [];
        $inclusive = CommerceSettings::pricesIncludeTax($context);
        $orderManual = $state['manual_discount'] ?? null;
        $plan = ManualDiscounts::plan(
            $lines,
            $discount,
            $orderManual instanceof ManualDiscount ? $orderManual : null,
            $quote
        );
        $preTax = $this->pricing->priceWithPlan($lines, $plan, $quote, null, $inclusive);
        foreach ($audits as $audit) {
            if ($audit['discount'] !== null) {
                ManualDiscounts::assertWithinCap(
                    $plan,
                    $preTax->subtotal,
                    CommerceSettings::draftManualDiscountMaxBps($context)
                );
                break;
            }
        }
        $taxQuote = TaxResolver::resolve(
            $this->tax,
            $context,
            $lines,
            $discount,
            $preTax,
            $shippingAddress,
            $inclusive,
            $plan->taxAllocations()
        );
        $totals = $this->pricing->priceWithPlan($lines, $plan, $quote, $taxQuote, $inclusive);
        $this->writeLineDiscounts($context, $uuid, $lines, $plan);

        $changes['fulfillment_mode'] = $state['fulfillment_mode'];
        $changes['addresses'] = is_array($state['addresses']) && $state['addresses'] !== []
            ? json_encode($state['addresses'], JSON_THROW_ON_ERROR)
            : null;
        $changes['shipping_method'] = $method;
        $changes['discount_code'] = $code;
        $changes['subtotal'] = $totals->subtotal;
        $changes['discount_total'] = $totals->discountTotal;
        $changes['shipping_total'] = $totals->shippingTotal;
        $changes['tax_total'] = $totals->taxTotal;
        $changes['grand_total'] = $totals->grandTotal;
        // Advisory like the totals above; finalization re-prices and freezes the mode then.
        $changes['prices_include_tax'] = $inclusive ? 1 : 0;

        $this->compareAndSet($context, $tenant, $uuid, $expected, $changes);
        $this->recordDiscountAudits($context, $uuid, $audits, $plan, $actorUuid);

        return $this->present($context, $tenant, $uuid);
    }

    /**
     * Each line's advisory `discount_amount` (manual draft discounts design §5), written only
     * where it changed. Finalization overwrites it with the authoritative value.
     *
     * @param list<array<string,mixed>> $lines
     */
    private function writeLineDiscounts(
        ApplicationContext $context,
        string $uuid,
        array $lines,
        DiscountPlan $plan
    ): void {
        foreach ($lines as $line) {
            $lineUuid = (string) $line['line_uuid'];
            $amount = $plan->lineDiscounts[$lineUuid] ?? 0;
            if ($amount === (int) $line['discount_amount']) {
                continue;
            }
            db($context)->table('commerce_order_lines')
                ->where('uuid', '=', $lineUuid)
                ->where('order_uuid', '=', $uuid)
                ->update(['discount_amount' => $amount]);
        }
    }

    /**
     * The audit request for one scope (`order` or a line uuid): a set when `$discount` is
     * given, a clear when it removes an existing one, nothing when there was nothing to clear.
     *
     * @return list<array{scope: string, discount: ?ManualDiscount, previous: ?ManualDiscount}>
     */
    private function auditFor(string $scope, ?ManualDiscount $discount, ?ManualDiscount $previous): array
    {
        if ($discount === null && $previous === null) {
            return [];
        }

        return [['scope' => $scope, 'discount' => $discount, 'previous' => $previous]];
    }

    /**
     * `draft_discount_set` / `draft_discount_cleared` rows (manual draft discounts design §6),
     * in the mutation's own transaction, after its CAS.
     *
     * @param list<array{scope: string, discount: ?ManualDiscount, previous: ?ManualDiscount}> $audits
     */
    private function recordDiscountAudits(
        ApplicationContext $context,
        string $uuid,
        array $audits,
        DiscountPlan $plan,
        ?string $actorUuid
    ): void {
        foreach ($audits as $audit) {
            $scope = $audit['scope'];
            $discount = $audit['discount'];
            $previous = $audit['previous'];
            if ($discount === null) {
                /** @var ManualDiscount $previous */
                $this->orders->recordEvent($context, $uuid, DraftOrderEvents::DISCOUNT_CLEARED, [
                    'scope' => $scope,
                    'previous' => [
                        'type' => $previous->type,
                        'value' => $previous->value,
                        'reason' => $previous->reason,
                    ],
                    'actor_uuid' => $actorUuid,
                ], $actorUuid);
                continue;
            }

            $this->orders->recordEvent($context, $uuid, DraftOrderEvents::DISCOUNT_SET, [
                'scope' => $scope,
                'type' => $discount->type,
                'value' => $discount->value,
                'reason' => $discount->reason,
                'amount' => $scope === 'order' ? $plan->orderManualAmount : ($plan->lineManual[$scope] ?? 0),
                'actor_uuid' => $actorUuid,
            ], $actorUuid);
        }
    }

    private function now(ApplicationContext $context): string
    {
        return db($context)->getDriver()->formatDateTime();
    }

    /**
     * The revision compare-and-set. Column names are interpolated from
     * {@see self::MUTABLE_COLUMNS} (an allowlist, asserted here) while every
     * value stays bound. `AND status = 'draft'` is part of the predicate so a
     * draft canceled/finalized concurrently also fails the CAS rather than
     * being silently mutated after it stopped being a draft.
     *
     * @param array<string,mixed> $changes
     */
    private function compareAndSet(
        ApplicationContext $context,
        string $tenant,
        string $uuid,
        int $expected,
        array $changes
    ): void {
        $sets = [];
        $params = [];
        foreach ($changes as $column => $value) {
            if (!in_array($column, self::MUTABLE_COLUMNS, true)) {
                throw new \LogicException("Draft column '{$column}' is not operator-writable.");
            }
            $sets[] = $column . ' = ?';
            $params[] = $value;
        }

        $sets[] = 'draft_revision = draft_revision + 1';
        $sets[] = 'updated_at = ?';
        $params[] = db($context)->getDriver()->formatDateTime();
        $params[] = $tenant;
        $params[] = $uuid;
        $params[] = $expected;

        $isDraft = OrderScope::isDraftSql();
        $affected = db($context)->table('commerce_orders')->executeModification(
            'UPDATE commerce_orders SET ' . implode(', ', $sets)
            . " WHERE tenant_uuid = ? AND uuid = ? AND draft_revision = ? AND {$isDraft}",
            $params
        );

        if ($affected !== 1) {
            throw DraftConflictException::staleRevision();
        }
    }

    /**
     * The draft's stored line snapshots, shaped for {@see PricingEngine},
     * {@see ShippingRateProvider}, and {@see DiscountAllocation}.
     *
     * MONEY comes from the STORED row and only from there -- this is what makes
     * a draft's totals advisory and `recalculate()` meaningful. The three facts
     * a `commerce_order_lines` row cannot carry (`product_uuid` for
     * product-scoped discounts, `type` for digital-only shipping suppression,
     * `shipping_class`/`tax_class` for rate tables) are read live through
     * {@see self::classify()}; they steer QUOTING, never price.
     *
     * @return list<array<string,mixed>>
     */
    private function pricedLines(ApplicationContext $context, string $tenant, string $uuid): array
    {
        $priced = [];
        foreach ($this->orders->linesForOrder($context, $tenant, $uuid) as $line) {
            $classification = $this->classify($context, $tenant, $line);
            $priced[] = [
                'line_uuid' => (string) $line['uuid'],
                'product_uuid' => $classification['product_uuid'],
                'variant_uuid' => (string) $line['variant_uuid'],
                'unit_price' => (int) $line['unit_price'],
                'quantity' => (int) $line['quantity'],
                'type' => $classification['type'],
                'shipping_class' => $classification['shipping_class'],
                'tax_class' => $classification['tax_class'],
                'sku' => (string) $line['sku'],
                'product_name' => (string) $line['product_name'],
                'addons' => is_array($line['addons'] ?? null) ? $line['addons'] : [],
                'manual_discount' => ManualDiscount::fromRow($line),
                'discount_amount' => (int) ($line['discount_amount'] ?? 0),
            ];
        }

        return $priced;
    }

    /**
     * Live classification for ONE stored line. A line whose variant/product no
     * longer resolves degrades to the neutral defaults rather than failing the
     * whole totals computation -- a draft is scratch work, and Task 10's
     * finalize is the authority that refuses unresolvable lines.
     *
     * @param array<string,mixed> $line
     * @return array{product_uuid: string, type: string, shipping_class: string|null, tax_class: string}
     */
    private function classify(ApplicationContext $context, string $tenant, array $line): array
    {
        try {
            $resolved = $this->lines->resolveSelections(
                $context,
                $tenant,
                (string) $line['variant_uuid'],
                (int) $line['quantity'],
                $this->selectionsFromSnapshot($line['addons'] ?? [])
            );
        } catch (ValidationException) {
            return ['product_uuid' => '', 'type' => 'physical', 'shipping_class' => null, 'tax_class' => 'standard'];
        }

        return [
            'product_uuid' => $resolved->productUuid,
            'type' => $resolved->type,
            'shipping_class' => $resolved->shippingClass,
            'tax_class' => $resolved->taxClass,
        ];
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed>|null $addresses
     */
    private function selectQuote(
        ApplicationContext $context,
        array $lines,
        ?array $addresses,
        string $methodId,
        bool $strict
    ): ?ShippingQuote {
        $shippingAddress = is_array($addresses['shipping'] ?? null) ? $addresses['shipping'] : [];
        $providerLines = ShippingQuoteLines::forProvider($lines);
        foreach ($this->shipping->quote($context, $providerLines, $shippingAddress) as $option) {
            if ($option->id === $methodId) {
                return $option;
            }
        }

        if ($strict) {
            throw ValidationException::forField('shipping_method', 'Shipping method is not available.');
        }

        return null;
    }

    /**
     * Validate a discount code WITHOUT consuming it (design spec §2.3): the
     * usage counter and the redemption row belong to finalize alone, so a draft
     * that is edited fifty times still burns nothing.
     *
     * ANONYMOUS `once_per_buyer` (design spec §2.5.7): a discount limited to
     * one use per buyer needs a buyer to key on. A draft with neither
     * `user_uuid` nor `email` has none, so it is a 422 at APPLICATION time (and
     * again at finalize) -- never accepted now and surprisingly rejected later.
     *
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed> $state
     * @return array<string,mixed>|null null means "clear the code" (non-strict only)
     */
    private function resolveDiscount(
        ApplicationContext $context,
        string $tenant,
        string $code,
        array $lines,
        array $state,
        bool $strict
    ): ?array {
        $discount = $this->discounts->findByCode($context, $tenant, $code);
        if ($discount === null) {
            if ($strict) {
                throw ValidationException::forField('discount_code', 'Discount code is not valid.');
            }

            return null;
        }

        $user = isset($state['user_uuid']) ? (string) $state['user_uuid'] : '';
        $email = isset($state['email']) ? (string) $state['email'] : '';
        if ((int) ($discount['once_per_buyer'] ?? 0) === 1 && $user === '' && $email === '') {
            if ($strict) {
                throw ValidationException::forField(
                    'discount_code',
                    'This discount is limited to one use per buyer, so the draft needs a customer email or account.'
                );
            }

            return null;
        }

        try {
            $this->discountService->validateForCart(
                $context,
                $discount,
                $this->pricing->discountableBase($lines, null),
                $lines
            );
        } catch (ValidationException $e) {
            if ($strict) {
                throw $e;
            }

            return null;
        }

        return $discount;
    }

    // -----------------------------------------------------------------
    // input normalization
    // -----------------------------------------------------------------

    /**
     * The customer block: `email`, `phone`, `customer_name`, `user_uuid`. Every
     * field is PRESENCE-sensitive (`array_key_exists`, never `isset`) so an
     * explicit `null` clears and an absent key leaves the stored value alone --
     * the two are genuinely different requests.
     *
     * USER ATTACHMENT (design spec §2.3): `user_uuid` must resolve to an ACTIVE
     * user through the framework's `UserProviderInterface`. "Active" follows the
     * framework's own convention (`AdminPermissionMiddleware`): a null status
     * means the store has no opinion and is allowed; any other explicit value
     * must be `active`. Unknown and inactive both raise ONE neutral 422. No
     * provider bound fails closed onto the same 422 -- a draft is never linked
     * to an account this engine could not verify.
     *
     * THE EMAIL/ACCOUNT AGREEMENT GUARD IS EFFECTIVE-STATE, NOT PER-REQUEST.
     * Comparing only the two fields that arrived TOGETHER would leave a trivial
     * two-request bypass: `PATCH {user_uuid}` then `PATCH {email: <foreign>}`
     * (or the reverse) would persist a linked account sitting beside an email
     * that account does not own -- exactly the state §2.3 forbids, and the state
     * that would send a finalize confirmation to an address the account owner
     * never gave. So whenever EITHER field is in play, the guard resolves the
     * EFFECTIVE pair (this request's change if present, otherwise the draft's
     * stored value) and enforces the 409 against that. Clearing either side to
     * null is always allowed -- an unlinked draft with an email, and a linked
     * draft with no email, are both legitimate states.
     *
     * A stored `user_uuid` that no longer resolves (or is no longer active)
     * fails CLOSED when an email is in play: the engine cannot confirm the
     * address belongs to the account, so it refuses rather than persisting an
     * unverifiable pairing. The remedy is to detach or re-attach the user.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $draft the CURRENT stored row; null on
     *     create, where every stored value is null by construction, so the
     *     effective pair is exactly this request's own changes
     * @return array<string,mixed>
     */
    private function customerChanges(array $input, ?array $draft = null): array
    {
        $changes = [];
        $identity = null;

        if (array_key_exists('user_uuid', $input)) {
            $raw = $input['user_uuid'];
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                $changes['user_uuid'] = null;
            } else {
                if (!is_string($raw)) {
                    throw ValidationException::forField('user_uuid', self::UNATTACHABLE_USER_MESSAGE);
                }
                $identity = $this->users?->findByUuid(trim($raw));
                if ($identity === null || !$this->isActive($identity)) {
                    throw ValidationException::forField('user_uuid', self::UNATTACHABLE_USER_MESSAGE);
                }
                $changes['user_uuid'] = trim($raw);
            }
        }

        if (array_key_exists('email', $input)) {
            $raw = $input['email'];
            if ($raw === null || (is_scalar($raw) && trim((string) $raw) === '')) {
                $changes['email'] = null;
            } else {
                if (!is_scalar($raw)) {
                    throw ValidationException::forField('email', 'email must be a valid email address.');
                }
                $email = trim((string) $raw);
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw ValidationException::forField('email', 'email must be a valid email address.');
                }
                $changes['email'] = $email;
            }
        }

        if (array_key_exists('user_uuid', $input) || array_key_exists('email', $input)) {
            $this->assertIdentityAgreement($changes, $draft, $identity);
        }

        if (array_key_exists('customer_name', $input)) {
            $raw = $input['customer_name'];
            if ($raw === null || (is_scalar($raw) && trim((string) $raw) === '')) {
                $changes['customer_name'] = null;
            } else {
                if (!is_scalar($raw)) {
                    throw ValidationException::forField('customer_name', 'customer_name must be a string.');
                }
                $name = trim((string) $raw);
                if (mb_strlen($name) > self::MAX_CUSTOMER_NAME_LENGTH) {
                    throw ValidationException::forField(
                        'customer_name',
                        'customer_name must be at most ' . self::MAX_CUSTOMER_NAME_LENGTH . ' characters.'
                    );
                }
                $changes['customer_name'] = $name;
            }
        }

        if (array_key_exists('phone', $input)) {
            // Both columns are written in the SAME UPDATE, so clearing is
            // atomic -- there is no observable state where one is set and the
            // other is not.
            [$normalized, $display] = DraftPhone::parse($input['phone']);
            $changes['phone_normalized'] = $normalized;
            $changes['phone_display'] = $display;
        }

        return $changes;
    }

    /**
     * The EFFECTIVE-state email/account agreement check -- see
     * {@see self::customerChanges()}'s docblock for why it is effective-state
     * rather than per-request.
     *
     * `$resolved` is the identity this request already looked up (when the
     * request itself supplied `user_uuid`), passed in purely so a
     * user-and-email request never calls the provider twice.
     *
     * @param array<string,mixed> $changes this request's already-validated changes
     * @param array<string,mixed>|null $draft the current stored row
     */
    private function assertIdentityAgreement(array $changes, ?array $draft, ?UserIdentity $resolved): void
    {
        $userUuid = array_key_exists('user_uuid', $changes)
            ? $changes['user_uuid']
            : ($draft['user_uuid'] ?? null);
        $email = array_key_exists('email', $changes)
            ? $changes['email']
            : ($draft['email'] ?? null);

        // Either side absent = nothing to disagree about. This is what keeps
        // "clear the email", "detach the user", and every anonymous walk-in
        // draft legal.
        if (!is_string($userUuid) || $userUuid === '' || !is_string($email) || $email === '') {
            return;
        }

        $identity = $resolved !== null && $resolved->uuid() === $userUuid
            ? $resolved
            : $this->users?->findByUuid($userUuid);

        if ($identity === null || !$this->isActive($identity)) {
            throw DraftConflictException::userEmailMismatch();
        }

        $accountEmail = $identity->email();
        if (
            $accountEmail === null
            || EmailNormalizer::normalize($accountEmail) !== EmailNormalizer::normalize($email)
        ) {
            throw DraftConflictException::userEmailMismatch();
        }
    }

    /** The framework's own "active" convention -- see the class docblock. */
    private function isActive(UserIdentity $identity): bool
    {
        $status = $identity->status();

        return $status === null || $status === 'active';
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $draft */
    private function expectedRevision(array $input, array $draft): int
    {
        if (!array_key_exists('expected_revision', $input) || $input['expected_revision'] === null) {
            return (int) $draft['draft_revision'];
        }

        $raw = $input['expected_revision'];
        if (is_int($raw) && $raw >= 0) {
            return $raw;
        }
        if (is_string($raw) && ctype_digit($raw)) {
            return (int) $raw;
        }

        throw ValidationException::forField('expected_revision', 'expected_revision must be a non-negative integer.');
    }

    private function assertMode(mixed $raw): string
    {
        $mode = is_scalar($raw) ? (string) $raw : '';
        if (!in_array($mode, self::MODES, true)) {
            throw ValidationException::forField(
                'fulfillment_mode',
                'fulfillment_mode must be one of: ' . implode(', ', self::MODES) . '.'
            );
        }

        return $mode;
    }

    private function assertQuantity(mixed $raw): int
    {
        if (is_int($raw) && $raw >= 1) {
            return $raw;
        }
        if (is_string($raw) && ctype_digit($raw) && (int) $raw >= 1) {
            return (int) $raw;
        }

        throw ValidationException::forField('quantity', 'quantity must be a positive integer.');
    }

    /** @return list<array<string,mixed>> */
    private function assertSelections(mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw ValidationException::forField('addons', 'addons must be a list of selections.');
        }
        foreach ($raw as $selection) {
            if (!is_array($selection)) {
                throw ValidationException::forField('addons', 'addons must be a list of selections.');
            }
        }

        /** @var list<array<string,mixed>> $raw */
        return $raw;
    }

    private function requiredString(mixed $raw, string $field): string
    {
        if (!is_string($raw) || trim($raw) === '') {
            throw ValidationException::forField($field, "{$field} is required.");
        }

        return trim($raw);
    }

    /**
     * The optional claim location (stock locations spec §7.5). Presence-sensitive
     * like every other draft field: absent = unchanged/unset, explicit null (or
     * blank) = no location (finalize then claims from the default), a string must
     * be an ACTIVE location of this tenant -- an unknown, foreign or archived
     * uuid is a 422 on `stock_location_uuid` (the resolver's field error, ruling R12).
     *
     * @param array<string,mixed> $input
     * @return array<string,string|null>
     */
    private function stockLocationChange(ApplicationContext $context, string $tenant, array $input): array
    {
        if (!array_key_exists('stock_location_uuid', $input)) {
            return [];
        }

        $value = $this->nullableString($input['stock_location_uuid'], 'stock_location_uuid');
        if ($value === null) {
            return ['stock_location_uuid' => null];
        }

        return [
            'stock_location_uuid' => $this->locations->resolveActive($context, $tenant, $value, 'stock_location_uuid'),
        ];
    }

    private function nullableString(mixed $raw, string $field): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (!is_scalar($raw)) {
            throw ValidationException::forField($field, "{$field} must be a string.");
        }
        $value = trim((string) $raw);

        return $value === '' ? null : $value;
    }

    /**
     * Reconstruct RAW addon selections from a persisted canonical snapshot, so
     * a re-resolution runs the snapshot back through
     * {@see PurchasableLineResolver::resolveSelections()}'s current-definition
     * path -- which is exactly how addon drift becomes visible instead of being
     * silently preserved.
     *
     * @return list<array<string,mixed>>
     */
    private function selectionsFromSnapshot(mixed $snapshot): array
    {
        if (!is_array($snapshot)) {
            return [];
        }

        $selections = [];
        foreach ($snapshot as $entry) {
            if (!is_array($entry) || !isset($entry['addon_uuid'])) {
                continue;
            }
            $selection = ['addon_uuid' => (string) $entry['addon_uuid']];
            if (isset($entry['choice_key'])) {
                $selection['choice_key'] = (string) $entry['choice_key'];
            }
            if (array_key_exists('value', $entry)) {
                $selection['value'] = $entry['value'];
            }
            $selections[] = $selection;
        }

        return $selections;
    }

    // -----------------------------------------------------------------
    // persistence helpers
    // -----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function lineRow(string $lineUuid, string $orderUuid, ResolvedLine $resolved): array
    {
        return array_merge([
            'uuid' => $lineUuid,
            'order_uuid' => $orderUuid,
            'variant_uuid' => $resolved->variantUuid,
        ], $this->lineChanges($resolved));
    }

    /**
     * The advisory snapshot columns a draft line owns. `discount_amount` is
     * {@see self::commit()}'s to write, and the `manual_discount_*` columns are
     * the operator's. `seller_uuid`, `tax_amount`, and every `commission_*`
     * column are deliberately untouched: they are checkout/marketplace attribution written
     * by {@see OrderRepository::insert()}'s partitioned path, and a draft can
     * never carry a marketplace line in the first place ({@see
     * DraftLineEligibility::MARKETPLACE}).
     *
     * `unit_cost` is ADVISORY here like the rest (design spec §5.2): the
     * variant's cost when the line was last resolved. Finalization overwrites
     * it with the authoritative value; after that it never changes.
     *
     * @return array<string,mixed>
     */
    private function lineChanges(ResolvedLine $resolved): array
    {
        return [
            'product_name' => $resolved->productName,
            'sku' => $resolved->sku,
            'option_values' => json_encode($resolved->optionValues, JSON_THROW_ON_ERROR),
            'unit_price' => $resolved->unitPrice,
            'quantity' => $resolved->quantity,
            'line_total' => $resolved->unitPrice * $resolved->quantity,
            'addons' => $resolved->addons === [] ? null : json_encode($resolved->addons, JSON_THROW_ON_ERROR),
            'unit_cost' => $resolved->unitCost,
        ];
    }

    /**
     * The ONE draft lookup. `includeDrafts: true` is the explicit opt-in Task 8
     * built; the status recheck means a finalized or canceled order reaching a
     * draft endpoint gets the SAME non-revealing 404 an unknown or cross-tenant
     * uuid gets. `$lock` takes the row lock (a line operation carrying an
     * `operation_id`), so a concurrent repeat of the same ID waits and then
     * finds the first one's record instead of racing it.
     *
     * @return array<string,mixed>
     */
    private function loadDraft(ApplicationContext $context, string $tenant, string $uuid, bool $lock = false): array
    {
        $order = $lock
            ? $this->orders->findByUuidForUpdate($context, $tenant, $uuid, true)
            : $this->orders->findByUuid($context, $tenant, $uuid, true);
        if ($order === null || (string) $order['status'] !== OrderScope::DRAFT) {
            throw new NotFoundException('Resource not found.');
        }

        return $order;
    }

    /** @return array<string,mixed> */
    private function loadLine(ApplicationContext $context, string $tenant, string $uuid, string $lineUuid): array
    {
        foreach ($this->orders->linesForOrder($context, $tenant, $uuid) as $line) {
            if ((string) $line['uuid'] === $lineUuid) {
                return $line;
            }
        }

        throw new NotFoundException('Resource not found.');
    }

    /**
     * Runs a line operation. With an `operation_id` a unique-key violation on the operation
     * ledger means a concurrent request with the same ID committed first (on a driver with no
     * row lock); the operation is run once more, and now replays it.
     *
     * @param callable(): array<string,mixed> $operation
     * @return array<string,mixed>
     */
    private function withOperation(?string $operationId, callable $operation): array
    {
        if ($operationId === null) {
            return $operation();
        }

        try {
            return $operation();
        } catch (ConstraintViolationException) {
            return $operation();
        }
    }

    /**
     * The current draft when `$operationId` was already applied to this draft, marked as a
     * replay; null when it is new. Runs after the draft is authorised and locked and before the
     * revision check, so a retry carrying its original (now stale) revision still replays. The
     * same ID with a different change is a 409.
     *
     * @return array<string,mixed>|null
     */
    private function replayOperation(
        ApplicationContext $context,
        string $tenant,
        string $uuid,
        string $operationId,
        string $fingerprint
    ): ?array {
        $record = $this->operations->find($context, $tenant, $uuid, $operationId);
        if ($record === null) {
            return null;
        }
        if ((string) $record['request_fingerprint'] !== $fingerprint) {
            throw DraftConflictException::operationIdReuse();
        }

        return $this->present($context, $tenant, $uuid) + ['operation' => [
            'id' => $operationId,
            'line_uuid' => $record['line_uuid'] === null ? null : (string) $record['line_uuid'],
            'replayed' => true,
        ]];
    }

    /**
     * Records an applied operation in the same transaction as its change (after the revision
     * compare-and-set, so a refused change records nothing) and marks the result as new.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function recordOperation(
        ApplicationContext $context,
        string $tenant,
        string $uuid,
        ?string $operationId,
        ?string $fingerprint,
        string $kind,
        string $lineUuid,
        array $result
    ): array {
        if ($operationId === null || $fingerprint === null) {
            return $result;
        }

        $this->operations->record($context, $tenant, $uuid, $operationId, $kind, $lineUuid, $fingerprint);

        return $result + ['operation' => ['id' => $operationId, 'line_uuid' => $lineUuid, 'replayed' => false]];
    }

    /** @return array{order: array<string,mixed>, lines: list<array<string,mixed>>} */
    private function present(ApplicationContext $context, string $tenant, string $uuid): array
    {
        $order = $this->orders->findByUuid($context, $tenant, $uuid, true);
        if ($order === null) {
            throw new NotFoundException('Resource not found.');
        }

        return ['order' => $order, 'lines' => $this->orders->linesForOrder($context, $tenant, $uuid)];
    }
}
