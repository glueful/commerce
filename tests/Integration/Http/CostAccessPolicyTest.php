<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Auth\UserIdentity;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Contracts\CostAccessPolicy;
use Glueful\Extensions\Commerce\Http\Admin\AdminOrderController;
use Glueful\Extensions\Commerce\Http\Admin\AdminProductController;
use Glueful\Extensions\Commerce\Http\Admin\AdminReportController;
use Glueful\Extensions\Commerce\Http\Admin\AdminStockController;
use Glueful\Extensions\Commerce\Http\Middleware\CostAccessMiddleware;
use Glueful\Extensions\Commerce\Http\Routing\AdminMountProfile;
use Glueful\Extensions\Commerce\Http\Routing\AdminRouteCatalog;
use Glueful\Extensions\Commerce\Inventory\StockMovementRepository;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Invoices\ConfigSellerIdentityProvider;
use Glueful\Extensions\Commerce\Orders\OrderPaymentService;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundRepository;
use Glueful\Extensions\Commerce\Reports\CustomerReportRepository;
use Glueful\Extensions\Commerce\Reports\ProductSalesReportRepository;
use Glueful\Extensions\Commerce\Reports\SalesReportRepository;
use Glueful\Extensions\Commerce\Reports\StockReportRepository;
use Glueful\Extensions\Commerce\Support\CostFields;
use Glueful\Extensions\Commerce\Tests\Support\CommerceRouterTestCase;
use Glueful\Http\Response;
use Glueful\Routing\Middleware\RequireScopeMiddleware;
use Glueful\Routing\RouteMiddleware;
use Glueful\Routing\Router;
use Symfony\Component\HttpFoundation\Request;

/**
 * The host's {@see CostAccessPolicy} enforced by Commerce's own cost-access middleware on the
 * admin catalog (native and restricted mounts), through the REAL router pipeline:
 *
 * - default policy: cost visible and writable (native behaviour unchanged);
 * - deny view: every cost-class key is gone from variant/order/movement/report responses,
 *   asserted on the raw body so a cost nested anywhere fails;
 * - deny edit: any write carrying a cost-class key is a 403 with nothing written, while the
 *   same write without cost still succeeds;
 * - the seller surface is never subject to the admin policy.
 */
final class CostAccessPolicyTest extends CommerceRouterTestCase
{
    private const OPERATOR = 'operatorCST01';
    private const COST = 400;
    private const LINE_COST = 700;
    private const FROM = '2026-03-01';
    private const TO = '2026-03-31';

    private string $productUuid = '';
    private string $variantUuid = '';

    protected function setUp(): void
    {
        parent::setUp();

        $product = $this->buildCatalogService()->createProduct($this->context, [
            'slug' => 'cost-access',
            'name' => 'Cost access',
            'type' => 'physical',
            'status' => 'active',
            'variants' => [[
                'sku' => 'COSTACCESS1',
                'option_values' => [],
                'price' => 1000,
                'currency' => 'USD',
                'cost_price' => self::COST,
                'barcode' => '5012345678900',
            ]],
        ]);
        $this->productUuid = (string) $product['uuid'];
        $this->variantUuid = (string) $product['variants'][0]['uuid'];
        self::assertSame(self::COST, $this->costPrice());
    }

    // -----------------------------------------------------------------
    // Default policy: unchanged behaviour
    // -----------------------------------------------------------------

    public function testDefaultPolicyShowsAndAcceptsCost(): void
    {
        $show = $this->call('GET', "/products/{$this->productUuid}");
        self::assertSame(200, $show->getStatusCode(), (string) $show->getContent());
        self::assertSame(self::COST, (int) $this->json($show)['data']['variants'][0]['cost_price']);

        $update = $this->call('PATCH', "/variants/{$this->variantUuid}", ['cost_price' => 450]);
        self::assertSame(200, $update->getStatusCode(), (string) $update->getContent());
        self::assertSame(450, $this->costPrice());
    }

