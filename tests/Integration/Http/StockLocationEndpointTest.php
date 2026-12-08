<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Auth\UserIdentity;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\Admin\AdminProductController;
use Glueful\Extensions\Commerce\Http\Admin\AdminReportController;
use Glueful\Extensions\Commerce\Http\Admin\AdminStockController;
use Glueful\Extensions\Commerce\Http\Admin\AdminStockLocationController;
use Glueful\Extensions\Commerce\Http\Routing\AdminMountProfile;
use Glueful\Extensions\Commerce\Http\Routing\AdminRouteCatalog;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockMovementRepository;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Reports\CustomerReportRepository;
use Glueful\Extensions\Commerce\Reports\ProductSalesReportRepository;
use Glueful\Extensions\Commerce\Reports\SalesReportRepository;
use Glueful\Extensions\Commerce\Reports\StockReportRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceRouterTestCase;
use Glueful\Http\Response;
use Glueful\Routing\Middleware\RequireScopeMiddleware;
use Glueful\Routing\RouteMiddleware;
use Glueful\Routing\Router;
use Symfony\Component\HttpFoundation\Request;

/**
 * Stock locations Task 8 (spec §8): the admin HTTP surface for locations,
 * location-aware adjust, transfers, movement history, the per-location product
 * stock breakdown and the stock-report location filter -- all dispatched
 * through the REAL router, the REAL `AdminRouteCatalog` native mount and the
 * REAL `require_scope` middleware. Locations and stock are created only
 * through the services/endpoints, never by writing `commerce_stock` or
 * `commerce_stock_levels` directly.
 */
final class StockLocationEndpointTest extends CommerceRouterTestCase
{
    private const PREFIX = '/commerce/admin';

    /** The ten keys Task 8 adds: key => [method, path, mode, kind]. */
    private const NEW_ENTRIES = [
        'locations.index' => ['GET', '/locations', 'view', 'json'],
        'locations.store' => ['POST', '/locations', 'manage', 'json'],
        'locations.show' => ['GET', '/locations/{uuid}', 'view', 'json'],
        'locations.update' => ['PATCH', '/locations/{uuid}', 'manage', 'json'],
        'locations.default' => ['POST', '/locations/{uuid}/default', 'manage', 'unusual'],
        'locations.archive' => ['POST', '/locations/{uuid}/archive', 'manage', 'unusual'],
        'locations.unarchive' => ['POST', '/locations/{uuid}/unarchive', 'manage', 'unusual'],
        'stock.transfer' => ['POST', '/stock/transfers', 'manage', 'unusual'],
        'stock.transfers.show' => ['GET', '/stock/transfers/{uuid}', 'view', 'json'],
        'stock.movements' => ['GET', '/stock/movements', 'view', 'json'],
    ];

    private const LOCATION_KEYS = [
        'uuid', 'code', 'name', 'kind', 'address', 'status', 'is_default', 'revision', 'created_at', 'updated_at',
    ];

    // -----------------------------------------------------------------
    // Locations
    // -----------------------------------------------------------------

