<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Marketplace;

use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\Admin\AdminProductController;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceRouterTestCase;
use Glueful\Extensions\Commerce\Tests\Support\HookedStatement;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Seller cost price and barcode (design spec §5.1, decisions 1 and 4): a seller sets them when
 * creating a variant and through the narrow `PATCH /seller/{sellerUuid}/variants/{variantUuid}`,
 * which accepts only those two keys. Ownership is decided on the post-lock re-read inside the
 * write's transaction, never on an earlier read.
 */
final class SellerVariantCostTest extends CommerceRouterTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableMarketplace();
        $this->activateWorkspace();
        $this->bindFakeAuth();
    }

    public function testSellerCreatesAVariantWithCostAndBarcode(): void
    {
        $seller = $this->seedSeller('svc-create', 'ownerSvc0001');
        $product = $this->seedProduct($seller['uuid'], 'svc-create-p');

        $response = $this->dispatch($this->freshRouter(), $this->requestAs(
            'ownerSvc0001',
            'POST',
            "/commerce/seller/{$seller['uuid']}/products/{$product['uuid']}/variants",
            ['sku' => 'SVC-CREATE-2', 'price' => 900, 'currency' => 'USD', 'cost_price' => 350, 'barcode' => ' 5012 ']
        ));

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->json($response)['data'];
        self::assertSame(350, (int) $data['cost_price']);
        self::assertSame('5012', $data['barcode']);
    }

    public function testSellerCreatesAProductWithVariantCosts(): void
    {
        $seller = $this->seedSeller('svc-create-prod', 'ownerSvc0002');

        $response = $this->dispatch($this->freshRouter(), $this->requestAs(
            'ownerSvc0002',
            'POST',
            "/commerce/seller/{$seller['uuid']}/products",
            [
                'slug' => 'svc-create-prod-p',
                'name' => 'SVC',
                'type' => 'physical',
                'status' => 'active',
                'variants' => [['sku' => 'SVC-PROD-1', 'price' => 900, 'currency' => 'USD', 'cost_price' => 200]],
            ]
        ));

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(200, (int) $this->json($response)['data']['variants'][0]['cost_price']);
    }

    public function testSellerPatchesCostAndBarcodeOnOwnVariant(): void
    {
        [$seller, , $variantUuid] = $this->sellerVariant('svc-patch', 'ownerSvc0003');

        $response = $this->patchAs('ownerSvc0003', $seller, $variantUuid, ['cost_price' => 410, 'barcode' => 'SVC-B1']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $this->json($response)['data'];
        self::assertSame(410, (int) $data['cost_price']);
        self::assertSame('SVC-B1', $data['barcode']);
        self::assertArrayNotHasKey('tenant_uuid', $data, 'the seller variant shape');
        self::assertSame(410, (int) $this->variantRow($variantUuid)['cost_price']);
    }

    public function testSellerPatchNullClearsCost(): void
    {
        [$seller, , $variantUuid] = $this->sellerVariant('svc-clear', 'ownerSvc0004');
        $this->patchAs('ownerSvc0004', $seller, $variantUuid, ['cost_price' => 410, 'barcode' => 'SVC-C1']);

        $response = $this->patchAs('ownerSvc0004', $seller, $variantUuid, ['cost_price' => null]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertNull($this->variantRow($variantUuid)['cost_price']);
        self::assertSame('SVC-C1', $this->variantRow($variantUuid)['barcode'], 'omitted barcode is kept');
    }

    public function testSellerPatchOnAnotherSellersVariantIs404AndChangesNothing(): void
    {
        $sellerA = $this->seedSeller('svc-other-a', 'ownerSvc0005');
        [, , $variantB] = $this->sellerVariant('svc-other-b', 'ownerSvc0006');

        $response = $this->patchAs('ownerSvc0005', $sellerA['uuid'], $variantB, ['cost_price' => 1]);

        self::assertSame(404, $response->getStatusCode());
        self::assertNull($this->variantRow($variantB)['cost_price']);
    }

    public function testSellerPatchWithPriceOrSkuIs422NamingTheField(): void
    {
        [$seller, , $variantUuid] = $this->sellerVariant('svc-422', 'ownerSvc0007');

        foreach (['price' => 1, 'sku' => 'NEW-SKU', 'tenant_uuid' => 'tenantOTHER1'] as $key => $value) {
            $response = $this->patchAs('ownerSvc0007', $seller, $variantUuid, ['cost_price' => 5, $key => $value]);

            self::assertSame(422, $response->getStatusCode(), $key);
            self::assertArrayHasKey($key, $this->json($response)['error']['details'], $key);
        }
        $row = $this->variantRow($variantUuid);
        self::assertNull($row['cost_price']);
        self::assertSame(1000, (int) $row['price']);

        $empty = $this->patchAs('ownerSvc0007', $seller, $variantUuid, []);
        self::assertSame(422, $empty->getStatusCode(), 'an empty patch names what is editable');

        $invalid = $this->patchAs('ownerSvc0007', $seller, $variantUuid, ['cost_price' => -1]);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertArrayHasKey('cost_price', $this->json($invalid)['error']['details']);
    }

    public function testSellerSeesOnlyOwnVariantCosts(): void
    {
        [$sellerA, $productA, $variantA] = $this->sellerVariant('svc-see-a', 'ownerSvc0008');
        [, $productB, $variantB] = $this->sellerVariant('svc-see-b', 'ownerSvc0009');
        $this->patchAs('ownerSvc0008', $sellerA, $variantA, ['cost_price' => 111]);
        $this->connection->table('commerce_variants')->where('uuid', '=', $variantB)->update(['cost_price' => 222]);

        $show = $this->dispatch($this->freshRouter(), $this->requestAs(
            'ownerSvc0008',
            'GET',
            "/commerce/seller/{$sellerA}/products/{$productA}"
        ));
        self::assertSame(200, $show->getStatusCode());
        self::assertSame(111, (int) $this->json($show)['data']['variants'][0]['cost_price']);

        $otherShow = $this->dispatch($this->freshRouter(), $this->requestAs(
            'ownerSvc0008',
            'GET',
            "/commerce/seller/{$sellerA}/products/{$productB}"
        ));
        self::assertSame(404, $otherShow->getStatusCode());

        $index = $this->dispatch($this->freshRouter(), $this->requestAs(
            'ownerSvc0008',
            'GET',
            "/commerce/seller/{$sellerA}/products"
        ));
        self::assertSame(200, $index->getStatusCode());
        $listed = $this->json($index)['data'];
        self::assertSame([$productA], array_column($listed, 'uuid'));
        foreach ($listed as $product) {
            foreach ($product['variants'] ?? [] as $variant) {
                self::assertNotSame(222, isset($variant['cost_price']) ? (int) $variant['cost_price'] : null);
            }
        }
    }

    public function testOperatorSeesSellerEnteredCost(): void
    {
        [$seller, $productUuid, $variantUuid] = $this->sellerVariant('svc-operator', 'ownerSvc0010');
        $this->patchAs('ownerSvc0010', $seller, $variantUuid, ['cost_price' => 333]);

        $admin = new AdminProductController(
            $this->context,
            $this->buildCatalogService(),
            new ProductRepository(),
            new VariantRepository(),
            $this->fixedTenant(),
            new ShippingClassRepository()
        );
        $body = $this->json($admin->show(Request::create('/x'), $productUuid));

        self::assertSame(333, (int) $body['data']['variants'][0]['cost_price']);
    }

    public function testOwnershipIsRecheckedAfterTheProductLock(): void
    {
        [$sellerA, $productUuid, $variantUuid] = $this->sellerVariant('svc-lock-a', 'ownerSvc0011');
        $sellerB = $this->seedSeller('svc-lock-b', 'ownerSvc0012');

        // The product moves to seller B in the window between seller A's early ownership read and
        // the product-row lock: the hook fires right after the lock claim, before the re-read.
        HookedStatement::install($this->connection->getPDO());
        HookedStatement::afterExecute(
            '/^UPDATE commerce_products\s+SET catalog_revision = catalog_revision \+ 1/',
            function () use ($productUuid, $sellerB): void {
                $this->connection->getPDO()->prepare('UPDATE commerce_products SET seller_uuid = ? WHERE uuid = ?')
                    ->execute([$sellerB['uuid'], $productUuid]);
            }
        );

        try {
            $this->buildCatalogService()
                ->updateSellerVariant($this->context, $sellerA, $variantUuid, ['cost_price' => 77]);
            self::fail('a variant whose product moved to another seller before the lock must be a 404');
        } catch (NotFoundException) {
            $this->addToAssertionCount(1);
        }

        self::assertNull($this->variantRow($variantUuid)['cost_price'], 'nothing written');
    }

    /** @return array{0: string, 1: string, 2: string} seller uuid, product uuid, variant uuid */
    private function sellerVariant(string $slug, string $owner): array
    {
        $seller = $this->seedSeller($slug, $owner);
        $product = $this->seedProduct($seller['uuid'], $slug . '-p');

        return [(string) $seller['uuid'], (string) $product['uuid'], (string) $product['variants'][0]['uuid']];
    }

    /** @param array<string,mixed> $body */
    private function patchAs(
        string $user,
        string $sellerUuid,
        string $variantUuid,
        array $body
    ): \Symfony\Component\HttpFoundation\Response {
        $request = Request::create(
            "/commerce/seller/{$sellerUuid}/variants/{$variantUuid}",
            'PATCH',
            [],
            [],
            [],
            [],
            json_encode((object) $body, JSON_THROW_ON_ERROR)
        );
        $request->headers->set('Content-Type', 'application/json');
        $request->headers->set('X-Test-User', $user);

        return $this->dispatch($this->freshRouter(), $request);
    }

    /** @param array<string,mixed> $body */
    private function requestAs(string $userUuid, string $method, string $uri, array $body = []): Request
    {
        $content = $body === [] ? null : json_encode($body, JSON_THROW_ON_ERROR);
        $request = Request::create($uri, $method, [], [], [], [], $content);
        if ($content !== null) {
            $request->headers->set('Content-Type', 'application/json');
        }
        $request->headers->set('X-Test-User', $userUuid);

        return $request;
    }

    /** @return array<string,mixed> */
    private function variantRow(string $variantUuid): array
    {
        $row = $this->connection->table('commerce_variants')->where('uuid', '=', $variantUuid)->first();
        self::assertIsArray($row);

        return $row;
    }
}