    // -----------------------------------------------------------------
    // Deny view: response redaction
    // -----------------------------------------------------------------

    public function testDenyViewStripsCostFromVariantShowAndList(): void
    {
        $this->usePolicy(view: false, edit: true);

        $show = $this->call('GET', "/products/{$this->productUuid}");
        self::assertSame(200, $show->getStatusCode(), (string) $show->getContent());
        $body = $this->json($show);
        self::assertTrue($body['success']);
        self::assertSame('5012345678900', $body['data']['variants'][0]['barcode']);
        self::assertSame(1000, (int) $body['data']['variants'][0]['price']);
        $this->assertNoCost($show);

        $list = $this->call('GET', '/products');
        self::assertSame(200, $list->getStatusCode(), (string) $list->getContent());
        self::assertNotEmpty($this->json($list)['data']);
        $this->assertNoCost($list);
    }

    public function testDenyViewStripsOrderLineUnitCost(): void
    {
        $this->seedOrderWithCostedLine('ordcstacc001', 'paid', '2026-03-10 10:00:00');

        // Default: the admin order line carries its cost snapshot.
        $visible = $this->call('GET', '/orders/ordcstacc001');
        self::assertSame(200, $visible->getStatusCode(), (string) $visible->getContent());
        self::assertStringContainsString('"unit_cost"', (string) $visible->getContent());

        $this->usePolicy(view: false, edit: true);
        $hidden = $this->call('GET', '/orders/ordcstacc001');
        self::assertSame(200, $hidden->getStatusCode(), (string) $hidden->getContent());
        $lines = $this->json($hidden)['data']['lines'];
        self::assertCount(1, $lines);
        self::assertSame(1000, (int) $lines[0]['unit_price']);
        $this->assertNoCost($hidden);
    }

    public function testDenyViewStripsStockMovementUnitCost(): void
    {
        $this->buildInventoryService()->adjust($this->context, $this->variantUuid, 5, 'received');

        $visible = $this->call('GET', '/stock/movements');
        self::assertSame(200, $visible->getStatusCode(), (string) $visible->getContent());
        self::assertStringContainsString('"unit_cost"', (string) $visible->getContent());

        $this->usePolicy(view: false, edit: true);
        $hidden = $this->call('GET', '/stock/movements');
        self::assertSame(200, $hidden->getStatusCode(), (string) $hidden->getContent());
        self::assertNotEmpty($this->json($hidden)['data']);
        $this->assertNoCost($hidden);
    }

    public function testDenyViewStripsWriteOffCostButKeepsUnitCounts(): void
    {
        $inventory = $this->buildInventoryService();
        $inventory->adjust($this->context, $this->variantUuid, 5, 'received');
        $inventory->adjust($this->context, $this->variantUuid, -2, 'damaged');

        $visible = $this->call('GET', '/stock/write-offs');
        self::assertSame(200, $visible->getStatusCode(), (string) $visible->getContent());
        self::assertSame(2 * self::COST, $this->json($visible)['data']['totals']['cost_minor']);
        self::assertSame(0, $this->json($visible)['data']['totals']['quantity_without_cost']);

        $this->usePolicy(view: false, edit: true);
        $hidden = $this->call('GET', '/stock/write-offs');
        self::assertSame(200, $hidden->getStatusCode(), (string) $hidden->getContent());
        $this->assertNoCost($hidden);
        self::assertSame(
            ['movement_count' => 1, 'quantity' => 2],
            $this->json($hidden)['data']['totals'],
            'unit counts are not cost and stay visible'
        );
    }

