<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Admin;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Events\EventService;
use Glueful\Extensions\Commerce\Cart\AddonSnapshot;
use Glueful\Extensions\Commerce\Events\OrderNoteAdded;
use Glueful\Extensions\Commerce\Http\DTOs\CreateOrderNoteData;
use Glueful\Extensions\Commerce\Http\DTOs\FulfillOrderData;
use Glueful\Extensions\Commerce\Http\DTOs\FulfillSellerOrderData;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Http\DTOs\OrderListQuery;
use Glueful\Extensions\Commerce\Http\DTOs\ProductOrdersQuery;
use Glueful\Extensions\Commerce\Invoices\InvoiceData;
use Glueful\Extensions\Commerce\Invoices\SellerIdentityProvider;
use Glueful\Extensions\Commerce\Inventory\MovementCost;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerOrderFulfillmentService;
use Glueful\Extensions\Commerce\Marketplace\SellerOrderRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookOutboxPublisher;
use Glueful\Extensions\Commerce\Orders\OrderFulfillmentService;
use Glueful\Extensions\Commerce\Orders\OrderPaymentService;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\OrderStateMachine;
use Glueful\Extensions\Commerce\Orders\PaymentLinkRepository;
use Glueful\Extensions\Commerce\Orders\PaymentSessionExposureException;
use Glueful\Extensions\Commerce\Orders\PaymentSessionExposureGuard;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundRepository;
use Glueful\Extensions\Commerce\Pricing\ManualDiscount;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;
use Symfony\Component\HttpFoundation\Request;

final class AdminOrderController
{
    use ReadsAdminInput;
    use ResolvesActor;

    private PaymentSessionExposureGuard $exposure;

    public function __construct(
        private ApplicationContext $context,
        private ?OrderRepository $orders = null,
        private ?StockRepository $stock = null,
        private ?OrderPaymentService $payments = null,
        private ?CurrentTenantResolver $tenants = null,
        private ?RefundRepository $refunds = null,
        private ?SellerIdentityProvider $sellerIdentity = null,
        private ?SellerOrderRepository $sellerOrders = null,
        private ?SellerOrderFulfillmentService $fulfillment = null,
        private ?SellerWebhookOutboxPublisher $webhooks = null,
        private ?ProductRepository $products = null,
        private ?OrderFulfillmentService $orderFulfillment = null,
        ?PaymentSessionExposureGuard $exposure = null,
    ) {
        $this->orders ??= app($context, OrderRepository::class);
        $this->stock ??= app($context, StockRepository::class);
        $this->payments ??= app($context, OrderPaymentService::class);
        $this->tenants ??= container($context)->has(CurrentTenantResolver::class)
            ? container($context)->get(CurrentTenantResolver::class)
            : new SentinelTenantResolver();
        $this->refunds ??= app($context, RefundRepository::class);
        $this->sellerIdentity ??= app($context, SellerIdentityProvider::class);
        // Plain `new`, not `app()`: SellerOrderRepository takes no collaborators of its
        // own, so there is nothing a container resolves that a direct construction
        // wouldn't -- and staying container-free here keeps every pre-existing
        // AdminOrderController test call site (none of which pass this new, appended
        // 8th argument) working unchanged, including ones that DO exercise a real
        // marketplace_partitioned cancel() (e.g. PaymentConfirmationTest).
        $this->sellerOrders ??= new SellerOrderRepository();
        // Same reasoning as $sellerOrders immediately above -- reuses the
        // already-resolved $this->orders/$this->sellerOrders collaborators
        // rather than `app()`, so this appended 9th constructor argument
        // never breaks a pre-existing positional-arg test call site either
        // (design spec §2.8/§2.9, MV2 Task 9).
        $this->fulfillment ??= new SellerOrderFulfillmentService($this->orders, $this->sellerOrders);
        // Appended like $sellerOrders above: zero-collaborator construction keeps every
        // pre-existing positional-arg test call site working unchanged.
        $this->products ??= new ProductRepository();
        // Same reasoning again (admin-order-creation cycle 2, Task 5): reuses the
        // already-resolved $this->orders collaborator rather than `app()`, so this
        // appended 11th constructor argument never breaks a pre-existing
        // positional-arg test call site either.
        $this->orderFulfillment ??= new OrderFulfillmentService($this->orders);
        // Payment-links Task 8 (design spec §2.2). Appended optional like every
        // collaborator above, but defaulting to a REAL guard rather than to
        // null: `cancel()` is one of the engine's two non-draft cancellation
        // authorities, and a null guard would be a call site that silently
        // bypasses the policy. Both of the guard's own collaborators are
        // stateless, so direct construction is equivalent to the container's
        // shared instances -- and it keeps every pre-existing positional-arg
        // test call site working unchanged.
        $this->exposure = $exposure ?? new PaymentSessionExposureGuard(
            new PaymentLinkRepository(),
            $this->orders
        );
    }

