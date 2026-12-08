<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Admin;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Http\DTOs\CreateRefundData;
use Glueful\Extensions\Commerce\Http\DTOs\RefundListQuery;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\ConcurrentRefundException;
use Glueful\Extensions\Commerce\Orders\Refunds\IdempotencyConflictException;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundInput;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundOutcomeUnknownException;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundService;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundValidationException;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;
use Symfony\Component\HttpFoundation\Request;

final class AdminRefundController
{
    use ResolvesActor;

    private const MAX_IDEMPOTENCY_KEY_LENGTH = 128;

    public function __construct(
        private ApplicationContext $context,
        private ?OrderRepository $orders = null,
        private ?RefundRepository $refundsRepo = null,
        private ?RefundService $refunds = null,
        private ?CurrentTenantResolver $tenants = null,
    ) {
        $this->orders ??= app($context, OrderRepository::class);
        $this->refundsRepo ??= app($context, RefundRepository::class);
        $this->refunds ??= app($context, RefundService::class);
        $this->tenants ??= container($context)->has(CurrentTenantResolver::class)
            ? container($context)->get(CurrentTenantResolver::class)
            : new SentinelTenantResolver();
    }

    #[ApiOperation(
        summary: 'Issue an order refund',
        description: 'Requires an Idempotency-Key header. Omitting `amount` refunds the remaining balance. '
            . 'Each line returns `quantity` units (0 for a money-only line) and must stay within the order '
            . "line's quantity less the units on that line's earlier non-failed refunds. When lines are "
            . 'sent, the amount not assigned to them must not exceed the order\'s shipping less what earlier '
            . 'refunds left unassigned; a refund with no lines, or on a marketplace-partitioned order (whose '
            . 'unassigned part is marketplace-funded), is not bound by this. Top-level `restock` is the '
            . 'default for every line; a line may set its own `restock` (boolean). A restocking line needs '
            . 'quantity greater than zero, and `restock: true` with no lines is refused.',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(200, description: 'Refund recorded')]
    #[ApiResponse(404, description: 'Order not found')]
    #[ApiResponse(409, description: 'Idempotency conflict or concurrent refund')]
    #[ApiResponse(422, description: 'Validation failed')]
    #[ApiResponse(503, description: 'Refund outcome unknown')]
    public function store(CreateRefundData $input, Request $request, string $uuid): Response
    {
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if ($key === '' || strlen($key) > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
            return Response::validation([
                'idempotency_key' => 'A non-empty Idempotency-Key header (max 128 chars) is required.',
            ]);
        }

        try {
            $lines = $this->validateLines($input->lines);
        } catch (RefundValidationException $e) {
            return Response::validation(['lines' => $e->getMessage()]);
        }

        try {
            $refund = $this->refunds->issue(
                $this->context,
                $uuid,
                new RefundInput($input->amount, $input->reason, $lines, $input->restock),
                $key,
                $this->actorUuid($request)
            );

            return Response::success($refund, 'Refund recorded');
        } catch (IdempotencyConflictException | ConcurrentRefundException $e) {
            return Response::error($e->getMessage(), 409);
        } catch (RefundValidationException $e) {
            return Response::validation(['refund' => $e->getMessage()]);
        } catch (RefundOutcomeUnknownException $e) {
            return Response::error($e->getMessage(), 503);
        }
    }

    #[ApiOperation(summary: 'List refunds for an order', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Refunds retrieved')]
    #[ApiResponse(404, description: 'Order not found')]
    public function index(Request $request, string $uuid): Response
    {
        // Tenant-scoped 404 guard first (non-revealing), before any refund lookup.
        $tenant = $this->tenants->tenantUuid($this->context);
        if ($this->orders->findByUuid($this->context, $tenant, $uuid) === null) {
            throw new NotFoundException('Resource not found.');
        }

        return Response::success(
            $this->refundsRepo->listForOrder($this->context, $tenant, $uuid),
            'Refunds retrieved'
        );
    }

    #[ApiOperation(summary: 'List refunds across orders', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Refunds retrieved')]
    public function list(RefundListQuery $query, Request $request): Response
    {
        $page = max(1, $query->page ?? 1);
        $perPage = max(1, min(100, $query->per_page ?? 24));
        $tenant = $this->tenants->tenantUuid($this->context);
        $result = $this->refundsRepo->paginatedForTenant(
            $this->context,
            $tenant,
            array_filter(
                ['status' => $query->status, 'order' => $query->order, 'from' => $query->from, 'to' => $query->to],
                static fn (mixed $value): bool => $value !== null
            ),
            $page,
            $perPage
        );

        return Response::paginated($result['items'], $result['total'], $page, $perPage, null, 'Refunds retrieved');
    }

    #[ApiOperation(summary: 'Get a refund', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Refund retrieved')]
    #[ApiResponse(404, description: 'Refund not found')]
    public function show(Request $request, string $uuid): Response
    {
        $tenant = $this->tenants->tenantUuid($this->context);
        $refund = $this->refundsRepo->findByUuid($this->context, $tenant, $uuid);
        if ($refund === null) {
            throw new NotFoundException('Resource not found.');
        }

        return Response::success($refund, 'Refund retrieved');
    }

    /**
     * Shape-checks each raw line element before it reaches {@see RefundInput}: a
     * malformed element (missing/incorrectly-typed key) becomes a 422 via
     * {@see RefundValidationException} rather than a TypeError deep inside
     * RefundService. Nested-DTO support for arbitrary request arrays is pending;
     * validating here is a deliberate, temporary substitute.
     *
     * `restock` is optional per line and only copied through when the line sets it (a null
     * counts as unset): a request without per-line `restock` keeps its pre-existing
     * idempotency fingerprint.
     *
     * @return list<array{order_line_uuid:string,quantity:int,amount:int,restock?:bool}>
     */
    private function validateLines(?array $lines): array
    {
        if ($lines === null) {
            return [];
        }

        $result = [];
        foreach ($lines as $index => $line) {
            if (
                !is_array($line)
                || !isset($line['order_line_uuid'], $line['quantity'], $line['amount'])
                || !is_string($line['order_line_uuid'])
                || !is_int($line['quantity'])
                || !is_int($line['amount'])
            ) {
                throw new RefundValidationException(
                    "lines.{$index}: must include order_line_uuid (string), quantity (int), and amount (int)."
                );
            }

            $parsed = [
                'order_line_uuid' => $line['order_line_uuid'],
                'quantity' => $line['quantity'],
                'amount' => $line['amount'],
            ];
            if (isset($line['restock'])) {
                if (!is_bool($line['restock'])) {
                    throw new RefundValidationException("lines.{$index}.restock: must be a boolean.");
                }
                $parsed['restock'] = $line['restock'];
            }

            $result[] = $parsed;
        }

        return $result;
    }
}