    public function testDenyViewStripsProductsReportCostAndMargin(): void
    {
        $this->seedOrderWithCostedLine('ordcstacc002', 'paid', '2026-03-10 10:00:00');
        $path = '/reports/products?from=' . self::FROM . '&to=' . self::TO;

        $visible = $this->call('GET', $path);
        self::assertSame(200, $visible->getStatusCode(), (string) $visible->getContent());
        $item = $this->json($visible)['data'][0];
        self::assertSame(self::LINE_COST, (int) $item['cost_minor']);
        self::assertArrayHasKey('gross_margin_minor', $item);

        $this->usePolicy(view: false, edit: true);
        $hidden = $this->call('GET', $path);
        self::assertSame(200, $hidden->getStatusCode(), (string) $hidden->getContent());
        $item = $this->json($hidden)['data'][0];
        self::assertSame(1000, (int) $item['revenue_minor']);
        $this->assertNoCost($hidden);
    }

    // -----------------------------------------------------------------
    // Deny edit: request refusal
    // -----------------------------------------------------------------

    public function testDenyEditRefusesVariantCreateUpdateAndBulkWithCost(): void
    {
        $this->usePolicy(view: true, edit: false);
        $productsBefore = $this->connection->table('commerce_products')->count();
        $variantsBefore = $this->connection->table('commerce_variants')->count();

        $create = $this->call('POST', '/products', [
            'slug' => 'cost-denied',
            'name' => 'Cost denied',
            'type' => 'physical',
            'status' => 'active',
            'variants' => [[
                'sku' => 'COSTDENIED1',
                'option_values' => [],
                'price' => 900,
                'currency' => 'USD',
                'cost_price' => 100,
            ]],
        ]);
        $this->assertCostRefused($create);
        self::assertSame($productsBefore, $this->connection->table('commerce_products')->count());

        $storeVariant = $this->call('POST', "/products/{$this->productUuid}/variants", [
            'sku' => 'COSTDENIED2',
            'price' => 900,
            'currency' => 'USD',
            'cost_price' => 100,
        ]);
        $this->assertCostRefused($storeVariant);
        self::assertSame($variantsBefore, $this->connection->table('commerce_variants')->count());

        $update = $this->call('PATCH', "/variants/{$this->variantUuid}", ['price' => 1500, 'cost_price' => 1]);
        $this->assertCostRefused($update);
        self::assertSame(self::COST, $this->costPrice());
        self::assertSame(1000, $this->price());

        // An explicit null clears cost -- still a cost write.
        $clear = $this->call('PATCH', "/variants/{$this->variantUuid}", ['cost_price' => null]);
        $this->assertCostRefused($clear);
        self::assertSame(self::COST, $this->costPrice());

        $bulk = $this->call('POST', '/variants/bulk-price', [
            'items' => [['uuid' => $this->variantUuid, 'price' => 1200, 'cost_price' => 1]],
        ]);
        $this->assertCostRefused($bulk);
        self::assertSame(1000, $this->price());
    }

    public function testDenyEditRefusesStockReceiveWithUnitCost(): void
    {
        $this->usePolicy(view: true, edit: false);
        $movementsBefore = $this->connection->table('commerce_stock_movements')->count();

        $response = $this->call('POST', "/stock/{$this->variantUuid}/adjust", [
            'delta' => 10,
            'reason' => 'received',
            'unit_cost' => 250,
        ]);

        $this->assertCostRefused($response);
        self::assertSame($movementsBefore, $this->connection->table('commerce_stock_movements')->count());
    }

    public function testDenyEditStillAllowsTheSameWritesWithoutCost(): void
    {
        $this->usePolicy(view: true, edit: false);

        $update = $this->call('PATCH', "/variants/{$this->variantUuid}", ['price' => 1500]);
        self::assertSame(200, $update->getStatusCode(), (string) $update->getContent());
        self::assertSame(1500, $this->price());
        self::assertSame(self::COST, $this->costPrice());

        $create = $this->call('POST', '/products', [
            'slug' => 'cost-free',
            'name' => 'Cost free',
            'type' => 'physical',
            'status' => 'active',
            'variants' => [['sku' => 'COSTFREE1', 'option_values' => [], 'price' => 900, 'currency' => 'USD']],
        ]);
        self::assertSame(201, $create->getStatusCode(), (string) $create->getContent());

        $bulk = $this->call('POST', '/variants/bulk-price', [
            'items' => [['uuid' => $this->variantUuid, 'price' => 1600]],
        ]);
        self::assertSame(200, $bulk->getStatusCode(), (string) $bulk->getContent());
        self::assertSame(1600, $this->price());

        $receive = $this->call('POST', "/stock/{$this->variantUuid}/adjust", ['delta' => 3, 'reason' => 'received']);
        self::assertLessThan(300, $receive->getStatusCode(), (string) $receive->getContent());
    }

