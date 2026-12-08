<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Auth\UserIdentity;
use Glueful\Extensions\Commerce\Http\Admin\AdminStockController;
use Glueful\Extensions\Commerce\Inventory\MovementCost;
use Glueful\Extensions\Commerce\Inventory\StockMovementRepository;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceRouterTestCase;
use Glueful\Http\Response;
use Glueful\Routing\Middleware\RequireScopeMiddleware;
use Glueful\Routing\RouteMiddleware;
use Glueful\Routing\Router;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cost/barcode/write-off plan, Task 9 (design spec §5.3/§5.4): the admin movement
 * history (`GET /commerce/admin/stock/movements`) adds `unit_cost` (nullable, never 0
 * for unknown) and `note` to every row, and `write_off=1` narrows to the effective
 * write-off set (built-in plus configured), composed with AND alongside the existing
 * filters. Only the admin surface reads movements; no seller or storefront route does.
 *
 * 1.20.0: every row names what moved (`product_uuid`, `product_name`, `sku`), and
 * `GET /commerce/admin/stock/write-offs` totals the write-off movements per reason.
 */
final class StockMovementsEndpointTest extends CommerceRouterTestCase
{
    private const URI = '/commerce/admin/stock/movements';
    private const WRITE_OFFS_URI = '/commerce/admin/stock/write-offs';

    private const ROW_KEYS = [
        'uuid', 'variant_uuid', 'product_uuid', 'product_name', 'sku', 'location_uuid', 'delta', 'reason',
        'reference_uuid', 'unit_cost', 'note', 'created_at',
    ];

    private const REASONS = [
        'sample' => ['direction' => 'decrease', 'write_off' => true],
        'promo' => ['direction' => 'decrease'],
    ];

    public function testRowsIncludeUnitCostAndNote(): void
    {
        $costed = $this->seedVariant('moves-costed', 100);
        $uncosted = $this->seedVariant('moves-uncosted', null);
        $inventory = $this->buildInventoryService();

        $inventory->adjust($this->context, $costed, 10, 'received', null, null, '  pallet 4  ', 250);
        $inventory->adjust($this->context, $costed, -1, 'adjustment');
        $inventory->adjust($this->context, $uncosted, 5, 'received');

        $body = $this->json($this->get());
        self::assertSame(3, $body['total']);
        foreach ($body['data'] as $row) {
            self::assertEqualsCanonicalizing(self::ROW_KEYS, array_keys($row));
        }

        [$unknown, $fromVariant, $receipt] = $body['data'];
        self::assertSame($uncosted, $unknown['variant_uuid']);
        self::assertNull($unknown['unit_cost'], 'unknown cost is null, never 0');
        self::assertNull($unknown['note']);

        self::assertSame(-1, $fromVariant['delta']);
        self::assertSame(100, $fromVariant['unit_cost']);
        self::assertNull($fromVariant['note']);

        self::assertSame('received', $receipt['reason']);
        self::assertSame(250, $receipt['unit_cost']);
        self::assertSame('pallet 4', $receipt['note']);
    }

    public function testRowsNameTheProductAndSku(): void
    {
        $variant = $this->seedVariant('moves-named', null);
        $productUuid = (string) $this->connection->table('commerce_variants')
            ->where('uuid', '=', $variant)->first()['product_uuid'];
        $this->buildInventoryService()->adjust($this->context, $variant, 3, 'received');
        // A movement whose variant row is gone keeps its history, unnamed.
        (new StockRepository())->recordMovement(
            $this->context,
            $this->tenant,
            'gonevariant1',
            -1,
            'order',
            cost: MovementCost::of(null)
        );

        $rows = $this->json($this->get())['data'];
        self::assertCount(2, $rows);
        [$orphan, $named] = $rows;

        self::assertSame($productUuid, $named['product_uuid']);
        self::assertSame('moves-named', $named['product_name']);
        self::assertSame('MOVESNAMED', $named['sku']);
        self::assertNull($orphan['product_uuid']);
        self::assertNull($orphan['product_name']);
        self::assertNull($orphan['sku']);

        // A soft-deleted product still names its history.
        $this->connection->table('commerce_products')
            ->where('uuid', '=', $productUuid)
            ->update(['deleted_at' => gmdate('Y-m-d H:i:s')]);
        $named = $this->json($this->get('?variant_uuid=' . $variant))['data'][0];
        self::assertSame('moves-named', $named['product_name']);
        self::assertSame('MOVESNAMED', $named['sku']);
    }

