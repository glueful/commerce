<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Catalog;

use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductChildrenRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\Admin\AdminProductController;
use Glueful\Extensions\Commerce\Http\Seller\SellerCatalogController;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A product PATCH (admin or seller) writes only the product's editable fields.
 * Identity and bookkeeping columns in the body are ignored -- above all
 * `tenant_uuid`, which a marketplace seller could otherwise use to move their
 * product into another tenant.
 */
final class ProductPatchAllowlistTest extends CommerceTestCase
{
    private const SELLER = 'seller000001';

    public function testAnAdminProductPatchIgnoresIdentityColumns(): void
    {
        $productUuid = $this->seed('ppa-identity');
        $before = $this->row($productUuid);

        $this->catalog()->updateProduct($this->context, $productUuid, [
            'name' => 'Renamed',
            'tenant_uuid' => 'tenantOTHER1',
            'uuid' => 'productHIJAK',
            'id' => 999,
            'deleted_at' => '2026-01-01 00:00:00',
            'created_at' => '2000-01-01 00:00:00',
            'catalog_revision' => 99,
            'rating_sum' => 500,
            'rating_count' => 100,
        ]);

        $after = $this->row($productUuid);
        self::assertSame('Renamed', $after['name']);
        self::assertSame('', $after['tenant_uuid']);
        self::assertSame($before['id'], $after['id']);
        self::assertNull($after['deleted_at']);
        self::assertSame($before['created_at'], $after['created_at']);
        self::assertNotSame(99, (int) $after['catalog_revision']);
        self::assertSame((int) $before['rating_sum'], (int) $after['rating_sum']);
        self::assertSame((int) $before['rating_count'], (int) $after['rating_count']);
    }

    public function testAnUnknownKeyIsIgnoredNotA500(): void
    {
        $productUuid = $this->seed('ppa-unknown');

        $this->catalog()->updateProduct($this->context, $productUuid, ['name' => 'Kept', 'no_such_column' => 1]);

        self::assertSame('Kept', $this->row($productUuid)['name']);
    }

    public function testEveryEditableFieldStillApplies(): void
    {
        $productUuid = $this->seed('ppa-editable');

        $this->catalog()->updateProduct($this->context, $productUuid, [
            'slug' => 'ppa-editable-2',
            'name' => 'Edited',
            'description' => 'A description',
            'status' => 'draft',
            'options' => ['size' => ['S', 'M']],
            'metadata' => ['k' => 'v'],
            'tax_class' => 'reduced',
        ]);

        $row = $this->row($productUuid);
        self::assertSame('ppa-editable-2', $row['slug']);
        self::assertSame('Edited', $row['name']);
        self::assertSame('A description', $row['description']);
        self::assertSame('draft', $row['status']);
        self::assertSame(['size' => ['S', 'M']], json_decode((string) $row['options'], true));
        self::assertSame(['k' => 'v'], json_decode((string) $row['metadata'], true));
        self::assertSame('reduced', $row['tax_class']);
    }

    public function testASellerProductPatchCannotMoveTheProductToAnotherTenant(): void
    {
        $productUuid = $this->seedSellerProduct('ppa-seller');

        $this->catalog()->updateSellerProduct($this->context, self::SELLER, $productUuid, [
            'name' => 'Seller rename',
            'tenant_uuid' => 'tenantOTHER1',
        ]);

        $row = $this->row($productUuid);
        self::assertSame('Seller rename', $row['name']);
        self::assertSame('', $row['tenant_uuid']);
        self::assertSame(self::SELLER, $row['seller_uuid']);
        $listed = $this->catalog()->listSellerProducts($this->context, self::SELLER, [], 1, 50);
        self::assertContains($productUuid, array_column($listed['items'], 'uuid'));
    }

    public function testTheSellerProductEndpointIgnoresIdentityColumns(): void
    {
        $productUuid = $this->seedSellerProduct('ppa-seller-http');

        $response = (new SellerCatalogController($this->context, $this->catalog()))->update(
            $this->patchRequest(['tenant_uuid' => 'tenantOTHER1', 'name' => 'X', 'id' => 999]),
            self::SELLER,
            $productUuid
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->row($productUuid);
        self::assertSame('X', $row['name']);
        self::assertSame('', $row['tenant_uuid']);
    }

    public function testTheAdminProductEndpointAcceptsAFullObjectEchoBack(): void
    {
        $productUuid = $this->seed('ppa-echo');
        $controller = $this->adminController();
        $shown = json_decode((string) $controller->show(Request::create('/x'), $productUuid)->getContent(), true);
        self::assertIsArray($shown);
        $body = $shown['data'];
        // Commission fields route to the commission-policy service (operator-only, its own
        // contract), so they are out of scope here; every other echoed column must be harmless.
        unset($body['variants'], $body['commission_kind'], $body['commission_bps'], $body['commission_fixed']);
        $body['name'] = 'Echoed';

        $response = $controller->update($this->patchRequest($body), $productUuid);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('Echoed', $this->row($productUuid)['name']);
        self::assertSame('', $this->row($productUuid)['tenant_uuid']);
    }

    private function seed(string $slug): string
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

        return (string) $product['uuid'];
    }

    private function seedSellerProduct(string $slug): string
    {
        $productUuid = $this->seed($slug);
        // Attribution is set directly: this test is about the PATCH path, not the
        // marketplace create policy.
        $this->connection->table('commerce_products')
            ->where('uuid', '=', $productUuid)
            ->update(['seller_uuid' => self::SELLER]);

        return $productUuid;
    }

    /** @return array<string,mixed> */
    private function row(string $productUuid): array
    {
        $row = $this->connection->table('commerce_products')->where('uuid', '=', $productUuid)->first();
        self::assertIsArray($row, 'the product row must still exist under its own uuid');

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