    public function testDenyEditNeverRefusesReads(): void
    {
        $this->usePolicy(view: true, edit: false);

        $show = $this->call('GET', "/products/{$this->productUuid}?cost_price=1");

        self::assertSame(200, $show->getStatusCode(), (string) $show->getContent());
        self::assertSame(self::COST, (int) $this->json($show)['data']['variants'][0]['cost_price']);
    }

    // -----------------------------------------------------------------
    // Host restricted mount + seller surface
    // -----------------------------------------------------------------

    public function testHostRestrictedMountAlsoEnforcesThePolicy(): void
    {
        $this->freshRouter(); // binds the controllers + fake auth/scope
        $router = new Router($this->contextContainer());
        AdminRouteCatalog::mount($router, AdminMountProfile::restricted(
            '/host/commerce',
            'host.commerce.',
            ['auth'],
            ['view' => 'require_scope:commerce:read', 'manage' => 'require_scope:commerce:write'],
            ['products.show', 'variants.update'],
        ));

        $this->usePolicy(view: false, edit: false);

        $show = $this->dispatch(
            $router,
            $this->request('GET', "/host/commerce/products/{$this->productUuid}", [])
        );
        self::assertSame(200, $show->getStatusCode(), (string) $show->getContent());
        self::assertNotEmpty($this->json($show)['data']['variants']);
        $this->assertNoCost($show);

        $update = $this->dispatch(
            $router,
            $this->request('PATCH', "/host/commerce/variants/{$this->variantUuid}", ['cost_price' => 1])
        );
        $this->assertCostRefused($update);
        self::assertSame(self::COST, $this->costPrice());
    }

