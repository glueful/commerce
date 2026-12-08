<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Auth\UserIdentity;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\Admin\AdminVariantLookupController;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Tests\Support\CommerceRouterTestCase;
use Glueful\Http\Response;
use Glueful\Routing\Middleware\RequireScopeMiddleware;
use Glueful\Routing\RouteMiddleware;
use Glueful\Routing\Router;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cost/barcode/write-off plan, Task 10 (design spec §5.6): the admin scan lookup
 * (`GET /commerce/admin/variants/lookup?code=`) resolves a scanned code to variants --
 * exact barcode match within the tenant first, then exact SKU match only when no barcode
 * matched. A miss is a normal 200 with no items. Every item carries the admin product
 * list's draft-eligibility pair, and NEVER `cost_price`: a till is not a margin screen.
 */
final class VariantLookupTest extends CommerceRouterTestCase
{
    private const URI = '/commerce/admin/variants/lookup';

    private const ITEM_KEYS = [
        'variant_uuid', 'product_uuid', 'product_name', 'product_status', 'sku', 'barcode', 'option_values',
        'price', 'currency', 'status', 'quantity', 'admin_draft_eligible', 'admin_draft_ineligible_reason',
    ];

    public function testBarcodeHitReturnsTheVariantWithItsProductAndStock(): void
    {
        $variant = $this->seedVariant('scan-hit', 'SCANHIT', '5012345678900', cost: 400);
        $this->buildInventoryService()->adjust($this->context, $variant, 7, 'received');

        $response = $this->lookup('5012345678900');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->json($response)['data'];

        self::assertSame('barcode', $data['matched_on']);
        self::assertCount(1, $data['items']);
        $item = $data['items'][0];
        self::assertEqualsCanonicalizing(self::ITEM_KEYS, array_keys($item));
        self::assertSame($variant, $item['variant_uuid']);
        self::assertSame('scan-hit', $item['product_name']);
        self::assertSame('active', $item['product_status']);
        self::assertSame('SCANHIT', $item['sku']);
        self::assertSame('5012345678900', $item['barcode']);
        self::assertSame([], $item['option_values']);
        self::assertSame(1000, $item['price']);
        self::assertSame('USD', $item['currency']);
        self::assertSame('active', $item['status']);
        self::assertSame(7, $item['quantity']);
        self::assertTrue($item['admin_draft_eligible']);
        self::assertNull($item['admin_draft_ineligible_reason']);
    }

    public function testItemsCarryTheVariantsOptionValuesAsAJsonObject(): void
    {
        $options = ['Size' => 'M', 'Colour' => 'Blue'];
        $this->seedVariant('scan-options', 'OPTS-M-BLUE', '7700000000017', options: $options);
        $this->seedVariant('scan-no-options', 'OPTS-NONE', '7700000000024');

        $item = $this->json($this->lookup('7700000000017'))['data']['items'][0];
        self::assertSame(['Size' => 'M', 'Colour' => 'Blue'], $item['option_values']);
        self::assertStringContainsString(
            '"option_values":{"Size":"M","Colour":"Blue"}',
            (string) $this->lookup('OPTS-M-BLUE')->getContent(),
            'the SKU fallback carries the same option map'
        );

        // An empty map is a JSON object, never `[]`: a client reads one shape for every item.
        $raw = (string) $this->lookup('7700000000024')->getContent();
        self::assertStringContainsString('"option_values":{}', $raw);
        self::assertStringNotContainsString('"option_values":[]', $raw);
    }

    public function testScannedCodeIsTrimmedBeforeMatching(): void
    {
        $this->seedVariant('scan-trim', 'SCANTRIM', '4006381333931');

        $data = $this->json($this->lookup('  4006381333931 '))['data'];

        self::assertSame('barcode', $data['matched_on']);
        self::assertCount(1, $data['items']);
    }

    public function testSkuFallbackOnlyWhenNoBarcodeMatches(): void
    {
        $bySku = $this->seedVariant('scan-sku', 'SHELF-001', null);
        $byBarcode = $this->seedVariant('scan-barcode', 'OTHER-SKU', 'SHELF-001');
        $skuOnly = $this->seedVariant('scan-sku-only', 'SHELF-002', null);

        // The code is both a SKU and a barcode: the barcode wins and the SKU is not mixed in.
        $both = $this->json($this->lookup('SHELF-001'))['data'];
        self::assertSame('barcode', $both['matched_on']);
        self::assertSame([$byBarcode], array_column($both['items'], 'variant_uuid'));
        self::assertNotContains($bySku, array_column($both['items'], 'variant_uuid'));

        $sku = $this->json($this->lookup('SHELF-002'))['data'];
        self::assertSame('sku', $sku['matched_on']);
        self::assertSame([$skuOnly], array_column($sku['items'], 'variant_uuid'));
    }

