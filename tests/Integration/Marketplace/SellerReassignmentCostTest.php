<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Marketplace;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductChildrenRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\Seller\SellerCatalogProjection;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceWorkspaceLock;
use Glueful\Extensions\Commerce\Marketplace\SellerAttributionException;
use Glueful\Extensions\Commerce\Marketplace\SellerAttributionService;
use Glueful\Extensions\Commerce\Marketplace\SellerLifecycleEventRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerMembershipRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerService;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;

/**
 * A variant's cost price is private to the product's owner (design spec §5.1), so moving a
 * product to another owner clears every variant's `cost_price` inside the reassignment's
 * transaction. The public `barcode` is kept, and a reassignment to the current owner (or one
 * that aborts) changes nothing.
 */
final class SellerReassignmentCostTest extends CommerceTestCase
{
    private const TENANT = 'tenantRCOST1';

    public function testTransferClearsEveryVariantCostAndKeepsBarcodes(): void
    {
        $product = $this->seedCostedProduct('rcost-transfer');
        $sellerA = $this->seedActiveSeller('rcost-seller-a');
        $sellerB = $this->seedActiveSeller('rcost-seller-b');
        $this->setProductSeller($product, $sellerA);

        $this->service()->assign($this->context, self::TENANT, $product, $sellerB);

        $variants = $this->variantRows($product);
        self::assertCount(2, $variants);
        foreach ($variants as $variant) {
            self::assertNull($variant['cost_price'], (string) $variant['sku']);
            self::assertSame('BC-' . $variant['sku'], $variant['barcode'], 'barcode is public and kept');
        }
    }

    public function testNewOwnersSellerViewShowsNoCost(): void
    {
        $product = $this->seedCostedProduct('rcost-view');
        $sellerA = $this->seedActiveSeller('rcost-view-a');
        $sellerB = $this->seedActiveSeller('rcost-view-b');
        $this->setProductSeller($product, $sellerA);

        $this->service()->assign($this->context, self::TENANT, $product, $sellerB);

        $shown = SellerCatalogProjection::product($this->catalog()->sellerProduct($this->context, $sellerB, $product));
        foreach ($shown['variants'] as $variant) {
            self::assertArrayHasKey('cost_price', $variant);
            self::assertNull($variant['cost_price']);
        }
    }

    public function testAdoptionClearsTheOperatorsCost(): void
    {
        $product = $this->seedCostedProduct('rcost-adopt');
        $seller = $this->seedActiveSeller('rcost-adopter');

        $this->service()->assign($this->context, self::TENANT, $product, $seller);

        foreach ($this->variantRows($product) as $variant) {
            self::assertNull($variant['cost_price']);
        }
    }

    public function testReassigningToTheCurrentOwnerKeepsTheCost(): void
    {
        $product = $this->seedCostedProduct('rcost-same');
        $seller = $this->seedActiveSeller('rcost-same-seller');
        $this->setProductSeller($product, $seller);

        $this->service()->assign($this->context, self::TENANT, $product, $seller);

        self::assertSame([300, 500], $this->costs($product));
    }

    public function testAnAbortedTransferKeepsTheCost(): void
    {
        $product = $this->seedCostedProduct('rcost-stale');
        $sellerA = $this->seedActiveSeller('rcost-stale-a');
        $sellerB = $this->seedActiveSeller('rcost-stale-b');
        $sellerC = $this->seedActiveSeller('rcost-stale-c');
        $this->setProductSeller($product, $sellerA);

        // A competing transfer lands between the snapshot and the post-lock re-read.
        $service = $this->service(function () use ($product, $sellerC): void {
            $this->setProductSeller($product, $sellerC);
        });

        try {
            $service->assign($this->context, self::TENANT, $product, $sellerB);
            self::fail('a stale-source transfer must abort');
        } catch (SellerAttributionException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([300, 500], $this->costs($product));
    }

    /** @return list<int|null> variant costs, by sku */
    private function costs(string $productUuid): array
    {
        return array_map(
            static fn (array $row): ?int => $row['cost_price'] === null ? null : (int) $row['cost_price'],
            $this->variantRows($productUuid)
        );
    }

    /** @return list<array<string,mixed>> */
    private function variantRows(string $productUuid): array
    {
        return $this->connection->table('commerce_variants')
            ->where('product_uuid', '=', $productUuid)
            ->orderBy('sku', 'ASC')
            ->get();
    }

    private function service(?callable $afterSnapshotHook = null): SellerAttributionService
    {
        return new SellerAttributionService(
            new MarketplaceWorkspaceLock(),
            new SellerRepository(),
            new ProductRepository(),
            $afterSnapshotHook
        );
    }

    private function catalog(): CatalogService
    {
        return new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            $this->fixedTenant(),
            new StockRepository(),
            new ProductChildrenRepository(),
            new ShippingClassRepository()
        );
    }

    private function seedActiveSeller(string $slug): string
    {
        $seller = (new SellerService(
            new SellerRepository(),
            new SellerMembershipRepository(),
            new SellerLifecycleEventRepository()
        ))->create(
            $this->context,
            self::TENANT,
            $slug,
            ucfirst(str_replace('-', ' ', $slug)),
            null,
            'ownerUser' . substr(md5($slug), 0, 3)
        );

        return (string) $seller['uuid'];
    }

    /** A live, unassigned product with two costed, barcoded variants (costs 300 and 500). */
    private function seedCostedProduct(string $slug): string
    {
        $sku = strtoupper(str_replace('-', '', $slug));
        $product = $this->catalog()->createProduct($this->context, [
            'slug' => $slug,
            'name' => $slug,
            'type' => 'physical',
            'status' => 'active',
            'options' => [['name' => 'Size', 'values' => ['S', 'M']]],
            'variants' => [
                [
                    'sku' => $sku . 'A',
                    'option_values' => ['Size' => 'S'],
                    'price' => 1000,
                    'currency' => 'USD',
                    'cost_price' => 300,
                    'barcode' => 'BC-' . $sku . 'A',
                ],
                [
                    'sku' => $sku . 'B',
                    'option_values' => ['Size' => 'M'],
                    'price' => 1000,
                    'currency' => 'USD',
                    'cost_price' => 500,
                    'barcode' => 'BC-' . $sku . 'B',
                ],
            ],
        ]);

        return (string) $product['uuid'];
    }

    private function fixedTenant(): CurrentTenantResolver
    {
        return new class (self::TENANT) implements CurrentTenantResolver {
            public function __construct(private string $tenant)
            {
            }

            public function tenantUuid(ApplicationContext $context): string
            {
                return $this->tenant;
            }
        };
    }

    private function setProductSeller(string $productUuid, string $sellerUuid): void
    {
        $this->connection->table('commerce_products')
            ->where('uuid', '=', $productUuid)
            ->update(['seller_uuid' => $sellerUuid]);
    }
}