    public function testSellerSurfaceIgnoresTheAdminPolicy(): void
    {
        $this->enableMarketplace();
        $this->activateWorkspace();
        $seller = $this->seedSeller('cost-access-seller', self::OPERATOR);
        $product = $this->seedProduct((string) $seller['uuid'], 'cost-access-seller-p');
        $variant = (string) $product['variants'][0]['uuid'];
        $this->connection->table('commerce_variants')->where('uuid', '=', $variant)->update(['cost_price' => 321]);

        $this->usePolicy(view: false, edit: false);

        $show = $this->dispatch(
            $this->freshRouter(),
            $this->request('GET', "/commerce/seller/{$seller['uuid']}/products/{$product['uuid']}", [])
        );

        self::assertSame(200, $show->getStatusCode(), (string) $show->getContent());
        self::assertStringContainsString('"cost_price":321', (string) $show->getContent());
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    protected function freshRouter(): Router
    {
        $tenants = $this->fixedTenant();
        $this->bind('auth', $this->scopedAuthMiddleware());
        $this->bind('require_scope', new RequireScopeMiddleware());
        $this->bind(AdminProductController::class, new AdminProductController(
            $this->context,
            $this->buildCatalogService(),
            new ProductRepository(),
            new VariantRepository(),
            $tenants
        ));
        $this->bind(AdminStockController::class, new AdminStockController(
            $this->context,
            $this->buildInventoryService(),
            null,
            new StockMovementRepository(),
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
        $this->bind(AdminOrderController::class, new AdminOrderController(
            $this->context,
            new OrderRepository(),
            new StockRepository(),
            new OrderPaymentService(new OrderRepository()),
            $tenants,
            new RefundRepository(),
            new ConfigSellerIdentityProvider()
        ));

        return parent::freshRouter();
    }

    private function usePolicy(bool $view, bool $edit): void
    {
        $policy = new class ($view, $edit) implements CostAccessPolicy {
            public function __construct(private bool $view, private bool $edit)
            {
            }

            public function canViewCost(ApplicationContext $context, Request $request): bool
            {
                return $this->view;
            }

            public function canEditCost(ApplicationContext $context, Request $request): bool
            {
                return $this->edit;
            }
        };

        $this->bind(CostAccessMiddleware::ALIAS, new CostAccessMiddleware($this->context, $policy));
    }

    /** @param array<string,mixed> $body */
    private function call(string $method, string $path, array $body = []): Response
    {
        return $this->dispatch($this->freshRouter(), $this->request($method, '/commerce/admin' . $path, $body));
    }

    /** @param array<string,mixed> $body */
    private function request(string $method, string $uri, array $body): Request
    {
        $content = $method === 'GET' ? null : json_encode((object) $body, JSON_THROW_ON_ERROR);
        $request = Request::create($uri, $method, [], [], [], [], $content);
        if ($content !== null) {
            $request->headers->set('Content-Type', 'application/json');
        }
        $request->headers->set('X-Test-User', self::OPERATOR);
        $request->headers->set('X-Test-Scopes', 'commerce:write,commerce:read');

        return $request;
    }

    private function scopedAuthMiddleware(): RouteMiddleware
    {
        return new class implements RouteMiddleware {
            public function handle(Request $request, callable $next, mixed ...$params): mixed
            {
                $userUuid = (string) $request->headers->get('X-Test-User', '');
                if ($userUuid === '') {
                    return Response::unauthorized('Authentication required');
                }

                $request->attributes->set('user', ['uuid' => $userUuid]);
                $request->attributes->set('auth.user', new UserIdentity($userUuid));
                $scopes = (string) $request->headers->get('X-Test-Scopes', '');
                if (trim($scopes) !== '') {
                    $request->attributes->set('api_key_scopes', array_map('trim', explode(',', $scopes)));
                }

                return $next($request);
            }
        };
    }

    private function seedOrderWithCostedLine(string $orderUuid, string $status, string $placedAt): void
    {
        $this->connection->table('commerce_orders')->insert([
            'uuid' => $orderUuid,
            'tenant_uuid' => $this->tenant,
            'order_number' => 'ORD-' . $orderUuid,
            'status' => $status,
            'fulfillment_status' => 'unfulfilled',
            'email' => 'buyer@example.com',
            'user_uuid' => null,
            'guest_token_hash' => str_repeat('a', 64),
            'currency' => 'USD',
            'subtotal' => 1000,
            'grand_total' => 1000,
            'placed_at' => $placedAt,
            'created_at' => $placedAt,
        ]);
        $this->connection->table('commerce_order_lines')->insert([
            'uuid' => 'l' . substr($orderUuid, 0, 11),
            'order_uuid' => $orderUuid,
            'variant_uuid' => $this->variantUuid,
            'product_name' => 'Cost access',
            'sku' => 'COSTACCESS1',
            'option_values' => '{}',
            'unit_price' => 1000,
            'unit_cost' => self::LINE_COST,
            'quantity' => 1,
            'line_total' => 1000,
        ]);
    }

    private function assertCostRefused(Response $response): void
    {
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('You are not allowed to set cost fields.', $this->json($response)['message']);
    }

    private function assertNoCost(Response $response): void
    {
        $raw = (string) $response->getContent();
        foreach (CostFields::KEYS as $key) {
            self::assertStringNotContainsString('"' . $key . '"', $raw, "{$key} leaked: {$raw}");
        }
    }

    private function costPrice(): ?int
    {
        $row = $this->connection->table('commerce_variants')->where('uuid', '=', $this->variantUuid)->first();
        self::assertIsArray($row);

        return $row['cost_price'] === null ? null : (int) $row['cost_price'];
    }

    private function price(): int
    {
        $row = $this->connection->table('commerce_variants')->where('uuid', '=', $this->variantUuid)->first();
        self::assertIsArray($row);

        return (int) $row['price'];
    }
}