    public function testMissIsAnEmptyOkResponse(): void
    {
        $this->seedVariant('scan-miss', 'SCANMISS', '9780201379624');

        $response = $this->lookup('0000000000000');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['matched_on' => null, 'items' => []], $this->json($response)['data']);
    }

    /** Review Focus 10: two sellers selling the same manufacturer item share a GTIN. */
    public function testBarcodeSharedByTwoSellersReturnsBothVariants(): void
    {
        $this->enableMarketplace();
        $this->activateWorkspace();
        $first = $this->seedSeller('scan-seller-one', 'scanOwner001');
        $second = $this->seedSeller('scan-seller-two', 'scanOwner002');
        $a = $this->seedVariant('scan-gtin-a', 'GTINA', '0036000291452', seller: (string) $first['uuid']);
        $b = $this->seedVariant('scan-gtin-b', 'GTINB', '0036000291452', seller: (string) $second['uuid']);

        $data = $this->json($this->lookup('0036000291452'))['data'];

        self::assertSame('barcode', $data['matched_on']);
        self::assertEqualsCanonicalizing([$a, $b], array_column($data['items'], 'variant_uuid'));
        foreach ($data['items'] as $item) {
            // Partitioned workspace: the till learns up front that it cannot add these.
            self::assertFalse($item['admin_draft_eligible']);
            self::assertSame('marketplace', $item['admin_draft_ineligible_reason']);
        }
    }

    public function testAnotherTenantsBarcodeAndSkuNeverMatch(): void
    {
        $this->seedVariant('scan-tenant-a', 'TENANTSKU', '0012345678905');
        $home = $this->tenant;

        $this->tenant = 'otherTenant1';
        $foreign = $this->lookup('0012345678905');
        self::assertSame(200, $foreign->getStatusCode());
        self::assertSame(['matched_on' => null, 'items' => []], $this->json($foreign)['data']);
        self::assertSame(['matched_on' => null, 'items' => []], $this->json($this->lookup('TENANTSKU'))['data']);

        // A same-coded variant in the other tenant is not mixed into the home tenant's scan.
        $other = $this->seedVariant('scan-tenant-b', 'TENANTSKUB', '0012345678905');
        $this->tenant = $home;
        $data = $this->json($this->lookup('0012345678905'))['data'];
        self::assertCount(1, $data['items']);
        self::assertNotSame($other, $data['items'][0]['variant_uuid']);
    }

    public function testArchivedProductAndInactiveVariantAreReturnedButIneligible(): void
    {
        $archived = $this->seedVariant('scan-archived', 'ARCH1', '1111111111116', productStatus: 'archived');
        $inactive = $this->seedVariant('scan-inactive', 'INACT1', '2222222222222', variantStatus: 'draft');

        $item = $this->json($this->lookup('1111111111116'))['data']['items'][0];
        self::assertSame($archived, $item['variant_uuid']);
        self::assertSame('archived', $item['product_status']);
        self::assertFalse($item['admin_draft_eligible']);
        self::assertSame('unavailable', $item['admin_draft_ineligible_reason']);

        $item = $this->json($this->lookup('2222222222222'))['data']['items'][0];
        self::assertSame($inactive, $item['variant_uuid']);
        self::assertSame('draft', $item['status']);
        self::assertFalse($item['admin_draft_eligible']);
        self::assertSame('unavailable', $item['admin_draft_ineligible_reason']);
    }

    public function testDeletedProductIsNotAMatch(): void
    {
        $this->seedVariant('scan-deleted', 'DELETED1', '3333333333338');
        $this->connection->table('commerce_products')
            ->where('slug', '=', 'scan-deleted')
            ->update(['deleted_at' => gmdate('Y-m-d H:i:s')]);

        self::assertSame(
            ['matched_on' => null, 'items' => []],
            $this->json($this->lookup('3333333333338'))['data']
        );
    }

    public function testDigitalProductIsIneligibleAsDigital(): void
    {
        $this->seedVariant('scan-digital', 'DIGI1', '4444444444444', type: 'digital');

        $item = $this->json($this->lookup('4444444444444'))['data']['items'][0];

        self::assertFalse($item['admin_draft_eligible']);
        self::assertSame('digital', $item['admin_draft_ineligible_reason']);
        self::assertNull($item['quantity'], 'an untracked variant has no quantity, never a fabricated 0');
    }

    public function testBlankMissingOrOverlongCodeIs422(): void
    {
        foreach (['?code=', '?code=%20%20', '', '?code=' . str_repeat('A', 65)] as $query) {
            $response = $this->get($query);
            self::assertSame(422, $response->getStatusCode(), "query [{$query}]: " . $response->getContent());
        }
    }

    public function testPaddingAroundAFullLengthCodeIsTrimmedNotRefused(): void
    {
        $code = str_repeat('7', 64);
        $this->seedVariant('scan-full', 'SCANFULL', $code);

        $data = $this->json($this->lookup('  ' . $code . '  '))['data'];

        self::assertSame('barcode', $data['matched_on']);
        self::assertCount(1, $data['items']);
    }

    public function testABarcodeSharedByManyVariantsReturnsAtMostTheLimit(): void
    {
        $limit = VariantRepository::BARCODE_LOOKUP_LIMIT;
        for ($i = 0; $i <= $limit; $i++) {
            $this->seedVariant("scan-many-{$i}", "MANY-{$i}", '8888888888888');
        }

        $items = $this->json($this->lookup('8888888888888'))['data']['items'];

        self::assertCount($limit, $items);
        self::assertSame('MANY-0', $items[0]['sku'], 'the oldest variants come first');
    }

    public function testResponseNeverContainsCostPrice(): void
    {
        $this->seedVariant('scan-cost', 'COSTSKU', '5555555555555', cost: 12345);
        $this->seedVariant('scan-cost-sku', 'COSTSKU2', null, cost: 777);

        foreach (['5555555555555', 'COSTSKU2'] as $code) {
            $raw = (string) $this->lookup($code)->getContent();
            self::assertStringNotContainsString('cost_price', $raw);
            self::assertStringNotContainsString('12345', $raw);
            self::assertStringNotContainsString('777', $raw);
        }
    }

    public function testRequiresTheCommerceReadScope(): void
    {
        $this->seedVariant('scan-scope', 'SCOPE1', '6666666666666');

        self::assertSame(403, $this->get('?code=6666666666666', 'orders:read')->getStatusCode());
        self::assertSame(200, $this->get('?code=6666666666666', 'commerce:read')->getStatusCode());
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    protected function freshRouter(): Router
    {
        $this->bind('auth', $this->operatorAuthMiddleware());
        $this->bind('require_scope', new RequireScopeMiddleware());
        $this->bind(AdminVariantLookupController::class, new AdminVariantLookupController(
            $this->context,
            new VariantRepository(),
            new ProductRepository(),
            new StockRepository(),
            $this->fixedTenant(),
            new MarketplaceMode()
        ));

        return parent::freshRouter();
    }

    private function lookup(string $code): Response
    {
        return $this->get('?code=' . rawurlencode($code));
    }

    private function get(string $query, string $scopes = 'commerce:read'): Response
    {
        $request = Request::create(self::URI . $query, 'GET');
        $request->headers->set('X-Test-User', 'operatorSCN01');
        $request->headers->set('X-Test-Scopes', $scopes);

        return $this->dispatch($this->freshRouter(), $request);
    }

    /** @param array<string,string> $options */
    private function seedVariant(
        string $slug,
        string $sku,
        ?string $barcode,
        ?int $cost = null,
        string $type = 'physical',
        string $productStatus = 'active',
        string $variantStatus = 'active',
        ?string $seller = null,
        array $options = [],
    ): string {
        $product = $this->buildCatalogService()->createProduct(
            $this->context,
            [
                'slug' => $slug,
                'name' => $slug,
                'type' => $type,
                'status' => $productStatus,
                'variants' => [[
                    'sku' => $sku,
                    'option_values' => $options,
                    'price' => 1000,
                    'currency' => 'USD',
                    'cost_price' => $cost,
                    'barcode' => $barcode,
                    'status' => $variantStatus,
                ]],
            ],
            $seller
        );

        return (string) $product['variants'][0]['uuid'];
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