    public function testLocationCrudLifecycle(): void
    {
        $router = $this->freshRouter();

        $created = $this->call($router, 'POST', '/locations', [
            'name' => 'Warehouse 1',
            'code' => 'WH1',
            'kind' => 'warehouse',
            'address' => ['city' => 'Accra'],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $wh1 = $this->json($created)['data'];
        self::assertEqualsCanonicalizing(self::LOCATION_KEYS, array_keys($wh1));
        self::assertSame('WH1', $wh1['code']);
        self::assertSame('Warehouse 1', $wh1['name']);
        self::assertSame('warehouse', $wh1['kind']);
        self::assertSame(['city' => 'Accra'], $wh1['address']);
        self::assertSame('active', $wh1['status']);
        self::assertFalse($wh1['is_default']);
        self::assertSame(0, $wh1['revision']);

        // Creating a location first materialises the tenant default (Main / MAIN).
        $list = $this->json($this->call($router, 'GET', '/locations'));
        self::assertSame(2, $list['total']);
        self::assertSame(['MAIN', 'WH1'], array_column($list['data'], 'code'));
        self::assertSame([true, false], array_column($list['data'], 'is_default'));
        $main = $list['data'][0];

        self::assertSame(0, $this->json($this->call($router, 'GET', '/locations?status=archived'))['total']);
        self::assertSame(422, $this->call($router, 'GET', '/locations?status=bogus')->getStatusCode());

        $shown = $this->json($this->call($router, 'GET', '/locations/' . $wh1['uuid']))['data'];
        self::assertSame(0, $shown['units_held']);
        self::assertSame('WH1', $shown['code']);

        // Stale revision -> 409; missing revision -> 422; current revision -> 200.
        $stale = $this->call($router, 'PATCH', '/locations/' . $wh1['uuid'], ['revision' => 7, 'name' => 'X']);
        self::assertSame(409, $stale->getStatusCode());
        $wh1Path = '/locations/' . $wh1['uuid'];
        self::assertSame(422, $this->call($router, 'PATCH', $wh1Path, ['name' => 'X'])->getStatusCode());
        $updated = $this->call($router, 'PATCH', $wh1Path, ['revision' => 0, 'name' => 'Warehouse One']);
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getContent());
        self::assertSame('Warehouse One', $this->json($updated)['data']['name']);
        self::assertSame(1, $this->json($updated)['data']['revision']);
        self::assertSame(['city' => 'Accra'], $this->json($updated)['data']['address'], 'absent key is left unchanged');

        // An explicit null clears the address (presence-sensitive partial update).
        $cleared = $this->json($this->call($router, 'PATCH', $wh1Path, ['revision' => 1, 'address' => null]));
        self::assertNull($cleared['data']['address']);

        $default = $this->call($router, 'POST', '/locations/' . $wh1['uuid'] . '/default');
        self::assertSame(200, $default->getStatusCode(), (string) $default->getContent());
        self::assertTrue($this->json($default)['data']['is_default']);
        self::assertFalse(
            $this->json($this->call($router, 'GET', '/locations/' . $main['uuid']))['data']['is_default']
        );

        // The default cannot be archived.
        self::assertSame(409, $this->call($router, 'POST', '/locations/' . $wh1['uuid'] . '/archive')->getStatusCode());

        $archived = $this->call($router, 'POST', '/locations/' . $main['uuid'] . '/archive');
        self::assertSame(200, $archived->getStatusCode(), (string) $archived->getContent());
        self::assertSame('archived', $this->json($archived)['data']['status']);
        self::assertSame(1, $this->json($this->call($router, 'GET', '/locations?status=archived'))['total']);

        $unarchived = $this->call($router, 'POST', '/locations/' . $main['uuid'] . '/unarchive');
        self::assertSame('active', $this->json($unarchived)['data']['status']);

        self::assertSame(404, $this->call($router, 'GET', '/locations/nosuchlocat1')->getStatusCode());
        self::assertSame(404, $this->call($router, 'POST', '/locations/nosuchlocat1/archive')->getStatusCode());
        // A7: an unknown path location is a 404 even when the body has no revision.
        self::assertSame(
            404,
            $this->call($router, 'PATCH', '/locations/nosuchlocat1', ['name' => 'X'])->getStatusCode()
        );
        self::assertSame(
            404,
            $this->call($router, 'PATCH', '/locations/nosuchlocat1', ['revision' => 0, 'name' => 'X'])->getStatusCode()
        );
        self::assertSame(422, $this->call($router, 'POST', '/locations', ['name' => 'No code'])->getStatusCode());
        self::assertSame(
            422,
            $this->call($router, 'POST', '/locations', ['name' => 'Dup', 'code' => 'WH1'])->getStatusCode(),
            'duplicate code'
        );
        self::assertSame(
            422,
            $this->call($router, 'POST', '/locations', ['name' => 'K', 'code' => 'K1', 'kind' => 'depot'])
                ->getStatusCode()
        );
    }

    public function testShowIncludesUnitsHeldAndArchivingAStockedLocationConflicts(): void
    {
        $router = $this->freshRouter();
        $variant = $this->seedTrackedVariant('units-held');
        $wh1 = $this->createLocation($router, 'WH1');

        $this->adjust($router, $variant, 4, $wh1['uuid']);

        self::assertSame(
            4,
            $this->json($this->call($router, 'GET', '/locations/' . $wh1['uuid']))['data']['units_held']
        );
        self::assertSame(409, $this->call($router, 'POST', '/locations/' . $wh1['uuid'] . '/archive')->getStatusCode());
    }

    // -----------------------------------------------------------------
    // Adjust
    // -----------------------------------------------------------------

    public function testAdjustWithLocationReturnsBothQuantities(): void
    {
        $router = $this->freshRouter();
        $variant = $this->seedTrackedVariant('adjust-loc');
        $wh1 = $this->createLocation($router, 'WH1');

        $this->adjust($router, $variant, 5);
        $response = $this->call($router, 'POST', "/stock/{$variant}/adjust", [
            'delta' => 3,
            'location_uuid' => $wh1['uuid'],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->json($response)['data'];
        self::assertSame($variant, $data['variant_uuid']);
        self::assertSame(8, $data['quantity'], 'quantity stays the tenant total');
        self::assertSame($wh1['uuid'], $data['location_uuid']);
        self::assertSame(3, $data['location_quantity']);

        // A negative delta the location cannot cover is a 422; so is an unknown location,
        // as a field error on `location_uuid` (ruling R12).
        self::assertSame(
            422,
            $this->call($router, 'POST', "/stock/{$variant}/adjust", ['delta' => -4, 'location_uuid' => $wh1['uuid']])
                ->getStatusCode()
        );
        $unknown = $this->call(
            $router,
            'POST',
            "/stock/{$variant}/adjust",
            ['delta' => 1, 'location_uuid' => 'nosuchlocat1']
        );
        self::assertSame(422, $unknown->getStatusCode());
        self::assertArrayHasKey('location_uuid', $this->json($unknown)['error']['details']);
    }

    public function testAdjustWithoutLocationResponseIsUnchangedPlusAdditiveKeys(): void
    {
        $router = $this->freshRouter();
        $variant = $this->seedTrackedVariant('adjust-default');

        $response = $this->call($router, 'POST', "/stock/{$variant}/adjust", ['delta' => 5, 'reason' => 'manual']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = $this->json($response);
        self::assertSame('Stock adjusted', $body['message']);
        self::assertSame(
            ['variant_uuid', 'quantity', 'location_uuid', 'location_quantity'],
            array_keys($body['data'])
        );
        self::assertSame($variant, $body['data']['variant_uuid']);
        self::assertSame(5, $body['data']['quantity']);
        self::assertSame($this->defaultLocationUuid($router), $body['data']['location_uuid']);
        self::assertSame(5, $body['data']['location_quantity']);
    }

    public function testAdjustOfUntrackedVariantReportsZeroLocationQuantity(): void
    {
        $router = $this->freshRouter();
        $variant = $this->seedVariant('adjust-digital', 'digital');

        $data = $this->json($this->call($router, 'POST', "/stock/{$variant}/adjust", ['delta' => 2]))['data'];

        self::assertSame(0, $data['location_quantity'], 'untracked variants have no levels');
    }

    // -----------------------------------------------------------------
    // Transfers
    // -----------------------------------------------------------------

    public function testTransferEndpointCreatesThenReplays(): void
    {
        $router = $this->freshRouter();
        $variant = $this->seedTrackedVariant('transfer');
        $wh1 = $this->createLocation($router, 'WH1');
        $main = $this->defaultLocationUuid($router);
        $this->adjust($router, $variant, 10);

        $body = [
            'from' => $main,
            'to' => $wh1['uuid'],
            'idempotency_key' => 'transfer-key-1',
            'reference' => 'TN-0001',
            'lines' => [['variant_uuid' => $variant, 'quantity' => 4]],
        ];

        $first = $this->call($router, 'POST', '/stock/transfers', $body);
        self::assertSame(201, $first->getStatusCode(), (string) $first->getContent());
        $transfer = $this->json($first)['data'];
        self::assertEqualsCanonicalizing(
            ['uuid', 'from_location_uuid', 'to_location_uuid', 'lines', 'reference', 'idempotency_key', 'created_at'],
            array_keys($transfer)
        );
        self::assertArrayNotHasKey('request_hash', $transfer);
        self::assertSame($main, $transfer['from_location_uuid']);
        self::assertSame($wh1['uuid'], $transfer['to_location_uuid']);
        self::assertSame([['variant_uuid' => $variant, 'quantity' => 4]], $transfer['lines']);
        self::assertSame('TN-0001', $transfer['reference']);
        self::assertSame('transfer-key-1', $transfer['idempotency_key']);

        $replay = $this->call($router, 'POST', '/stock/transfers', $body);
        self::assertSame(200, $replay->getStatusCode(), (string) $replay->getContent());
        self::assertSame($transfer, $this->json($replay)['data'], 'a replay returns the same transfer');
        self::assertSame(
            4,
            $this->json($this->call($router, 'GET', '/locations/' . $wh1['uuid']))['data']['units_held']
        );

        $shown = $this->call($router, 'GET', '/stock/transfers/' . $transfer['uuid']);
        self::assertSame(200, $shown->getStatusCode());
        self::assertSame($transfer, $this->json($shown)['data']);
        self::assertSame(404, $this->call($router, 'GET', '/stock/transfers/nosuchtrans1')->getStatusCode());

        // Same key, different body -> 409.
        $mismatch = $this->call($router, 'POST', '/stock/transfers', [
            ...$body,
            'lines' => [['variant_uuid' => $variant, 'quantity' => 1]],
        ]);
        self::assertSame(409, $mismatch->getStatusCode());
    }

    public function testTransferShortageIs422CarryingEveryShortLine(): void
    {
        $router = $this->freshRouter();
        $variant = $this->seedTrackedVariant('transfer-short');
        $wh1 = $this->createLocation($router, 'WH1');
        $this->adjust($router, $variant, 2);

        $response = $this->call($router, 'POST', '/stock/transfers', [
            'from' => $this->defaultLocationUuid($router),
            'to' => $wh1['uuid'],
            'idempotency_key' => 'transfer-short-1',
            'lines' => [['variant_uuid' => $variant, 'quantity' => 5]],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $details = $this->json($response)['error']['details'];
        self::assertArrayHasKey('lines', $details);
        self::assertSame(
            [['variant_uuid' => $variant, 'requested' => 5, 'available' => 2]],
            $details['shortages']
        );
    }

    public function testTransferRequestValidation(): void
    {
        $router = $this->freshRouter();
        $variant = $this->seedTrackedVariant('transfer-validate');
        $wh1 = $this->createLocation($router, 'WH1');
        $main = $this->defaultLocationUuid($router);
        $valid = [
            'from' => $main,
            'to' => $wh1['uuid'],
            'idempotency_key' => 'k',
            'lines' => [['variant_uuid' => $variant, 'quantity' => 1]],
        ];

        $withoutKey = $valid;
        unset($withoutKey['idempotency_key']);
        self::assertSame(422, $this->call($router, 'POST', '/stock/transfers', $withoutKey)->getStatusCode());
        self::assertSame(
            422,
            $this->call($router, 'POST', '/stock/transfers', [...$valid, 'idempotency_key' => ''])->getStatusCode()
        );
        self::assertSame(
            422,
            $this->call($router, 'POST', '/stock/transfers', [...$valid, 'idempotency_key' => str_repeat('k', 65)])
                ->getStatusCode()
        );
        self::assertSame(
            422,
            $this->call($router, 'POST', '/stock/transfers', [...$valid, 'reference' => str_repeat('r', 65)])
                ->getStatusCode()
        );
        $withoutLines = $valid;
        unset($withoutLines['lines']);
        self::assertSame(422, $this->call($router, 'POST', '/stock/transfers', $withoutLines)->getStatusCode());
        self::assertSame(
            422,
            $this->call($router, 'POST', '/stock/transfers', [...$valid, 'to' => $main])->getStatusCode(),
            'from == to is refused by the service'
        );
        // A3: duplicate lines summing past PHP_INT_MAX are a 422 on `lines`, not a 500.
        $overflow = $this->call($router, 'POST', '/stock/transfers', [...$valid, 'lines' => [
            ['variant_uuid' => $variant, 'quantity' => PHP_INT_MAX],
            ['variant_uuid' => $variant, 'quantity' => PHP_INT_MAX],
        ]]);
        self::assertSame(422, $overflow->getStatusCode());
        self::assertArrayHasKey('lines', $this->json($overflow)['error']['details']);
        // Ruling R12: an unknown body location is a field-level 422, not a 404.
        foreach (['from', 'to'] as $field) {
            $unknown = $this->call($router, 'POST', '/stock/transfers', [...$valid, $field => 'nosuchlocat1']);
            self::assertSame(422, $unknown->getStatusCode(), $field);
            self::assertArrayHasKey($field, $this->json($unknown)['error']['details'], $field);
        }
    }

    // -----------------------------------------------------------------
    // Cross-tenant isolation
    // -----------------------------------------------------------------

    public function testAnotherTenantsLocationsAndTransfersAreInvisible(): void
    {
        $routerA = $this->freshRouter();
        $variantA = $this->seedTrackedVariant('xt-a');
        $whA = $this->createLocation($routerA, 'WH1');
        $mainA = $this->defaultLocationUuid($routerA);
        $this->adjust($routerA, $variantA, 10);
        $transferA = $this->json($this->call($routerA, 'POST', '/stock/transfers', [
            'from' => $mainA,
            'to' => $whA['uuid'],
            'idempotency_key' => 'xt-key-1',
            'lines' => [['variant_uuid' => $variantA, 'quantity' => 4]],
        ]))['data'];

        $tenantA = $this->tenant;
        $this->tenant = 'otherTenant1';
        $routerB = $this->freshRouter();
        $variantB = $this->seedTrackedVariant('xt-b');
        $whB = $this->createLocation($routerB, 'BWH');
        $mainB = $this->defaultLocationUuid($routerB);
        $this->adjust($routerB, $variantB, 5);

        // Path lookups stay non-revealing 404s.
        self::assertSame(404, $this->call($routerB, 'GET', '/locations/' . $whA['uuid'])->getStatusCode());
        self::assertSame(404, $this->call($routerB, 'GET', '/locations/' . $mainA)->getStatusCode());
        self::assertSame(404, $this->call($routerB, 'GET', '/stock/transfers/' . $transferA['uuid'])->getStatusCode());

        // The index lists only this tenant's locations, in every status filter.
        foreach (['', '?status=active', '?status=archived'] as $filter) {
            $listed = array_column($this->json($this->call($routerB, 'GET', '/locations' . $filter))['data'], 'uuid');
            self::assertNotContains($whA['uuid'], $listed, $filter);
            self::assertNotContains($mainA, $listed, $filter);
        }
        self::assertEqualsCanonicalizing(
            [$mainB, $whB['uuid']],
            array_column($this->json($this->call($routerB, 'GET', '/locations'))['data'], 'uuid')
        );

        // Body references to another tenant's location are field-level 422s (ruling R12).
        $adjust = $this->call($routerB, 'POST', "/stock/{$variantB}/adjust", [
            'delta' => 1,
            'location_uuid' => $whA['uuid'],
        ]);
        self::assertSame(422, $adjust->getStatusCode(), (string) $adjust->getContent());
        self::assertArrayHasKey('location_uuid', $this->json($adjust)['error']['details']);

        $body = [
            'from' => $mainB,
            'to' => $whB['uuid'],
            'idempotency_key' => 'xt-key-b',
            'lines' => [['variant_uuid' => $variantB, 'quantity' => 1]],
        ];
        foreach (['from' => $mainA, 'to' => $whA['uuid']] as $field => $foreign) {
            $response = $this->call($routerB, 'POST', '/stock/transfers', [...$body, $field => $foreign]);
            self::assertSame(422, $response->getStatusCode(), $field);
            self::assertArrayHasKey($field, $this->json($response)['error']['details'], $field);
        }

        // Nothing moved on either side.
        self::assertSame(
            0,
            $this->json($this->call($routerB, 'GET', '/locations/' . $whB['uuid']))['data']['units_held']
        );
        self::assertSame(0, $this->json($this->call($routerB, 'GET', '/stock/movements?reason=transfer_in'))['total']);
        $this->tenant = $tenantA;
        $routerA = $this->freshRouter();
        self::assertSame(
            4,
            $this->json($this->call($routerA, 'GET', '/locations/' . $whA['uuid']))['data']['units_held']
        );
        self::assertSame(1, $this->json($this->call($routerA, 'GET', '/stock/movements?reason=transfer_in'))['total']);
    }

    // -----------------------------------------------------------------
    // Movements
    // -----------------------------------------------------------------

    public function testMovementsEndpointFiltersByLocationAndVariant(): void
    {
        $router = $this->freshRouter();
        $a = $this->seedTrackedVariant('moves-a');
        $b = $this->seedTrackedVariant('moves-b');
        $wh1 = $this->createLocation($router, 'WH1');
        $main = $this->defaultLocationUuid($router);

        $this->adjust($router, $a, 10);
        $this->adjust($router, $b, 7, $wh1['uuid']);
        $transfer = $this->json($this->call($router, 'POST', '/stock/transfers', [
            'from' => $main,
            'to' => $wh1['uuid'],
            'idempotency_key' => 'moves-1',
            'lines' => [['variant_uuid' => $a, 'quantity' => 3]],
        ]))['data'];

        $all = $this->json($this->call($router, 'GET', '/stock/movements'));
        self::assertSame(4, $all['total']);
        self::assertEqualsCanonicalizing(
            [
                'uuid', 'variant_uuid', 'product_uuid', 'product_name', 'sku', 'location_uuid', 'delta', 'reason',
                'reference_uuid', 'unit_cost', 'note', 'created_at',
            ],
            array_keys($all['data'][0])
        );
        self::assertSame(
            ['transfer_in', 'transfer_out', 'adjustment', 'adjustment'],
            array_column($all['data'], 'reason'),
            'newest first'
        );

        $atWh1 = $this->json($this->call($router, 'GET', '/stock/movements?location_uuid=' . $wh1['uuid']));
        self::assertSame(2, $atWh1['total']);
        self::assertSame([$wh1['uuid'], $wh1['uuid']], array_column($atWh1['data'], 'location_uuid'));

        $aAtWh1 = $this->json($this->call(
            $router,
            'GET',
            '/stock/movements?variant_uuid=' . $a . '&location_uuid=' . $wh1['uuid']
        ));
        self::assertSame(1, $aAtWh1['total']);
        self::assertSame('transfer_in', $aAtWh1['data'][0]['reason']);
        self::assertSame(3, $aAtWh1['data'][0]['delta']);
        self::assertSame($transfer['uuid'], $aAtWh1['data'][0]['reference_uuid']);

        $out = $this->json($this->call($router, 'GET', '/stock/movements?reason=transfer_out'));
        self::assertSame(1, $out['total']);
        self::assertSame(-3, $out['data'][0]['delta']);

        $today = gmdate('Y-m-d');
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $tomorrow = gmdate('Y-m-d', time() + 86400);
        self::assertSame(
            4,
            $this->json($this->call($router, 'GET', "/stock/movements?from={$today}&to={$today}"))['total']
        );
        self::assertSame(0, $this->json($this->call($router, 'GET', "/stock/movements?to={$yesterday}"))['total']);
        self::assertSame(0, $this->json($this->call($router, 'GET', "/stock/movements?from={$tomorrow}"))['total']);
        self::assertSame(422, $this->call($router, 'GET', '/stock/movements?from=yesterday')->getStatusCode());

        $paged = $this->json($this->call($router, 'GET', '/stock/movements?per_page=3&page=2'));
        self::assertSame(4, $paged['total']);
        self::assertCount(1, $paged['data']);

        // Tenant-scoped: another tenant sees none of it.
        $this->tenant = 'otherTenant1';
        self::assertSame(0, $this->json($this->call($this->freshRouter(), 'GET', '/stock/movements'))['total']);
    }

    // -----------------------------------------------------------------
    // Product stock + stock report
    // -----------------------------------------------------------------

    public function testProductStockIncludesLocationsBreakdown(): void
    {
        $router = $this->freshRouter();
        $product = $this->seedProductWith('breakdown', 'physical');
        $variant = (string) $product['variants'][0]['uuid'];
        $wh1 = $this->createLocation($router, 'WH1');
        $main = $this->defaultLocationUuid($router);
        $this->adjust($router, $variant, 6);
        $this->adjust($router, $variant, 4, $wh1['uuid']);

        $digital = $this->seedProductWith('breakdown-digital', 'digital');

        $item = $this->json(
            $this->call($router, 'GET', '/products/' . $product['uuid'] . '/stock')
        )['data']['items'][0];
        self::assertSame(['variant_uuid', 'tracked', 'quantity', 'locations'], array_keys($item));
        self::assertSame(10, $item['quantity']);
        self::assertSame(
            [['location_uuid' => $main, 'quantity' => 6], ['location_uuid' => $wh1['uuid'], 'quantity' => 4]],
            $item['locations']
        );

        $digitalItem = $this->json(
            $this->call($router, 'GET', '/products/' . $digital['uuid'] . '/stock')
        )['data']['items'][0];
        self::assertSame([], $digitalItem['locations']);
    }

    public function testStockReportLocationFilterExcludesNeverStockedVariants(): void
    {
        $router = $this->freshRouter();
        $onlyMain = $this->seedTrackedVariant('report-main');
        $emptiedAtWh1 = $this->seedTrackedVariant('report-emptied');
        $lowAtWh1 = $this->seedTrackedVariant('report-low');
        $wh1 = $this->createLocation($router, 'WH1');

        $this->adjust($router, $onlyMain, 1);                  // total 1, never at WH1
        $this->adjust($router, $emptiedAtWh1, 5);              // total 5 (above threshold)
        $this->adjust($router, $emptiedAtWh1, 3, $wh1['uuid']);
        $this->adjust($router, $emptiedAtWh1, -3, $wh1['uuid']); // WH1 level 0
        $this->adjust($router, $lowAtWh1, 10);
        $this->adjust($router, $lowAtWh1, 1, $wh1['uuid']);    // WH1 level 1, total 11

        $unfiltered = $this->json($this->call($router, 'GET', '/reports/stock'));
        self::assertSame([$onlyMain], array_column($unfiltered['data'], 'variant_uuid'));

        $filtered = $this->json($this->call($router, 'GET', '/reports/stock?location_uuid=' . $wh1['uuid']));
        self::assertSame(2, $filtered['total']);
        self::assertSame([$emptiedAtWh1, $lowAtWh1], array_column($filtered['data'], 'variant_uuid'));
        self::assertSame([0, 1], array_column($filtered['data'], 'quantity'), 'the level quantity, not the total');
        self::assertSame(['out_of_stock', 'low_stock'], array_column($filtered['data'], 'status'));

        $outOnly = $this->json(
            $this->call($router, 'GET', '/reports/stock?status=out_of_stock&location_uuid=' . $wh1['uuid'])
        );
        self::assertSame([$emptiedAtWh1], array_column($outOnly['data'], 'variant_uuid'));
    }

    // -----------------------------------------------------------------
    // Routing, permissions, mounts
    // -----------------------------------------------------------------

    public function testCatalogDeclaresTheNewEntriesExactly(): void
    {
        $byKey = [];
        foreach (AdminRouteCatalog::entries() as $entry) {
            $byKey[$entry->key] = $entry;
        }

        foreach (self::NEW_ENTRIES as $key => [$method, $path, $mode, $kind]) {
            self::assertArrayHasKey($key, $byKey, $key);
            self::assertSame($method, $byKey[$key]->method, $key);
            self::assertSame($path, $byKey[$key]->path, $key);
            self::assertSame($mode, $byKey[$key]->mode, $key);
            self::assertSame($kind, $byKey[$key]->kind, $key);
            self::assertSame('inventory', $byKey[$key]->domain, $key);
        }
    }

    public function testTransferAndMovementPathsAreNotSwallowedByVariantStockRoutes(): void
    {
        $router = $this->freshRouter();

        foreach (
            [
                ['POST', '/stock/transfers', 'transfer'],
                ['GET', '/stock/movements', 'movements'],
                ['GET', '/stock/transfers/abcdefghijkl', 'showTransfer'],
                ['POST', '/stock/abcdefghijkl/adjust', 'adjust'],
            ] as [$method, $path, $action]
        ) {
            $match = $router->match(Request::create(self::PREFIX . $path, $method));
            self::assertNotNull($match, "{$method} {$path} must match");
            $handler = $match['route']->getHandler();
            self::assertSame([AdminStockController::class, $action], $handler, "{$method} {$path}");
        }

        // And over the wire: neither path reaches `adjust`.
        self::assertSame(200, $this->call($router, 'GET', '/stock/movements')->getStatusCode());
        self::assertSame(422, $this->call($router, 'POST', '/stock/transfers', [])->getStatusCode());
    }

    public function testNewRoutesRequireInventoryPermissions(): void
    {
        $router = $this->freshRouter();
        $location = $this->createLocation($router, 'WH1');

        foreach (self::NEW_ENTRIES as $key => [$method, $path, $mode]) {
            $uri = str_replace('{uuid}', $location['uuid'], $path);

            $unscoped = $this->call($router, $method, $uri, [], null);
            self::assertSame(403, $unscoped->getStatusCode(), "{$key} without any scope");

            $readOnly = $this->call($router, $method, $uri, [], 'commerce:read');
            if ($mode === 'manage') {
                self::assertSame(403, $readOnly->getStatusCode(), "{$key} is manage-only");
            } else {
                self::assertNotSame(403, $readOnly->getStatusCode(), "{$key} is readable with commerce:read");
                self::assertNotSame(401, $readOnly->getStatusCode(), $key);
            }
        }

        $anonymous = Request::create(self::PREFIX . '/locations', 'GET');
        self::assertSame(401, $this->dispatch($router, $anonymous)->getStatusCode());
    }

    public function testRestrictedMountWithoutNewKeysDoesNotExposeThem(): void
    {
        $this->freshRouter(); // binds the controllers + middleware the mount resolves

        $restricted = new Router($this->contextContainer());
        AdminRouteCatalog::mount($restricted, AdminMountProfile::restricted(
            '/host/commerce',
            'host.commerce.',
            ['auth'],
            ['view' => 'require_scope:commerce:read', 'manage' => 'require_scope:commerce:write'],
            ['stock.adjust', 'products.stock.index', 'reports.stock'],
        ));

        $paths = array_map(
            static fn (array $route): string => $route['method'] . ' ' . $route['path'],
            $restricted->getAllRoutes()
        );
        self::assertCount(3, $paths);
        foreach (self::NEW_ENTRIES as $key => [$method, $path]) {
            self::assertNotContains("{$method} /host/commerce{$path}", $paths, "{$key} must stay unmounted");
        }

        $request = $this->scopedRequest('GET', '/host/commerce/stock/movements', [], 'commerce:write');
        self::assertSame(404, $this->dispatch($restricted, $request)->getStatusCode());

        // Allowlisting a new key is what mounts it.
        $opted = new Router($this->contextContainer());
        AdminRouteCatalog::mount($opted, AdminMountProfile::restricted(
            '/host/commerce',
            'host.commerce.',
            ['auth'],
            ['view' => 'require_scope:commerce:read', 'manage' => 'require_scope:commerce:write'],
            ['stock.movements'],
        ));
        $request = $this->scopedRequest('GET', '/host/commerce/stock/movements', [], 'commerce:read');
        self::assertSame(200, $this->dispatch($opted, $request)->getStatusCode());
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    protected function freshRouter(): Router
    {
        $tenants = $this->fixedTenant();
        $locationRepository = new StockLocationRepository();
        $resolver = new StockLocationResolver($locationRepository);
        $stock = new StockRepository(null, $resolver);
        $transfers = new StockTransferRepository();
        $inventory = new InventoryService(
            $stock,
            $tenants,
            new VariantRepository(),
            new ProductRepository(),
            null,
            null,
            null,
            $resolver,
            $transfers,
            $locationRepository
        );

        $this->bind('auth', $this->scopedAuthMiddleware());
        $this->bind('require_scope', new RequireScopeMiddleware());
        $this->bind(AdminStockLocationController::class, new AdminStockLocationController(
            $this->context,
            new StockLocationService($locationRepository, $resolver, $tenants),
            $locationRepository,
            $tenants
        ));
        $this->bind(AdminStockController::class, new AdminStockController(
            $this->context,
            $inventory,
            $transfers,
            new StockMovementRepository(),
            $tenants
        ));
        $this->bind(AdminProductController::class, new AdminProductController(
            $this->context,
            $this->buildCatalogService(),
            new ProductRepository(),
            new VariantRepository(),
            $tenants
        ));
        $this->bind(AdminReportController::class, new AdminReportController(
            $this->context,
            new SalesReportRepository(),
            $tenants,
            new ProductSalesReportRepository(),
            new CustomerReportRepository(),
            new StockReportRepository()
        ));

        return parent::freshRouter();
    }

    /** @param array<string,mixed> $body */
    private function call(
        Router $router,
        string $method,
        string $path,
        array $body = [],
        ?string $scopes = 'commerce:write,commerce:read',
    ): Response {
        return $this->dispatch($router, $this->scopedRequest($method, self::PREFIX . $path, $body, $scopes));
    }

    /** @param array<string,mixed> $body */
    private function scopedRequest(string $method, string $uri, array $body, ?string $scopes): Request
    {
        $content = $body === [] && $method === 'GET' ? null : json_encode((object) $body, JSON_THROW_ON_ERROR);
        $request = Request::create($uri, $method, [], [], [], [], $content);
        if ($content !== null) {
            $request->headers->set('Content-Type', 'application/json');
        }
        $request->headers->set('X-Test-User', 'operatorLOC01');
        if ($scopes !== null) {
            $request->headers->set('X-Test-Scopes', $scopes);
        }

        return $request;
    }

    private function scopedAuthMiddleware(): RouteMiddleware
    {
        return new class implements RouteMiddleware {
            public function handle(Request $request, callable $next, mixed ...$params): mixed
            {
                $userUuid = $request->headers->get('X-Test-User');
                if ($userUuid === null || $userUuid === '') {
                    return Response::unauthorized('Authentication required');
                }

                $request->attributes->set('user', ['uuid' => $userUuid]);
                $request->attributes->set('auth.user', new UserIdentity($userUuid));

                $scopes = $request->headers->get('X-Test-Scopes');
                if ($scopes !== null && trim($scopes) !== '') {
                    $request->attributes->set('api_key_scopes', array_map('trim', explode(',', $scopes)));
                }

                return $next($request);
            }
        };
    }

    /** @return array<string,mixed> */
    private function createLocation(Router $router, string $code): array
    {
        $response = $this->call($router, 'POST', '/locations', ['name' => "Location {$code}", 'code' => $code]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response)['data'];
    }

    private function defaultLocationUuid(Router $router): string
    {
        foreach ($this->json($this->call($router, 'GET', '/locations?per_page=100'))['data'] as $location) {
            if ($location['is_default'] === true) {
                return (string) $location['uuid'];
            }
        }

        self::fail('No default location listed.');
    }

    private function adjust(Router $router, string $variant, int $delta, ?string $location = null): void
    {
        $body = ['delta' => $delta];
        if ($location !== null) {
            $body['location_uuid'] = $location;
        }
        $response = $this->call($router, 'POST', "/stock/{$variant}/adjust", $body);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    private function seedTrackedVariant(string $slug): string
    {
        return $this->seedVariant($slug, 'physical');
    }

    private function seedVariant(string $slug, string $type): string
    {
        return (string) $this->seedProductWith($slug, $type)['variants'][0]['uuid'];
    }

    /** @return array<string,mixed> */
    private function seedProductWith(string $slug, string $type): array
    {
        return $this->buildCatalogService()->createProduct($this->context, [
            'slug' => $slug,
            'name' => $slug,
            'type' => $type,
            'status' => 'active',
            'variants' => [[
                'sku' => strtoupper(str_replace('-', '', $slug)),
                'option_values' => [],
                'price' => 1000,
                'currency' => 'USD',
            ]],
        ]);
    }
}
