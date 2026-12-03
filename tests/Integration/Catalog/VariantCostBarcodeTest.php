<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Catalog;

use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductChildrenRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\Admin\AdminProductController;
use Glueful\Extensions\Commerce\Http\DTOs\CreateProductData;
use Glueful\Extensions\Commerce\Http\DTOs\CreateVariantData;
use Glueful\Extensions\Commerce\Http\DTOs\ProductVariantData;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Admin writes of a variant's `cost_price` (private, minor units, >= 0 or null) and `barcode`
 * (normalised printable code, '' clears) -- design spec §5.1 / §5.6.
 */
final class VariantCostBarcodeTest extends CommerceTestCase
{
    public function testCreateProductStoresCostAndBarcodePerVariant(): void
    {
        $product = $this->catalog()->createProduct($this->context, [
            'slug' => 'vcb-create',
            'name' => 'VCB',
            'type' => 'physical',
            'status' => 'active',
            'variants' => [
                ['sku' => 'VCB-1', 'price' => 1000, 'currency' => 'USD', 'cost_price' => 400, 'barcode' => ' 5012345678900 '],
                ['sku' => 'VCB-2', 'price' => 1200, 'currency' => 'USD', 'cost_price' => 0],
                ['sku' => 'VCB-3', 'price' => 1400, 'currency' => 'USD'],
            ],
        ]);

        [$a, $b, $c] = $product['variants'];
        self::assertSame(400, (int) $a['cost_price']);
        self::assertSame('5012345678900', $a['barcode']);
        self::assertSame(0, (int) $b['cost_price']);
        self::assertNull($b['barcode']);
        self::assertNull($c['cost_price'], 'an omitted cost is unknown (NULL), never 0');
        self::assertNull($c['barcode']);
    }

    public function testCreateProductRejectsANegativeCostAtItsIndex(): void
    {
        try {
            $this->catalog()->createProduct($this->context, [
                'slug' => 'vcb-negative',
                'name' => 'VCB',
                'type' => 'physical',
                'status' => 'active',
                'variants' => [
                    ['sku' => 'VCBN-1', 'price' => 1000, 'currency' => 'USD', 'cost_price' => 100],
                    ['sku' => 'VCBN-2', 'price' => 1000, 'currency' => 'USD', 'cost_price' => -5],
                ],
            ]);
            self::fail('expected a validation error');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('variants.1.cost_price', $e->firstErrors());
        }
        self::assertSame(0, $this->connection->table('commerce_products')->where('slug', '=', 'vcb-negative')->count());
    }

    public function testCreateProductRejectsAnInvalidBarcodeAtItsIndex(): void
    {
        try {
            $this->catalog()->createProduct($this->context, [
                'slug' => 'vcb-badcode',
                'name' => 'VCB',
                'type' => 'physical',
                'status' => 'active',
                'variants' => [['sku' => 'VCBB-1', 'price' => 1000, 'currency' => 'USD', 'barcode' => 'has space']],
            ]);
            self::fail('expected a validation error');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('variants.0.barcode', $e->firstErrors());
        }
    }

    public function testUpdateVariantNullClearsCostAndOmittedKeepsIt(): void
    {
        $variantUuid = $this->seedVariant('vcb-update', 400, '5012345678900');

        $this->catalog()->updateVariant($this->context, $variantUuid, ['price' => 1100]);
        self::assertSame(400, (int) $this->row($variantUuid)['cost_price'], 'omitted keeps');
        self::assertSame('5012345678900', $this->row($variantUuid)['barcode']);

        $this->catalog()->updateVariant($this->context, $variantUuid, ['cost_price' => 450, 'barcode' => ' NEW-1 ']);
        self::assertSame(450, (int) $this->row($variantUuid)['cost_price']);
        self::assertSame('NEW-1', $this->row($variantUuid)['barcode']);

        $this->catalog()->updateVariant($this->context, $variantUuid, ['cost_price' => null, 'barcode' => '']);
        self::assertNull($this->row($variantUuid)['cost_price'], 'explicit null clears');
        self::assertNull($this->row($variantUuid)['barcode'], "'' clears");
    }

