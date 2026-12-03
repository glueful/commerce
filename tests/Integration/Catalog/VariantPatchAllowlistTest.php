<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Catalog;

use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductChildrenRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\Admin\AdminProductController;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A variant PATCH writes only the variant's editable fields. Identity columns
 * (`id`, `uuid`, `tenant_uuid`, the parent `product_uuid`) and unknown keys in
 * the body are ignored, so a PATCH can neither move a variant to another tenant
 * or product nor fail with a database error.
 */
final class VariantPatchAllowlistTest extends CommerceTestCase
{
    public function testIdentityColumnsInAVariantPatchAreIgnored(): void
    {
        [$productUuid, $variantUuid] = $this->seed('vpa-identity');
        $before = $this->row($variantUuid);

        $this->catalog()->updateVariant($this->context, $variantUuid, [
            'price' => 200,
            'tenant_uuid' => 'tenantOTHER1',
            'product_uuid' => 'someproduct1',
            'uuid' => 'variantHIJAK',
            'id' => 999,
            'position' => 42,
            'created_at' => '2000-01-01 00:00:00',
        ]);

        $after = $this->row($variantUuid);
        self::assertSame(200, (int) $after['price']);
        self::assertSame('', $after['tenant_uuid']);
        self::assertSame($productUuid, $after['product_uuid']);
        self::assertSame($before['id'], $after['id']);
        self::assertSame($before['position'], $after['position']);
        self::assertSame($before['created_at'], $after['created_at']);
    }

    public function testAnUnknownKeyIsIgnoredNotA500(): void
    {
        [, $variantUuid] = $this->seed('vpa-unknown');

        $this->catalog()->updateVariant($this->context, $variantUuid, ['price' => 300, 'no_such_column' => 1]);

        self::assertSame(300, (int) $this->row($variantUuid)['price']);
    }

    public function testEveryEditableFieldStillApplies(): void
    {
        [, $variantUuid] = $this->seed('vpa-editable');

        $this->catalog()->updateVariant($this->context, $variantUuid, [
            'sku' => 'VPA-EDITED',
            'option_values' => ['size' => 'L'],
            'price' => 1500,
            'compare_at_price' => 2000,
            'currency' => 'USD',
            'status' => 'inactive',
        ]);

        $row = $this->row($variantUuid);
        self::assertSame('VPA-EDITED', $row['sku']);
        self::assertSame(['size' => 'L'], json_decode((string) $row['option_values'], true));
        self::assertSame(1500, (int) $row['price']);
        self::assertSame(2000, (int) $row['compare_at_price']);
        self::assertSame('inactive', $row['status']);
    }

    public function testTheAdminVariantEndpointIgnoresIdentityColumns(): void
    {
        [$productUuid, $variantUuid] = $this->seed('vpa-endpoint');

        $response = $this->adminController()->updateVariant(
            $this->patchRequest(['tenant_uuid' => 'tenantOTHER1', 'product_uuid' => 'someproduct1', 'price' => 700]),
            $variantUuid
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->row($variantUuid);
        self::assertSame('', $row['tenant_uuid']);
        self::assertSame($productUuid, $row['product_uuid']);
        self::assertSame(700, (int) $row['price']);
        self::assertNotNull((new VariantRepository())->findByUuid($this->context, '', $variantUuid));
    }

    /** @return array{0: string, 1: string} */
    private function seed(string $slug): array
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

        return [(string) $product['uuid'], (string) $product['variants'][0]['uuid']];
    }

    /** @return array<string,mixed> */
    private function row(string $variantUuid): array
    {
        $row = $this->connection->table('commerce_variants')->where('uuid', '=', $variantUuid)->first();
        self::assertIsArray($row, 'the variant row must still exist under its own uuid');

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