    public function testWriteOffTotalsPerReasonWithCostCoverage(): void
    {
        $this->configureReasons(self::REASONS);
        $costed = $this->seedVariant('wo-costed', 100);
        $uncosted = $this->seedVariant('wo-uncosted', null);
        $inventory = $this->buildInventoryService();

        $inventory->adjust($this->context, $costed, 50, 'received');
        $inventory->adjust($this->context, $uncosted, 50, 'received');
        $inventory->adjust($this->context, $costed, -2, 'damaged');
        $inventory->adjust($this->context, $costed, -3, 'damaged');
        $inventory->adjust($this->context, $uncosted, -4, 'damaged');
        $inventory->adjust($this->context, $costed, -1, 'sample');
        // Not write-offs.
        $inventory->adjust($this->context, $costed, -5, 'promo');
        $inventory->adjust($this->context, $costed, -1, 'adjustment');

        $body = $this->writeOffs();

        self::assertSame(
            ['damaged', 'expired', 'spoiled', 'lost', 'theft', 'internal_use', 'sample'],
            array_column($body['reasons'], 'reason'),
            'every effective write-off reason, built-in first then configured'
        );
        $byReason = array_column($body['reasons'], null, 'reason');
        self::assertSame(
            ['reason' => 'damaged', 'movement_count' => 3, 'quantity' => 9, 'cost_minor' => 500,
                'quantity_without_cost' => 4],
            $byReason['damaged']
        );
        self::assertSame(
            ['reason' => 'sample', 'movement_count' => 1, 'quantity' => 1, 'cost_minor' => 100,
                'quantity_without_cost' => 0],
            $byReason['sample']
        );
        self::assertSame(0, $byReason['theft']['quantity']);
        self::assertSame(
            ['movement_count' => 4, 'quantity' => 10, 'cost_minor' => 600, 'quantity_without_cost' => 4],
            $body['totals']
        );

        // Filters.
        self::assertSame(6, $this->writeOffs('?variant_uuid=' . $costed)['totals']['quantity']);
        self::assertSame(4, $this->writeOffs('?variant_uuid=' . $uncosted)['totals']['quantity']);
        $today = gmdate('Y-m-d');
        $tomorrow = gmdate('Y-m-d', time() + 86400);
        self::assertSame(10, $this->writeOffs('?from=' . $today . '&to=' . $today)['totals']['quantity']);
        self::assertSame(0, $this->writeOffs('?from=' . $tomorrow)['totals']['quantity']);
        self::assertSame(0, $this->writeOffs('?location_uuid=nolocation01')['totals']['quantity']);
        self::assertSame(422, $this->getUri(self::WRITE_OFFS_URI . '?from=yesterday')->getStatusCode());

        // Tenant-scoped.
        $this->tenant = 'otherTenant1';
        self::assertSame(0, $this->writeOffs()['totals']['movement_count']);
    }

    public function testWriteOffTotalsFailClosedOnAnInvalidReasonConfig(): void
    {
        $this->configureReasons(['sample' => ['direction' => 'either', 'write_off' => true]]);

        self::assertSame(500, $this->getUri(self::WRITE_OFFS_URI)->getStatusCode());
    }

    public function testWriteOffFilterReturnsOnlyTheEffectiveWriteOffSet(): void
    {
        $this->configureReasons(self::REASONS);
        $variant = $this->seedVariant('moves-writeoff', 100);
        $other = $this->seedVariant('moves-writeoff-other', 100);
        $inventory = $this->buildInventoryService();

        $inventory->adjust($this->context, $variant, 20, 'received');
        $inventory->adjust($this->context, $variant, -1, 'adjustment');
        $inventory->adjust($this->context, $variant, -1, 'damaged');
        $inventory->adjust($this->context, $variant, -1, 'spoiled', null, null, 'fridge failure');
        $inventory->adjust($this->context, $variant, -1, 'sample');
        $inventory->adjust($this->context, $variant, -1, 'promo');
        (new StockRepository())
            ->recordMovement($this->context, $this->tenant, $variant, -2, 'order', cost: MovementCost::of(null));
        $inventory->adjust($this->context, $other, 5, 'received');

        self::assertSame(8, $this->json($this->get())['total']);

        foreach (['1', 'true'] as $truthy) {
            $writeOffs = $this->json($this->get('?write_off=' . $truthy));
            self::assertSame(3, $writeOffs['total']);
            self::assertEqualsCanonicalizing(
                ['damaged', 'spoiled', 'sample'],
                array_column($writeOffs['data'], 'reason')
            );
        }

        self::assertSame(8, $this->json($this->get('?write_off=0'))['total'], 'false applies no filter');

        // Composed with AND alongside the existing filters.
        $spoiled = $this->json($this->get('?write_off=1&reason=spoiled'));
        self::assertSame(1, $spoiled['total']);
        self::assertSame('fridge failure', $spoiled['data'][0]['note']);
        self::assertSame(100, $spoiled['data'][0]['unit_cost']);
        self::assertSame(0, $this->json($this->get('?write_off=1&reason=received'))['total']);
        self::assertSame(0, $this->json($this->get('?write_off=1&variant_uuid=' . $other))['total']);
        self::assertSame(3, $this->json($this->get('?write_off=1&variant_uuid=' . $variant))['total']);
        $tomorrow = gmdate('Y-m-d', time() + 86400);
        self::assertSame(0, $this->json($this->get('?write_off=1&from=' . $tomorrow))['total']);

        self::assertSame(422, $this->get('?write_off=sometimes')->getStatusCode());

        // Tenant-scoped: another tenant's write-off history is empty.
        $this->tenant = 'otherTenant1';
        self::assertSame(0, $this->json($this->get('?write_off=1'))['total']);
    }

