<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductChildrenRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\DTOs\AdminProductListQuery;
use Glueful\Extensions\Commerce\Http\DTOs\CreateVariantData;
use Glueful\Extensions\Commerce\Http\Seller\SellerCatalogController;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The seller catalog surface returns a closed product/variant shape. Row internals
 * (`id`, `tenant_uuid`, `catalog_revision`, `deleted_at`, the rating rollup
 * columns) and the operator-only product commission override are never sent to
 * a seller.
 */
final class SellerCatalogShapeTest extends CommerceTestCase
{
    private const SELLER = 'seller000001';

    private const PRODUCT_KEYS = [
        'uuid', 'seller_uuid', 'slug', 'name', 'description', 'type', 'status', 'options', 'metadata',
        'tax_class', 'created_at', 'updated_at',
    ];

    private const VARIANT_KEYS = [
        'uuid', 'product_uuid', 'sku', 'option_values', 'price', 'compare_at_price', 'currency', 'position',
        'status', 'shipping_class_uuid', 'created_at', 'updated_at', 'cost_price', 'barcode', 'shipping_class',
    ];

    private const NEVER = [
        'id', 'tenant_uuid', 'commission_kind', 'commission_bps', 'commission_fixed', 'catalog_revision',
        'deleted_at', 'rating_sum', 'rating_count',
    ];

    public function testShowReturnsTheSellerShape(): void
    {
        $productUuid = $this->seedSellerProduct('ssh-show');

        $data = $this->data($this->controller()->show(Request::create('/x'), self::SELLER, $productUuid));

        self::assertSame([...self::PRODUCT_KEYS, 'variants'], array_keys($data));
        self::assertSame(self::VARIANT_KEYS, array_keys($data['variants'][0]));
        $this->assertNoInternals($data);
    }

    public function testIndexReturnsTheSellerShape(): void
    {
        $this->seedSellerProduct('ssh-index');

        $body = $this->body($this->controller()->index(new AdminProductListQuery(), Request::create('/x'), self::SELLER));

        self::assertCount(1, $body['data']);
        self::assertSame(self::PRODUCT_KEYS, array_keys($body['data'][0]));
    }

    public function testUpdateReturnsTheSellerShapeAndAcceptsItsOwnEchoBack(): void
    {
        $productUuid = $this->seedSellerProduct('ssh-update');
        $controller = $this->controller();
        $shown = $this->data($controller->show(Request::create('/x'), self::SELLER, $productUuid));
        unset($shown['variants']);
        $shown['name'] = 'Echoed';

        // The seller's own GET no longer carries commission columns, so sending it back
        // unchanged is not a commission-field 422.
        $data = $this->data($controller->update($this->patchRequest($shown), self::SELLER, $productUuid));

        self::assertSame('Echoed', $data['name']);
        self::assertSame([...self::PRODUCT_KEYS, 'variants'], array_keys($data));
        $this->assertNoInternals($data);
    }

    public function testStoreVariantReturnsTheSellerVariantShape(): void
    {
        $productUuid = $this->seedSellerProduct('ssh-variant');

        $response = $this->controller()->storeVariant(
            new CreateVariantData(sku: 'SSHVAR2', price: 1200, currency: 'USD'),
            Request::create('/x'),
            self::SELLER,
            $productUuid
        );

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(self::VARIANT_KEYS, array_keys($this->data($response)));
    }

    /** @param array<string,mixed> $product */
    private function assertNoInternals(array $product): void
    {
        foreach (self::NEVER as $key) {
            self::assertArrayNotHasKey($key, $product);
            foreach ($product['variants'] ?? [] as $variant) {
                self::assertArrayNotHasKey($key, $variant);
            }
        }
    }

    private function seedSellerProduct(string $slug): string
    {
        $product = $this->catalog()->createProduct($this->context, [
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
        // Attribution and an operator commission override set directly: this test is about
        // the response shape, not the marketplace create policy.
        $this->connection->table('commerce_products')
            ->where('uuid', '=', $product['uuid'])
            ->update(['seller_uuid' => self::SELLER, 'commission_kind' => 'percent', 'commission_bps' => 500]);

        return (string) $product['uuid'];
    }

    private function controller(): SellerCatalogController
    {
        return new SellerCatalogController($this->context, $this->catalog());
    }

    private function catalog(): CatalogService
    {
        return new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new StockRepository(),
            new ProductChildrenRepository(),
            new ShippingClassRepository()
        );
    }

    /** @return array<string,mixed> */
    private function body(\Symfony\Component\HttpFoundation\Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @return array<string,mixed> */
    private function data(\Symfony\Component\HttpFoundation\Response $response): array
    {
        self::assertLessThan(300, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->body($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    /** @param array<string,mixed> $body */
    private function patchRequest(array $body): Request
    {
        $request = Request::create('/x', 'PATCH', [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
        $request->headers->set('Content-Type', 'application/json');

        return $request;
    }
}
