<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Admin;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Http\DTOs\StockAdjustmentData;
use Glueful\Extensions\Commerce\Http\DTOs\StockMovementListQuery;
use Glueful\Extensions\Commerce\Http\DTOs\StockTransferData;
use Glueful\Extensions\Commerce\Http\DTOs\WriteOffSummaryQuery;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\StockMovementRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferConflictException;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferShortageException;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;
use Glueful\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Stock adjust, transfers, movement history (stock locations spec §8) and write-off totals.
 *
 * `$transfers`/`$movements`/`$tenants` are APPENDED OPTIONAL collaborators (the
 * codebase's convention for widening a constructor), so every pre-existing
 * direct construction stays source-compatible.
 *
 * Error mapping: {@see StockTransferConflictException} -> 409;
 * {@see StockTransferShortageException} -> 422 on `lines` carrying `shortages`;
 * {@see ValidationException} -> the ordinary 422 envelope, which includes an
 * unknown or cross-tenant location referenced in a request body (`location_uuid`,
 * `from`, `to`: a field error, ruling R12). An unknown or cross-tenant transfer in
 * the PATH is the framework's {@see NotFoundException} (404).
 */
final class AdminStockController
{
    public function __construct(
        private ApplicationContext $context,
        private ?InventoryService $inventory = null,
        private ?StockTransferRepository $transfers = null,
        private ?StockMovementRepository $movements = null,
        private ?CurrentTenantResolver $tenants = null,
    ) {
        $this->inventory ??= app($context, InventoryService::class);
        $this->transfers ??= new StockTransferRepository();
        $this->movements ??= new StockMovementRepository();
        $this->tenants ??= container($context)->has(CurrentTenantResolver::class)
            ? container($context)->get(CurrentTenantResolver::class)
            : new SentinelTenantResolver();
    }

    #[ApiOperation(
        summary: 'Adjust variant stock',
        description: 'Adjusts stock at `location_uuid` (omitted: the tenant default location). `quantity` is the '
            . 'variant\'s tenant-wide total afterwards; `location_uuid` is the resolved location and '
            . '`location_quantity` its level afterwards. An untracked variant has no per-location levels, so its '
            . '`location_quantity` is always 0 while `quantity` still reflects the adjustment. An unknown, '
            . 'another tenant\'s or an archived `location_uuid` is a 422 on `location_uuid`; a negative delta the '
            . 'location cannot cover is a 422 on `quantity`. `reason` must be a manual reason (built-in or '
            . 'configured); a system reason or an unknown one is a 422 on `reason`, and a direction-bound reason '
            . 'with a delta of the wrong sign a 422 on `delta`. `unit_cost` (a receipt cost, `>= 0`) is accepted '
            . 'only with `received` and is stored on the movement, never on the variant\'s `cost_price`. `note` '
            . 'is optional free text (trimmed, at most 255 characters). While '
            . '`commerce.stock.adjustment_reasons` is invalid, every adjustment is refused with a 500 and nothing '
            . 'is written.',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(200, description: 'Stock adjusted')]
    #[ApiResponse(
        422,
        description: 'Validation failed (reason, delta, unit_cost, note, or an unknown or archived location_uuid)'
    )]
    public function adjust(StockAdjustmentData $input, Request $request, string $variantUuid): Response
    {
        try {
            $result = $this->inventory->adjustAt(
                $this->context,
                $variantUuid,
                $input->delta,
                $input->reason,
                $input->reference_uuid,
                $input->location_uuid,
                $input->note,
                $input->unit_cost
            );

            return Response::success([
                'variant_uuid' => $variantUuid,
                'quantity' => $result['quantity'],
                'location_uuid' => $result['location_uuid'],
                'location_quantity' => $result['location_quantity'],
            ], 'Stock adjusted');
        } catch (ValidationException $e) {
            return Response::validation($e->firstErrors());
        }
    }

    #[ApiOperation(
        summary: 'Transfer stock between locations',
        description: 'Idempotent on `idempotency_key`: the first request moves the stock and returns 201; '
            . 'repeating it with the same body moves nothing and returns 200 with the same transfer; the same key '
            . 'with a different body is a 409. Only per-location levels move; variant totals never change. A line '
            . 'the source cannot cover is a 422 on `lines` whose `error.details.shortages` lists every short line '
            . 'as `{variant_uuid, requested, available}`; nothing is moved then. An unknown or another tenant\'s '
            . '`from`/`to`, or an archived `to`, is a 422 on that field.',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(201, description: 'Stock transferred')]
    #[ApiResponse(200, description: 'Replay of an already-applied transfer')]
    #[ApiResponse(409, description: 'The idempotency key was already used for a different transfer')]
    #[ApiResponse(
        422,
        description: 'Validation failed (including an unknown from/to location), or insufficient stock at the '
            . 'source (with shortages)'
    )]
    public function transfer(StockTransferData $input, Request $request): Response
    {
        try {
            $result = $this->inventory->transfer(
                $this->context,
                $input->from,
                $input->to,
                $input->lines,
                $input->idempotency_key,
                $input->reference
            );
        } catch (StockTransferConflictException $e) {
            return Response::error($e->getMessage(), 409);
        } catch (StockTransferShortageException $e) {
            return Response::validation($e->firstErrors() + ['shortages' => $e->shortages]);
        } catch (ValidationException $e) {
            return Response::validation($e->firstErrors());
        }

        $transfer = StockLocationProjection::transfer($result['transfer']);

        return $result['replayed']
            ? Response::success($transfer, 'Stock transfer already applied')
            : Response::created($transfer, 'Stock transferred');
    }

    #[ApiOperation(summary: 'Get a stock transfer', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Stock transfer retrieved')]
    #[ApiResponse(404, description: 'Stock transfer not found')]
    public function showTransfer(Request $request, string $uuid): Response
    {
        $row = $this->transfers->find($this->context, $this->tenants->tenantUuid($this->context), $uuid)
            ?? throw new NotFoundException('Stock transfer not found.');

        return Response::success(StockLocationProjection::transfer($row), 'Stock transfer retrieved');
    }

    #[ApiOperation(
        summary: 'List stock movements',
        description: 'Read-only stock movement history, newest first. Each row is '
            . '`{uuid, variant_uuid, product_uuid, product_name, sku, location_uuid, delta, reason, reference_uuid, '
            . 'unit_cost, note, created_at}`; `product_uuid`/`product_name`/`sku` name what moved (null when the '
            . 'variant no longer exists); `unit_cost` is the cost snapshot written with the movement (null when '
            . 'unknown) and `note` the manual-adjustment note. A transfer writes a `transfer_out` and a '
            . '`transfer_in` row per line with `reference_uuid` = the transfer uuid. `write_off=1` returns only '
            . 'write-off reasons (built-in plus configured), combined with the other filters; while '
            . '`commerce.stock.adjustment_reasons` is invalid that filter fails (500) and the unfiltered history '
            . 'still works.',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(200, description: 'Stock movements retrieved')]
    #[ApiResponse(422, description: 'Validation failed')]
    public function movements(StockMovementListQuery $query, Request $request): Response
    {
        $page = max(1, $query->page ?? 1);
        $perPage = max(1, min(100, $query->per_page ?? 24));
        $result = $this->movements->paginate(
            $this->context,
            $this->tenants->tenantUuid($this->context),
            [
                'variant_uuid' => $query->variant_uuid,
                'location_uuid' => $query->location_uuid,
                'reason' => $query->reason,
                'from' => $query->from,
                'to' => $query->to,
                'write_off' => $query->write_off,
            ],
            $page,
            $perPage
        );

        return Response::paginated(
            $result['items'],
            $result['total'],
            $page,
            $perPage,
            null,
            'Stock movements retrieved'
        );
    }

    #[ApiOperation(
        summary: 'Write-off totals',
        description: 'Totals of the write-off movements (built-in plus configured write-off reasons), optionally '
            . 'narrowed by `variant_uuid`, `location_uuid` and inclusive `from`/`to` days (UTC). Returns '
            . '`{reasons: [{reason, movement_count, quantity, cost_minor, quantity_without_cost}], totals: {...}}` '
            . 'with every effective write-off reason listed (zeros included). `quantity` is units written off; '
            . '`cost_minor` values them at each movement\'s cost snapshot and `quantity_without_cost` counts the '
            . 'units with no snapshot, which `cost_minor` leaves out. The two cost figures are removed for '
            . 'callers the cost access policy does not let view costs. While `commerce.stock.adjustment_reasons` '
            . 'is invalid this endpoint fails (500).',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(200, description: 'Write-off totals retrieved')]
    #[ApiResponse(422, description: 'Validation failed')]
    public function writeOffs(WriteOffSummaryQuery $query, Request $request): Response
    {
        $summary = $this->movements->writeOffSummary(
            $this->context,
            $this->tenants->tenantUuid($this->context),
            [
                'variant_uuid' => $query->variant_uuid,
                'location_uuid' => $query->location_uuid,
                'from' => $query->from,
                'to' => $query->to,
            ]
        );

        return Response::success($summary, 'Write-off totals retrieved');
    }
}