    public function testWriteOffFilterWithNoWriteOffMovementsIsEmptyNotAnError(): void
    {
        $variant = $this->seedVariant('moves-none', null);
        $this->buildInventoryService()->adjust($this->context, $variant, 4, 'received');

        $response = $this->get('?write_off=1');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(0, $this->json($response)['total']);
        self::assertSame([], $this->json($response)['data']);
    }

    public function testInvalidReasonConfigFailsOnlyTheWriteOffFilter(): void
    {
        $variant = $this->seedVariant('moves-badconfig', null);
        $this->buildInventoryService()->adjust($this->context, $variant, 4, 'received');
        $this->configureReasons(['sample' => ['direction' => 'either', 'write_off' => true]]);

        $plain = $this->get();
        self::assertSame(200, $plain->getStatusCode(), 'the plain history never resolves the reason set');
        self::assertSame(1, $this->json($plain)['total']);

        // The write-off set is unknowable under an invalid config: refuse, never guess.
        self::assertSame(500, $this->get('?write_off=1')->getStatusCode());
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    protected function freshRouter(): Router
    {
        $tenants = $this->fixedTenant();
        $this->bind('auth', $this->operatorAuthMiddleware());
        $this->bind('require_scope', new RequireScopeMiddleware());
        $this->bind(AdminStockController::class, new AdminStockController(
            $this->context,
            $this->buildInventoryService(),
            new StockTransferRepository(),
            new StockMovementRepository(),
            $tenants
        ));

        return parent::freshRouter();
    }

    private function get(string $query = ''): Response
    {
        return $this->getUri(self::URI . $query);
    }

    /** @return array<string,mixed> the write-off totals payload */
    private function writeOffs(string $query = ''): array
    {
        $response = $this->getUri(self::WRITE_OFFS_URI . $query);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response)['data'];
    }

    private function getUri(string $uri): Response
    {
        $request = Request::create($uri, 'GET');
        $request->headers->set('X-Test-User', 'operatorMOV01');
        $request->headers->set('X-Test-Scopes', 'commerce:read');

        return $this->dispatch($this->freshRouter(), $request);
    }

    /** @param array<string, array<string, mixed>> $reasons */
    private function configureReasons(array $reasons): void
    {
        $this->context->mergeConfigDefaults('commerce', ['stock' => ['adjustment_reasons' => $reasons]]);
    }

    private function seedVariant(string $slug, ?int $cost): string
    {
        $product = $this->buildCatalogService()->createProduct($this->context, [
            'slug' => $slug,
            'name' => $slug,
            'type' => 'physical',
            'status' => 'active',
            'variants' => [[
                'sku' => strtoupper(str_replace('-', '', $slug)),
                'option_values' => [],
                'price' => 1000,
                'currency' => 'USD',
            ]],
        ]);
        $variant = (string) $product['variants'][0]['uuid'];
        if ($cost !== null) {
            $this->connection->table('commerce_variants')
                ->where('uuid', '=', $variant)
                ->update(['cost_price' => $cost]);
        }

        return $variant;
    }

    private function operatorAuthMiddleware(): RouteMiddleware
    {
        return new class implements RouteMiddleware {
            public function handle(Request $request, callable $next, mixed ...$params): mixed
            {
                $userUuid = (string) $request->headers->get('X-Test-User');
                $request->attributes->set('user', ['uuid' => $userUuid]);
                $request->attributes->set('auth.user', new UserIdentity($userUuid));
                $scopes = (string) $request->headers->get('X-Test-Scopes');
                $request->attributes->set('api_key_scopes', array_map('trim', explode(',', $scopes)));

                return $next($request);
            }
        };
    }
}
