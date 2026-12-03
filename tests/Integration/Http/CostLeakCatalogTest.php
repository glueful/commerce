<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Extensions\Commerce\Catalog\AddonRepository;
use Glueful\Extensions\Commerce\Catalog\AttributeRepository;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\CategoryRepository;
use Glueful\Extensions\Commerce\Catalog\ProductChildrenRepository;
use Glueful\Extensions\Commerce\Catalog\ProductMediaRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\TagRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\Admin\AdminProductController;
use Glueful\Extensions\Commerce\Http\DTOs\ProductListQuery;
use Glueful\Extensions\Commerce\Http\Storefront\CategoryController;
use Glueful\Extensions\Commerce\Http\Storefront\ProductController;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookPayloadProjector;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * A variant's cost price is private to the operator and the owning seller (design spec §5.1):
 * no storefront read and no seller webhook payload ever carries it. The barcode is public and
 * appears on storefront variants. Assertions run on the raw JSON body, not only decoded keys,
 * so a cost nested anywhere in the payload fails the test.
 */
final class CostLeakCatalogTest extends CommerceTestCase
{
    private const PRODUCT = 'costleakprd1';
    private const VARIANT = 'costleakvar1';
    private const COST = 400;
    private const BARCODE = '5012345678900';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCostedProduct();
    }

    public function testStorefrontProductListShowsBarcodeNotCost(): void
    {
        $response = $this->storefront()->index(new ProductListQuery());

        $variant = $this->onlyVariant($this->json($response)['data']);
        self::assertSame(self::BARCODE, $variant['barcode']);
        $this->assertNoCost($response);
    }

    public function testStorefrontProductDetailShowsBarcodeNotCost(): void
    {
        $response = $this->storefront()->show(Request::create('/x'), 'cost-leak');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(self::BARCODE, $this->json($response)['data']['variants'][0]['barcode']);
        $this->assertNoCost($response);
    }

    public function testStorefrontCategoryListingNeverShowsCost(): void
    {
        $this->connection->table('commerce_categories')->insert([
            'uuid' => 'costleakcat1',
            'tenant_uuid' => '',
            'parent_uuid' => null,
            'slug' => 'cost-leak-cat',
            'name' => 'Cost leak',
            'position' => 0,
        ]);
        $this->connection->table('commerce_product_categories')->insert([
            'product_uuid' => self::PRODUCT,
            'category_uuid' => 'costleakcat1',
        ]);

        // The category tree carries no products; a category's product listing is the
        // product list filtered by category slug.
        $tree = (new CategoryController($this->context, new CategoryRepository(), new SentinelTenantResolver()))
            ->index(Request::create('/x'));
        $this->assertNoCost($tree);

        $listing = $this->storefront()->index(new ProductListQuery(category: 'cost-leak-cat'));
        $variant = $this->onlyVariant($this->json($listing)['data']);
        self::assertSame(self::BARCODE, $variant['barcode']);
        $this->assertNoCost($listing);
    }

    public function testAdminProductShowIncludesCostAndBarcode(): void
    {
        $admin = new AdminProductController(
            $this->context,
            new CatalogService(
                new ProductRepository(),
                new VariantRepository(),
                new SentinelTenantResolver(),
                new StockRepository(),
                new ProductChildrenRepository(),
                new ShippingClassRepository()
            ),
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new ShippingClassRepository()
        );

        $variant = $this->json($admin->show(Request::create('/x'), self::PRODUCT))['data']['variants'][0];

        self::assertSame(self::COST, (int) $variant['cost_price']);
        self::assertSame(self::BARCODE, $variant['barcode']);
    }

    public function testSellerWebhookProductPayloadsNeverCarryCost(): void
    {
        $projector = new SellerWebhookPayloadProjector();
        // A data slice polluted with the variant row's cost: the projector's closed shapes
        // must drop it for every product/stock event.
        $polluted = [
            'product_uuid' => self::PRODUCT,
            'variant_uuid' => self::VARIANT,
            'sku' => 'COSTLEAK-1',
            'delta' => -1,
            'quantity_after' => 4,
            'reason' => 'sale',
            'direction' => 'out',
            'counterparty_seller_uuid' => 'sellerOther1',
            'occurred_at' => '2026-12-03 00:00:00',
            'cost_price' => self::COST,
            'unit_cost' => self::COST,
            'variant' => ['cost_price' => self::COST],
        ];

        foreach (['product.adopted', 'product.transferred', 'stock.adjusted'] as $event) {
            $raw = json_encode($projector->project($event, 'sellerCost01', $polluted), JSON_THROW_ON_ERROR);

            self::assertStringNotContainsString('"cost_price"', $raw, $event);
            self::assertStringNotContainsString('"unit_cost"', $raw, $event);
            self::assertStringNotContainsString((string) self::COST, $raw, $event);
        }
    }

    private function assertNoCost(HttpResponse $response): void
    {
        $raw = (string) $response->getContent();

        self::assertStringNotContainsString('"cost_price"', $raw);
        self::assertStringNotContainsString('"unit_cost"', $raw);
    }

    /**
     * @param list<array<string,mixed>> $products
     * @return array<string,mixed>
     */
    private function onlyVariant(array $products): array
    {
        self::assertCount(1, $products);
        self::assertCount(1, $products[0]['variants']);

        return $products[0]['variants'][0];
    }

    private function seedCostedProduct(): void
    {
        $this->connection->table('commerce_products')->insert([
            'uuid' => self::PRODUCT,
            'tenant_uuid' => '',
            'slug' => 'cost-leak',
            'name' => 'Cost leak',
            'type' => 'physical',
            'status' => 'active',
        ]);
        $this->connection->table('commerce_variants')->insert([
            'uuid' => self::VARIANT,
            'tenant_uuid' => '',
            'product_uuid' => self::PRODUCT,
            'sku' => 'COSTLEAK-1',
            'option_values' => '{}',
            'price' => 1000,
            'currency' => 'USD',
            'cost_price' => self::COST,
            'barcode' => self::BARCODE,
        ]);
    }

    private function storefront(): ProductController
    {
        return new ProductController(
            $this->context,
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new ProductMediaRepository(),
            new CategoryRepository(),
            new TagRepository(),
            new AttributeRepository(),
            new ProductChildrenRepository(),
            new AddonRepository(),
            new ShippingClassRepository()
        );
    }

    /** @return array<string,mixed> */
    private function json(HttpResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