    public function testUpdateVariantRejectsAnInvalidCostAndWritesNothing(): void
    {
        $variantUuid = $this->seedVariant('vcb-update-bad', 400, null);

        try {
            $this->catalog()->updateVariant($this->context, $variantUuid, ['price' => 999, 'cost_price' => '12']);
            self::fail('expected a validation error');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('cost_price', $e->firstErrors());
        }
        self::assertSame(400, (int) $this->row($variantUuid)['cost_price']);
        self::assertSame(1000, (int) $this->row($variantUuid)['price']);
    }

    public function testAddingAVariantStoresCostAndBarcode(): void
    {
        $product = $this->catalog()->createProduct($this->context, [
            'slug' => 'vcb-add',
            'name' => 'VCB',
            'type' => 'physical',
            'status' => 'active',
            'variants' => [['sku' => 'VCBA-1', 'price' => 1000, 'currency' => 'USD']],
        ]);

        $variant = $this->catalog()->createVariant($this->context, (string) $product['uuid'], [
            'sku' => 'VCBA-2',
            'price' => 1500,
            'currency' => 'USD',
            'cost_price' => 700,
            'barcode' => '0012345678905',
        ]);

        self::assertSame(700, (int) $variant['cost_price']);
        self::assertSame('0012345678905', $variant['barcode']);
    }

    public function testBulkPriceLeavesCostUntouched(): void
    {
        $variantUuid = $this->seedVariant('vcb-bulk', 400, 'BULK-1');

        $this->catalog()->setVariantPrice($this->context, $variantUuid, 2500);

        self::assertSame(2500, (int) $this->row($variantUuid)['price']);
        self::assertSame(400, (int) $this->row($variantUuid)['cost_price']);
        self::assertSame('BULK-1', $this->row($variantUuid)['barcode']);
    }

    public function testTheAdminEndpointsCarryCostAndBarcode(): void
    {
        $controller = $this->adminController();
        $created = $controller->store(new CreateProductData(
            slug: 'vcb-http',
            name: 'VCB',
            type: 'physical',
            status: 'active',
            variants: [new ProductVariantData(sku: 'VCBH-1', price: 1000, currency: 'USD', cost_price: 300, barcode: 'H-1')],
        ), Request::create('/x', 'POST'));
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $body = json_decode((string) $created->getContent(), true);
        $productUuid = (string) $body['data']['uuid'];
        self::assertSame(300, (int) $body['data']['variants'][0]['cost_price']);
        self::assertSame('H-1', $body['data']['variants'][0]['barcode']);

        $added = $controller->storeVariant(
            new CreateVariantData(sku: 'VCBH-2', price: 1000, currency: 'USD', cost_price: 350, barcode: 'H-2'),
            Request::create('/x', 'POST'),
            $productUuid
        );
        self::assertSame(201, $added->getStatusCode(), (string) $added->getContent());
        $variant = json_decode((string) $added->getContent(), true)['data'];
        self::assertSame(350, (int) $variant['cost_price']);

        $patched = $controller->updateVariant($this->patchRequest(['cost_price' => null]), (string) $variant['uuid']);
        self::assertSame(200, $patched->getStatusCode(), (string) $patched->getContent());
        self::assertNull(json_decode((string) $patched->getContent(), true)['data']['cost_price']);
        self::assertSame('H-2', $this->row((string) $variant['uuid'])['barcode']);
    }

    private function seedVariant(string $slug, ?int $cost, ?string $barcode): string
    {
        $variant = ['sku' => strtoupper(str_replace('-', '', $slug)), 'price' => 1000, 'currency' => 'USD'];
        if ($cost !== null) {
            $variant['cost_price'] = $cost;
        }
        if ($barcode !== null) {
            $variant['barcode'] = $barcode;
        }
        $product = $this->catalog()->createProduct($this->context, [
            'slug' => $slug,
            'name' => $slug,
            'type' => 'physical',
            'status' => 'active',
            'variants' => [$variant],
        ]);

        return (string) $product['variants'][0]['uuid'];
    }

    /** @return array<string,mixed> */
    private function row(string $variantUuid): array
    {
        $row = $this->connection->table('commerce_variants')->where('uuid', '=', $variantUuid)->first();
        self::assertIsArray($row);

        return $row;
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

    private function adminController(): AdminProductController
    {
        return new AdminProductController(
            $this->context,
            $this->catalog(),
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new ShippingClassRepository()
        );
    }

    /** @param array<string,mixed> $body */
    private function patchRequest(array $body): Request
    {
        $request = Request::create('/x', 'PATCH', [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
        $request->headers->set('Content-Type', 'application/json');

        return $request;
    }
}
