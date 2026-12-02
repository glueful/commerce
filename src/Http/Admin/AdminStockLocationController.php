<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Admin;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Http\DTOs\CreateStockLocationData;
use Glueful\Extensions\Commerce\Http\DTOs\StockLocationListQuery;
use Glueful\Extensions\Commerce\Http\DTOs\UpdateStockLocationData;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationConflictException;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiRequestBody;
use Glueful\Routing\Attributes\ApiResponse;
use Glueful\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Stock location CRUD and lifecycle (stock locations spec §6.1, §8). Every row on
 * the wire goes through {@see StockLocationProjection::location()}.
 *
 * Error mapping, as elsewhere in the admin surface:
 *  - {@see StockLocationConflictException} (stale revision; archiving the default
 *    or a location holding stock) -> 409;
 *  - {@see ValidationException} -> the ordinary 422 field-error envelope;
 *  - an unknown or cross-tenant location in the PATH raises the framework's
 *    {@see NotFoundException}, left to bubble to its 404. These lookups never go
 *    through `StockLocationResolver::resolveActive()`, whose unknown-location
 *    error is a body-field 422 (ruling R12).
 */
final class AdminStockLocationController
{
    use ReadsAdminInput;

    private const UPDATABLE = ['name', 'code', 'kind', 'address'];

    public function __construct(
        private ApplicationContext $context,
        private ?StockLocationService $service = null,
        private ?StockLocationRepository $locations = null,
        private ?CurrentTenantResolver $tenants = null,
    ) {
        $this->service ??= app($context, StockLocationService::class);
        $this->locations ??= app($context, StockLocationRepository::class);
        $this->tenants ??= container($context)->has(CurrentTenantResolver::class)
            ? container($context)->get(CurrentTenantResolver::class)
            : new SentinelTenantResolver();
    }

    #[ApiOperation(summary: 'List stock locations', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Stock locations retrieved')]
    #[ApiResponse(422, description: 'Validation failed')]
    public function index(StockLocationListQuery $query, Request $request): Response
    {
        $page = max(1, $query->page ?? 1);
        $perPage = max(1, min(100, $query->per_page ?? 24));
        $result = $this->locations->paginate(
            $this->context,
            $this->tenants->tenantUuid($this->context),
            $query->status,
            $page,
            $perPage
        );

        return Response::paginated(
            array_map(static fn (array $row): array => StockLocationProjection::location($row), $result['items']),
            $result['total'],
            $page,
            $perPage,
            null,
            'Stock locations retrieved'
        );
    }

    #[ApiOperation(
        summary: 'Get a stock location',
        description: 'Includes `units_held`: the total units held at the location across every variant.',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(200, description: 'Stock location retrieved')]
    #[ApiResponse(404, description: 'Stock location not found')]
    public function show(Request $request, string $uuid): Response
    {
        $tenant = $this->tenants->tenantUuid($this->context);
        $row = $this->locations->find($this->context, $tenant, $uuid)
            ?? throw new NotFoundException('Stock location not found.');

        return Response::success(
            StockLocationProjection::location($row)
                + ['units_held' => $this->locations->unitsHeld($this->context, $tenant, $uuid)],
            'Stock location retrieved'
        );
    }

    #[ApiOperation(
        summary: 'Create a stock location',
        description: 'A tenant\'s first location is always its default (Main / MAIN), created on demand; '
            . 'a location created here is never the default. Use the default endpoint to move it.',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(201, description: 'Stock location created')]
    #[ApiResponse(422, description: 'Validation failed (including a code already in use)')]
    public function store(CreateStockLocationData $input, Request $request): Response
    {
        try {
            $location = $this->service->create($this->context, [
                'name' => $input->name,
                'code' => $input->code,
                'kind' => $input->kind,
                'address' => $input->address,
            ]);

            return Response::created(StockLocationProjection::location($location), 'Stock location created');
        } catch (ValidationException $e) {
            return Response::validation($e->firstErrors());
        }
    }

    /**
     * Partial update read from the RAW body (presence-sensitive: an explicit
     * `address: null` clears it, an absent key leaves it unchanged), exactly as
     * {@see AdminShippingClassController::update()} documents its body.
     */
    #[ApiOperation(summary: 'Update a stock location', tags: ['Commerce Admin'])]
    #[ApiRequestBody(schema: UpdateStockLocationData::class)]
    #[ApiResponse(200, description: 'Stock location updated')]
    #[ApiResponse(404, description: 'Stock location not found')]
    #[ApiResponse(409, description: 'Stock location was modified by another request (stale revision)')]
    #[ApiResponse(422, description: 'Validation failed')]
    public function update(Request $request, string $uuid): Response
    {
        // The path lookup comes first (R12): an unknown or foreign location is a 404
        // whatever the body holds, never a 422 for a missing revision.
        $this->locations->find($this->context, $this->tenants->tenantUuid($this->context), $uuid)
            ?? throw new NotFoundException('Stock location not found.');

        $input = $this->input($request);

        try {
            if (!is_int($input['revision'] ?? null)) {
                throw ValidationException::forField('revision', 'Revision is required and must be an integer.');
            }

            $location = $this->service->update(
                $this->context,
                $uuid,
                $input['revision'],
                array_intersect_key($input, array_flip(self::UPDATABLE))
            );

            return Response::success(StockLocationProjection::location($location), 'Stock location updated');
        } catch (StockLocationConflictException $e) {
            return Response::error($e->getMessage(), 409);
        } catch (ValidationException $e) {
            return Response::validation($e->firstErrors());
        }
    }

    #[ApiOperation(
        summary: 'Make a stock location the default',
        description: 'Moves the tenant default marker to this location in one revision-guarded unit. '
            . 'An archived location cannot become the default.',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(200, description: 'Default stock location changed')]
    #[ApiResponse(404, description: 'Stock location not found')]
    #[ApiResponse(409, description: 'A location was modified by another request')]
    #[ApiResponse(422, description: 'The location is archived')]
    public function makeDefault(Request $request, string $uuid): Response
    {
        return $this->guard(fn (): Response => Response::success(
            StockLocationProjection::location($this->service->makeDefault($this->context, $uuid)),
            'Default stock location changed'
        ));
    }

    #[ApiOperation(
        summary: 'Archive a stock location',
        description: 'Refused (409) for the default location or a location still holding stock. '
            . 'An archived location rejects claims, adjustments, restocks and transfers into it.',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(200, description: 'Stock location archived')]
    #[ApiResponse(404, description: 'Stock location not found')]
    #[ApiResponse(409, description: 'The default location or a location holding stock cannot be archived')]
    public function archive(Request $request, string $uuid): Response
    {
        return $this->guard(fn (): Response => Response::success(
            StockLocationProjection::location($this->service->archive($this->context, $uuid)),
            'Stock location archived'
        ));
    }

    #[ApiOperation(summary: 'Unarchive a stock location', tags: ['Commerce Admin'])]
    #[ApiResponse(200, description: 'Stock location unarchived')]
    #[ApiResponse(404, description: 'Stock location not found')]
    #[ApiResponse(409, description: 'Stock location was modified by another request')]
    public function unarchive(Request $request, string $uuid): Response
    {
        return $this->guard(fn (): Response => Response::success(
            StockLocationProjection::location($this->service->unarchive($this->context, $uuid)),
            'Stock location unarchived'
        ));
    }

    /** @param callable(): Response $operation */
    private function guard(callable $operation): Response
    {
        try {
            return $operation();
        } catch (StockLocationConflictException $e) {
            return Response::error($e->getMessage(), 409);
        } catch (ValidationException $e) {
            return Response::validation($e->firstErrors());
        }
    }
}