    #[ApiOperation(summary: 'List orders', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Orders retrieved')]
    public function index(OrderListQuery $query, Request $request): Response
    {
        $page = max(1, $query->page ?? 1);
        $perPage = max(1, min(100, $query->per_page ?? 24));
        $result = $this->orders->paginatedFor(
            $this->context,
            $this->tenants->tenantUuid($this->context),
            array_filter(['status' => $query->status], static fn (mixed $value): bool => $value !== null),
            $page,
            $perPage
        );

        return Response::paginated(
            array_map([OrderProjection::class, 'forAdmin'], $result['items']),
            $result['total'],
            $page,
            $perPage,
            null,
            'Orders retrieved'
        );
    }

    #[ApiOperation(summary: 'Recent orders and windowed activity for a product', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Product order activity retrieved')]
    #[ApiResponse(404, description: 'Product not found')]
    public function ordersForProductIndex(ProductOrdersQuery $query, Request $request, string $uuid): Response
    {
        $tenant = $this->tenants->tenantUuid($this->context);
        // Same non-revealing live-product guard as every per-product read (1.5.0 convention).
        if ($this->products->findLiveByUuid($this->context, $tenant, $uuid) === null) {
            throw new NotFoundException('Resource not found.');
        }

        $days = max(1, min(365, $query->days ?? 30));
        $limit = max(1, min(20, $query->per_page ?? 5));
        // PHP-computed UTC cutoff: driver-portable windowing (no DB date functions), mirroring
        // the reports' placed_at-falling-back-to-created_at report-time convention.
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));

        return Response::success([
            'window_days' => $days,
            'summary' => $this->orders->productOrderSummary($this->context, $tenant, $uuid, $cutoff),
            // Wire discipline (1.4.1): recent rows cross the wire through the SAME admin
            // whitelist every order endpoint uses -- never raw commerce_orders rows.
            'recent' => array_map(
                [OrderProjection::class, 'forAdmin'],
                $this->orders->recentForProduct($this->context, $tenant, $uuid, $limit)
            ),
        ], 'Product order activity retrieved');
    }

    #[ApiOperation(summary: 'Get an order', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Order retrieved')]
    #[ApiResponse(404, description: 'Order not found')]
    public function show(Request $request, string $uuid): Response
    {
        $tenant = $this->tenants->tenantUuid($this->context);
        $order = $this->order($uuid);
        // The embed decision below reads the RAW row -- marketplace_partitioned
        // is dropped from the wire by the projection.
        $partitioned = (bool) ($order['marketplace_partitioned'] ?? false);

        $projected = OrderProjection::forAdmin($order);
        $projected['events'] = $this->orders->eventsForOrder($this->context, $tenant, $uuid);
        $projected['lines'] = $this->linesProjection($tenant, $uuid);

        // Marketplace MV2 operator breakdown (design spec §6.2): keyed off the
        // ORDER's OWN marketplace_partitioned snapshot (§2.6), never current
        // activation. `forOrder()` -- not the confirmed-scoped seller read --
        // because the operator surface is full-visibility: an unconfirmed
        // (not-yet-paid) child is included too, unlike the seller/customer
        // surfaces' payment-confirmation gate (§2.12).
        if ($partitioned) {
            $projected['seller_orders'] = array_map(
                fn (array $row): array => $this->sellerOrderProjection($row),
                $this->sellerOrders->forOrder($this->context, $tenant, $uuid)
            );
        }

        return Response::success($projected, 'Order retrieved');
    }

    /**
     * The OPERATOR cancellation authority (design spec §2.2: "the ordinary admin
     * cancel endpoint uses the same guard so it cannot bypass this policy").
     *
     * Three things happen in this order, inside ONE transaction, and the order
     * is the contract:
     *  1. the order is LOCKED and reloaded -- not merely read -- so the guard's
     *     decision and the cancellation are one atomic story rather than two
     *     observations of a moving world;
     *  2. {@see OrderStateMachine} rejects an impossible transition, exactly as
     *     before (an already-canceled order is still the ordinary 409);
     *  3. {@see PaymentSessionExposureGuard} decides. An order whose payment
     *     link already handed a payer a checkout URL refuses an UNACKNOWLEDGED
     *     cancellation with 409 `payment_session_risk_unacknowledged`; with
     *     `accept_late_payment_risk=true` it proceeds and the acknowledgement is
     *     recorded HERE, before a single unit of stock is released.
     *
     * A refusal throws, so the transaction rolls back and nothing -- stock,
     * status, audit -- moved.
     */
    #[ApiOperation(summary: 'Cancel an order', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Order canceled')]
    #[ApiResponse(409, description: 'Invalid order transition or unacknowledged payment-session risk')]
    public function cancel(Request $request, string $uuid): Response
    {
        try {
            $tenant = $this->tenants->tenantUuid($this->context);
            $riskAccepted = $this->acceptsLatePaymentRisk($request);
            $actorUuid = $this->actorUuid($request);
            db($this->context)->transaction(function () use ($tenant, $uuid, $riskAccepted, $actorUuid): void {
                $order = $this->lockedOrder($tenant, $uuid);
                OrderStateMachine::assertTransition((string) $order['status'], 'canceled');
                $this->exposure->authorizeOperatorCancellation(
                    $this->context,
                    $tenant,
                    $order,
                    $riskAccepted,
                    $actorUuid
                );
                $this->releaseStock($tenant, $uuid);
                $this->orders->transition($this->context, $tenant, $uuid, 'canceled');

                // Marketplace MV2 whole-order cancellation fan-out (design spec §2.9):
                // preserved from EITHER supported source state (pending_payment OR
                // paid, both already gated by the assertTransition() above), in the
                // SAME transaction as the parent CAS. Partial (single-seller) cancel
                // is out of scope for MV2 -- every child of a partitioned order is
                // always canceled together. Keys off the ORDER's OWN
                // marketplace_partitioned snapshot, never current activation (§2.6);
                // a non-partitioned order never touches commerce_seller_orders.
                if ((bool) ($order['marketplace_partitioned'] ?? false)) {
                    $this->sellerOrders->cancelAllForOrder($this->context, $tenant, $uuid);
                    $this->captureOrderCanceled($tenant, $uuid, 'operator');
                }
            });

            return Response::success(OrderProjection::forAdmin($this->order($uuid)), 'Order canceled');
        } catch (PaymentSessionExposureException $e) {
            // Caught BEFORE the \DomainException arm below (it is a subclass) so
            // the machine-readable discriminator reaches the client: an operator
            // surface has to tell "this order cannot be canceled at all" apart
            // from "this order can be canceled, but you must say you accept the
            // late-payment risk", and only the second one has a next step.
            return Response::error($e->getMessage(), 409, ['reason' => $e->errorCode]);
        } catch (\DomainException $e) {
            return Response::error($e->getMessage(), 409);
        }
    }

    /**
     * Two cleanup-train Task 4 corrections, both about ANSWERING HONESTLY:
     *
     *  - the draft-blind `order()` precheck (below) is the same non-revealing
     *    404 guard every sibling order endpoint already runs. Without it a DRAFT
     *    uuid fell through to the transition CAS and came back 409 where
     *    `show()`/`addNote()`/`invoiceData()` all 404 -- a draft provably cannot
     *    become paid (`transition()` refuses every draft outright), so the 409
     *    bought nothing and the 409-vs-404 split mildly revealed that a draft
     *    exists at that uuid. It also turns an unknown/cross-tenant uuid into
     *    the ordinary 404 instead of the repository's not-found bubbling out.
     *
     *  - a CONCEDED settlement is a 200, not a 409. `markPaid()` returns `false`
     *    when the order is already paid because a concurrent settlement path won
     *    the `pending_payment -> paid` compare-and-set; the operator asked for
     *    the order to be paid and it is paid, so this endpoint answers with the
     *    paid order and never distinguishes who got there first. Only a genuine
     *    refusal (a canceled or refunded order, an unreachable state) still
     *    raises the `\DomainException` this arm turns into 409.
     */
    #[ApiOperation(summary: 'Mark an order paid', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Order marked paid')]
    #[ApiResponse(404, description: 'Order not found')]
    #[ApiResponse(409, description: 'Invalid order transition')]
    public function markPaid(Request $request, string $uuid): Response
    {
        // Draft-blind, tenant-scoped 404 guard first, before any write.
        $this->order($uuid);

        try {
            $this->payments->markPaid($this->context, $this->tenants->tenantUuid($this->context), $uuid);

            return Response::success(OrderProjection::forAdmin($this->order($uuid)), 'Order marked paid');
        } catch (\DomainException $e) {
            return Response::error($e->getMessage(), 409);
        }
    }

    #[ApiOperation(summary: 'Fulfill an order', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Order fulfilled')]
    #[ApiResponse(409, description: 'Invalid order transition')]
    public function fulfill(FulfillOrderData $input, Request $request, string $uuid): Response
    {
        try {
            $tenant = $this->tenants->tenantUuid($this->context);

            // Marketplace MV2 (design spec §2.9): a partitioned order's parent
            // fulfillment endpoint IS the operator fan-out. The "independent
            // parent-only fulfillment write" below -- a direct transition that
            // flips only the parent's own status/fulfillment_status while never
            // touching a single seller order -- is unreachable here once
            // partitioned; SellerOrderFulfillmentService::fanOutFulfill() claims
            // the parent, fulfills every non-canceled child, and rolls the
            // parent up itself (dispatching its own after-commit events, so no
            // further transaction/dispatch happens on this branch). A premature
            // attempt (order not yet `paid`) is rejected through the SAME
            // OrderStateMachine CAS the rollup's own transition() call already
            // routes through -- caught by the SAME `\DomainException` -> 409
            // idiom below, no new guard required.
            $order = $this->order($uuid);
            if ((bool) ($order['marketplace_partitioned'] ?? false)) {
                $this->fulfillment->fanOutFulfill($this->context, $tenant, $uuid, [
                    'carrier' => null,
                    'tracking_number' => $input->tracking_ref,
                    'tracking_url' => null,
                ], null);

                return Response::success(OrderProjection::forAdmin($this->order($uuid)), 'Order fulfilled');
            }

            // Non-partitioned path: extracted to OrderFulfillmentService (admin-order-creation
            // cycle 2, Task 5) -- it owns the transaction, the tenant-safe precheck, the CAS
            // paid -> fulfilled transition, the raw-row reload, and the exactly-once
            // OrderFulfilled dispatch. This controller never dispatches that event itself.
            $fulfilled = $this->orderFulfillment->fulfill($this->context, $tenant, $uuid, $input->tracking_ref);

            return Response::success(OrderProjection::forAdmin($fulfilled), 'Order fulfilled');
        } catch (\DomainException $e) {
            return Response::error($e->getMessage(), 409);
        }
    }

    #[ApiOperation(summary: 'Fulfill a seller order', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Seller order fulfilled')]
    #[ApiResponse(404, description: 'Order or seller order not found')]
    #[ApiResponse(409, description: 'Seller order is canceled or already fulfilled')]
    public function fulfillSellerOrder(
        FulfillSellerOrderData $input,
        Request $request,
        string $uuid,
        string $sellerOrderUuid
    ): Response {
        try {
            $tenant = $this->tenants->tenantUuid($this->context);

            // Operator seller-order fulfill (design spec §6.2): `$actorSellerUuid
            // = null` -- an operator may fulfill ANY child, unlike the
            // seller-facing SellerOrderController::fulfill() which pins the
            // actor to the route {sellerUuid}.
            $child = $this->fulfillment->fulfill(
                $this->context,
                $tenant,
                $uuid,
                $sellerOrderUuid,
                [
                    'carrier' => $input->carrier,
                    'tracking_number' => $input->tracking_number,
                    'tracking_url' => $input->tracking_url,
                ],
                null
            );

            return Response::success($this->sellerOrderProjection($child), 'Seller order fulfilled');
        } catch (\DomainException $e) {
            return Response::error($e->getMessage(), 409);
        }
    }

    #[ApiOperation(summary: 'Add a note to an order', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Note added')]
    #[ApiResponse(404, description: 'Order not found')]
    #[ApiResponse(422, description: 'Validation failed')]
    public function addNote(CreateOrderNoteData $input, Request $request, string $uuid): Response
    {
        // Tenant-scoped 404 guard first (non-revealing), before any validation or write.
        $order = $this->order($uuid);

        if ($input->notify && $input->visibility !== 'customer') {
            return Response::validation([
                'notify' => 'notify requires visibility to be customer.',
            ]);
        }

        $actorUuid = $this->actorUuid($request);
        $note = [
            'body' => $input->body,
            'visibility' => $input->visibility,
            'notify' => $input->notify,
            'actor_uuid' => $actorUuid,
        ];

        $this->orders->recordEvent($this->context, $uuid, 'note.added', $note, $actorUuid, $input->visibility);

        // recordEvent() is not transactional, so it's already durable by the time we get
        // here; dispatching directly (no afterCommit) is correct.
        if ($input->notify) {
            $this->dispatch(new OrderNoteAdded($order, $note));
        }

        return Response::success(['order_uuid' => $uuid, 'note' => $note], 'Note added');
    }

    #[ApiOperation(summary: "Get an order's notes", tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Notes retrieved')]
    #[ApiResponse(404, description: 'Order not found')]
    public function notes(Request $request, string $uuid): Response
    {
        $tenant = $this->tenants->tenantUuid($this->context);
        // Tenant-scoped 404 guard first (non-revealing), before any further reads.
        $this->order($uuid);

        $notes = array_values(array_filter(
            $this->orders->eventsForOrder($this->context, $tenant, $uuid),
            static fn (array $event): bool => ($event['type'] ?? null) === 'note.added'
        ));

        return Response::success($notes, 'Notes retrieved');
    }

    #[ApiOperation(summary: 'Get invoice data for an order', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Invoice data retrieved')]
    #[ApiResponse(404, description: 'Order not found')]
    public function invoiceData(Request $request, string $uuid): Response
    {
        $tenant = $this->tenants->tenantUuid($this->context);
        // Tenant-scoped 404 guard first (non-revealing), before any further reads.
        $order = $this->order($uuid);
        $lines = $this->orders->linesForOrder($this->context, $tenant, $uuid);
        $refunds = $this->refunds->listForOrder($this->context, $tenant, $uuid);
        $seller = $this->sellerIdentity->forTenant($this->context, $tenant);

        return Response::success(
            InvoiceData::build($this->context, $order, $lines, $refunds, $seller),
            'Invoice data retrieved'
        );
    }

    /**
     * Order lines whitelisted to exactly {product_name, sku, quantity, unit_price,
     * line_total, option_values, addons} -- never the internal `id`, `uuid`,
     * `order_uuid`, or `variant_uuid` columns {@see OrderRepository::linesForOrder()}
     * also returns. `addons` gets the same SANITIZED echo per line (design spec §4)
     * -- `{name, field_type?, choice_label?, value?, price_delta}` only, never
     * `addon_uuid`, `choice_key`, choices arrays, status, or any other
     * addon-definition internal. Admin order detail is otherwise the trusted
     * full-visibility surface (see events, above), but line/addon internals carry
     * no operational value here and stay whitelisted just like every other surface.
     * `option_values` is already JSON-decoded to an array by `linesForOrder()`.
     *
     * `unit_cost` (design spec §5.2) is the line's immutable cost snapshot, shown to
     * operators only -- `null` when the variant had no cost at sale time, never 0.
     * The storefront and seller-webhook line shapes never carry it.
     *
     * @return list<array{
     *     uuid: string, product_name: string, sku: string, quantity: int, unit_price: int,
     *     unit_cost: int|null, line_total: int, discount_amount: int,
     *     manual_discount: array<string,mixed>|null, option_values: array<string,mixed>,
     *     addons: list<array<string,mixed>>
     * }>
     */
    private function linesProjection(string $tenant, string $orderUuid): array
    {
        return array_map(static function (array $line): array {
            return [
                // Operator surface keeps the line uuid: refund line attribution
                // (CreateRefundData.lines[].order_line_uuid) is built from it.
                'uuid' => (string) ($line['uuid'] ?? ''),
                'product_name' => (string) ($line['product_name'] ?? ''),
                'sku' => (string) ($line['sku'] ?? ''),
                'quantity' => (int) ($line['quantity'] ?? 0),
                'unit_price' => (int) ($line['unit_price'] ?? 0),
                'unit_cost' => isset($line['unit_cost']) ? (int) $line['unit_cost'] : null,
                'line_total' => (int) ($line['line_total'] ?? 0),
                'discount_amount' => (int) ($line['discount_amount'] ?? 0),
                'manual_discount' => ManualDiscount::project($line),
                'option_values' => is_array($line['option_values'] ?? null) ? $line['option_values'] : [],
                'addons' => AddonSnapshot::sanitize(is_array($line['addons'] ?? null) ? $line['addons'] : []),
            ];
        }, $this->orders->linesForOrder($this->context, $tenant, $orderUuid));
    }

    /**
     * Operator-trusted seller-order breakdown row (design spec §6.2), shared
     * by `show()`'s `seller_orders[]` list and `fulfillSellerOrder()`'s own
     * response. Unlike the seller-facing
     * {@see \Glueful\Extensions\Commerce\Marketplace\SellerOrderService}'s
     * projections, the operator surface is FULL-visibility -- `seller_uuid`
     * is included (a seller already knows which seller it is; an operator
     * needs to be told), as is every allocated money/fulfillment/status
     * column. Still built field by field, never a raw row spread -- the
     * internal `id`, `tenant_uuid`, `order_uuid` (redundant -- already the
     * enclosing order), and `revision` (a pure concurrency-control internal)
     * columns are excluded on principle, matching every other projection in
     * this codebase.
     *
     * `commission_amount`/`net` (design spec §6.1, MV3 Task 11): the child's
     * own immutable checkout-time commission snapshot sum (§2.4) and the
     * operator-facing net figure derived from it (`attributed_total -
     * commission_amount`) -- never re-resolved from current policy, exactly
     * like the ledger's own `commission_reversal` math (§2.8) always derives
     * from these SAME snapshots, never live policy.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function sellerOrderProjection(array $row): array
    {
        $attributedTotal = (int) $row['attributed_total'];
        $commissionAmount = (int) ($row['commission_amount'] ?? 0);

        return [
            'uuid' => (string) $row['uuid'],
            'seller_uuid' => (string) $row['seller_uuid'],
            'seller_name' => (string) $row['seller_name_snapshot'],
            'partition_number' => (int) $row['partition_number'],
            'seller_reference' => (string) $row['seller_reference'],
            'currency' => (string) $row['currency'],
            'allocated_subtotal' => (int) $row['subtotal'],
            'allocated_discount' => (int) $row['allocated_discount'],
            'allocated_shipping_discount' => (int) $row['allocated_shipping_discount'],
            'allocated_shipping' => (int) $row['allocated_shipping'],
            'allocated_tax' => (int) $row['allocated_tax'],
            'attributed_total' => $attributedTotal,
            'commission_amount' => $commissionAmount,
            'net' => $attributedTotal - $commissionAmount,
            'tax_attribution_method' => (string) $row['tax_attribution_method'],
            'confirmed_at' => $row['confirmed_at'],
            'fulfillment_status' => (string) $row['fulfillment_status'],
            'fulfilled_at' => $row['fulfilled_at'],
            'carrier' => $row['carrier'],
            'tracking_number' => $row['tracking_number'],
            'tracking_url' => $row['tracking_url'],
            'status' => (string) $row['status'],
        ];
    }

    /**
     * `order.canceled` outbox capture (MV5c-2 Task 4, design spec §2.3/§2.4):
     * shared by BOTH cancellation authorities the catalog attributes to this
     * single event type -- this class's own `cancel()` (`$cancellationSource
     * = 'operator'`) and {@see \Glueful\Extensions\Commerce\Orders\ExpiryService::expireStale()}'s
     * own identically-shaped call (`'expired'`) -- called AFTER
     * {@see SellerOrderRepository::cancelAllForOrder()} so the freshly-read
     * rows already carry `status = 'canceled'`. Neither cancellation
     * authority claims a seller revision nor a `LedgerAccountLock` anywhere
     * else in its own transaction (order cancellation posts no ledger
     * entries), so there is no lock-order constraint on this call's
     * placement, unlike the payment/refund/payout capture sites.
     */
    private function captureOrderCanceled(string $tenant, string $orderUuid, string $cancellationSource): void
    {
        if ($this->webhooks === null || $this->sellerOrders === null) {
            return;
        }

        $order = $this->orders->findByUuid($this->context, $tenant, $orderUuid);
        if ($order === null) {
            return;
        }

        $sellerOrderRows = $this->sellerOrders->forOrder($this->context, $tenant, $orderUuid);
        if ($sellerOrderRows === []) {
            return;
        }

        $data = [];
        foreach ($sellerOrderRows as $row) {
            $sellerUuid = (string) $row['seller_uuid'];
            $data[$sellerUuid] = [
                'order_uuid' => $orderUuid,
                'order_number' => (string) ($order['order_number'] ?? ''),
                'currency' => (string) $row['currency'],
                'occurred_at' => (string) ($row['updated_at'] ?? $row['created_at'] ?? ''),
                'seller_order_uuid' => (string) $row['uuid'],
                'seller_reference' => (string) $row['seller_reference'],
                'attributed_total' => (int) $row['attributed_total'],
                'cancellation_source' => $cancellationSource,
            ];
        }

        $this->webhooks->capture($this->context, $tenant, 'order.canceled', [
            'data' => $data,
            'source_ref' => $orderUuid,
        ]);
    }

    private function releaseStock(string $tenant, string $orderUuid): void
    {
        $lines = db($this->context)->table('commerce_order_lines')
            ->where('order_uuid', '=', $orderUuid)
            ->get();
        foreach ($lines as $line) {
            $variantUuid = (string) $line['variant_uuid'];
            if (!$this->stock->isTracked($this->context, $tenant, $variantUuid)) {
                continue;
            }
            $this->stock->restock(
                $this->context,
                $tenant,
                $variantUuid,
                (int) $line['quantity'],
                StockRepository::lineLocation($line),
                'release',
                $orderUuid,
                cost: MovementCost::ofLine($line)
            );
        }
    }

    /**
     * The acknowledgement, parsed STRICTLY: only a real boolean true or its
     * ordinary wire spellings (`"true"`, `"1"`, `"on"`, `"yes"`) count.
     * `filter_var()`'s NULL_ON_FAILURE mode is what makes that exact -- a bare
     * presence, a `"false"`, a `0`, or an empty string are all NOT an
     * acknowledgement, and an operator surface must not be able to acquire one
     * by accident.
     */
    private function acceptsLatePaymentRisk(Request $request): bool
    {
        $raw = $this->input($request)[PaymentSessionExposureGuard::ACKNOWLEDGEMENT_FIELD] ?? null;

        return filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true;
    }

    /**
     * The order under a ROW LOCK, for the cancellation authority. Same
     * non-revealing 404 as {@see self::order()} -- and same draft exclusion, so
     * a draft is not found here at all and stays the exclusive concern of
     * {@see \Glueful\Extensions\Commerce\Orders\DraftOrderService::cancel()}.
     *
     * @return array<string,mixed>
     */
    private function lockedOrder(string $tenant, string $uuid): array
    {
        $order = $this->orders->findByUuidForUpdate($this->context, $tenant, $uuid);
        if ($order === null) {
            throw new NotFoundException('Resource not found.');
        }

        return $order;
    }

    /** @return array<string,mixed> */
    private function order(string $uuid): array
    {
        $order = $this->orders->findByUuid($this->context, $this->tenants->tenantUuid($this->context), $uuid);
        if ($order === null) {
            throw new NotFoundException('Resource not found.');
        }

        return $order;
    }

    private function dispatch(object $event): void
    {
        $container = container($this->context);
        if ($container->has(EventService::class)) {
            $container->get(EventService::class)->dispatch($event);
        }
    }
}
