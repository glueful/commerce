<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Container\Container;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Container\Loader\DefaultServicesLoader;
use Glueful\Extensions\Commerce\Cart\CartPruner;
use Glueful\Extensions\Commerce\Cart\CartRepository;
use Glueful\Extensions\Commerce\Cart\CartService;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\CategoryRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\ReviewRepository;
use Glueful\Extensions\Commerce\Catalog\ReviewService;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\CommerceServiceProvider;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceCartTables;
use Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceCatalogTables;
use Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceDiscountTables;
use Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceInventoryTables;
use Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceOrderTables;
use Glueful\Extensions\Commerce\Database\Migrations\PrecreateDiscountRedemptionsOnMysql;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Http\Admin\AdminDiscountController;
use Glueful\Extensions\Commerce\Http\Admin\AdminOrderController;
use Glueful\Extensions\Commerce\Http\Admin\AdminProductController;
use Glueful\Extensions\Commerce\Http\Admin\AdminStockController;
use Glueful\Extensions\Commerce\Http\Admin\AdminStockLocationController;
use Glueful\Extensions\Commerce\Http\Admin\AdminVariantLookupController;
use Glueful\Extensions\Commerce\Http\DTOs\StockAdjustmentData;
use Glueful\Extensions\Commerce\Http\DTOs\StockLocationListQuery;
use Glueful\Extensions\Commerce\Http\Storefront\CartController;
use Glueful\Extensions\Commerce\Http\Storefront\CategoryController;
use Glueful\Extensions\Commerce\Http\Storefront\CheckoutController;
use Glueful\Extensions\Commerce\Http\Storefront\OrderController;
use Glueful\Extensions\Commerce\Http\Storefront\ProductController;
use Glueful\Extensions\Commerce\Http\Storefront\ReviewController;
use Glueful\Extensions\Commerce\Http\DTOs\StoreReviewData;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockMovementRepository;
use Glueful\Extensions\Commerce\Inventory\StockLevelStore;
use Glueful\Extensions\Commerce\Inventory\StockReasons;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Orders\CheckoutService;
use Glueful\Extensions\Commerce\Orders\DraftFinalizationService;
use Glueful\Extensions\Commerce\Orders\DraftOrderService;
use Glueful\Extensions\Commerce\Orders\ExpiryService;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Orders\OrderPaymentService;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Payments\OrderPaymentConfirmationHandler;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tenancy\TenantAdopter;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Contracts\Payments\PaymentCollector;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\TenantTableRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class ServiceProviderWiringTest extends CommerceTestCase
{
    public function testServicesExposeEveryPublicCommerceDefinition(): void
    {
        $services = CommerceServiceProvider::services();

        foreach ($this->expectedServiceIds() as $id) {
            self::assertIsArray($services[$id] ?? null, "Missing service definition: {$id}");
            self::assertTrue($services[$id]['shared'], "Service must be shared: {$id}");
        }

        foreach (
            [
            CatalogService::class,
            InventoryService::class,
            DiscountService::class,
            CartService::class,
            CheckoutService::class,
            ExpiryService::class,
            OrderPaymentConfirmationHandler::class,
            ProductController::class,
            CategoryController::class,
            ReviewController::class,
            CartController::class,
            CheckoutController::class,
            OrderController::class,
            AdminProductController::class,
            AdminStockController::class,
            AdminDiscountController::class,
            AdminOrderController::class,
            AdminVariantLookupController::class,
            ] as $id
        ) {
            self::assertArrayHasKey('factory', $services[$id], "Missing factory: {$id}");
        }

        // TaxCalculator::class is the DelegatingTaxCalculator(Db, FlatRate)
        // chain built by a factory (design spec §4), not a plain class
        // definition -- see CommerceServiceProvider::makeTaxCalculator().
        self::assertSame(
            [CommerceServiceProvider::class, 'makeTaxCalculator'],
            $services[TaxCalculator::class]['factory']
        );
        // ShippingRateProvider::class is the DelegatingShippingRateProvider(Db,
        // Config) chain built by a factory (design spec §4), not a plain class
        // definition -- see CommerceServiceProvider::makeShippingRateProvider().
        self::assertSame(
            [CommerceServiceProvider::class, 'makeShippingRateProvider'],
            $services[ShippingRateProvider::class]['factory']
        );
    }

    public function testCommerceDoesNotBindSharedExtensionContracts(): void
    {
        $services = CommerceServiceProvider::services();

        self::assertArrayNotHasKey(PaymentCollector::class, $services);
        self::assertArrayNotHasKey(CurrentTenantResolver::class, $services);
        self::assertArrayNotHasKey(TenantTableRegistry::class, $services);
    }

    /**
     * `makeAdminDiscountController` (Layer 6 Task 3) was previously missing the
     * `DiscountService` binding the show/update/delete actions delegate to --
     * this proves the factory-built controller resolves and actually exercises
     * the shared service (not just that a definition array entry exists).
     */
    public function testMakeAdminDiscountControllerFactoryResolvesTheSharedDiscountService(): void
    {
        $this->bind(ApplicationContext::class, $this->context);
        $this->bind(DiscountRepository::class, new DiscountRepository());
        $this->bind(
            DiscountService::class,
            new DiscountService(new DiscountRepository(), new SentinelTenantResolver())
        );

        $controller = CommerceServiceProvider::makeAdminDiscountController($this->contextContainer());

        $this->connection->table('commerce_discounts')->insert([
            'uuid' => 'discwiring01',
            'tenant_uuid' => '',
            'code' => 'WIRING',
            'type' => 'percentage',
            'value' => 500,
        ]);

        $response = $controller->show(Request::create('/x'), 'discwiring01');
        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * `Http\Storefront\CategoryController` (Layer 6 Task 5) is a brand-new
     * controller -- this proves its factory actually resolves a working
     * `CategoryRepository` (not just that a definition array entry exists) by
     * exercising the real public tree endpoint end to end.
     */
    public function testMakeCategoryControllerFactoryResolvesTheSharedCategoryRepository(): void
    {
        $this->bind(ApplicationContext::class, $this->context);
        $this->bind(CategoryRepository::class, new CategoryRepository());

        $controller = CommerceServiceProvider::makeCategoryController($this->contextContainer());

        $this->connection->table('commerce_categories')->insert([
            'uuid' => 'catwiring001',
            'tenant_uuid' => '',
            'slug' => 'wiring',
            'name' => 'Wiring',
        ]);

        $response = $controller->index(Request::create('/x'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['wiring'], array_column($this->json($response)['data'], 'slug'));
    }

    /**
     * `Http\Storefront\ReviewController` (Layer 6 Task 6) is a brand-new
     * controller -- this proves its factory actually resolves a working
     * `ReviewService` (not just that a definition array entry exists) by
     * exercising the real public submit endpoint end to end.
     */
    public function testMakeReviewControllerFactoryResolvesTheSharedReviewService(): void
    {
        $this->bind(ApplicationContext::class, $this->context);
        $this->bind(ReviewRepository::class, new ReviewRepository());
        $this->bind(ProductRepository::class, new ProductRepository());
        $this->bind(
            ReviewService::class,
            new ReviewService(new ReviewRepository(), new ProductRepository(), new SentinelTenantResolver())
        );

        $controller = CommerceServiceProvider::makeReviewController($this->contextContainer());

        $this->connection->table('commerce_products')->insert([
            'uuid' => 'prodwiring01',
            'tenant_uuid' => '',
            'slug' => 'wiring-product',
            'name' => 'Wiring Product',
            'type' => 'physical',
            'status' => 'active',
        ]);

        $response = $controller->store(
            new StoreReviewData(rating: 5, body: 'Great.', author_name: 'Jane', author_email: 'jane@example.com'),
            Request::create('/x', 'POST'),
            'wiring-product'
        );

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['status' => 'pending'], $this->json($response)['data']);
    }

    public function testServicesLoadThroughRealDefaultServicesLoaderInProductionMode(): void
    {
        $definitions = (new DefaultServicesLoader())->load(
            CommerceServiceProvider::services(),
            CommerceServiceProvider::class,
            prod: true
        );

        foreach ($this->expectedServiceIds() as $id) {
            self::assertArrayHasKey($id, $definitions);
        }

        self::assertInstanceOf(FactoryDefinition::class, $definitions[CatalogService::class]);
        self::assertInstanceOf(FactoryDefinition::class, $definitions[CheckoutService::class]);
    }

    /**
     * Stock locations (1.15.0): every new or widened factory (including the
     * checkout, draft-order and draft-finalization services that now take the
     * StockLocationResolver) resolves through the REAL provider definitions in a
     * real {@see Container} (production-mode loader), and the resolved graph is
     * one shared, working object graph -- not just array entries.
     */
    public function testStockLocationFactoriesResolveThroughTheRealProvider(): void
    {
        $this->bind(ApplicationContext::class, $this->context);
        $container = new Container(
            (new DefaultServicesLoader())->load(
                CommerceServiceProvider::services(),
                CommerceServiceProvider::class,
                prod: true
            ),
            $this->contextContainer()
        );
        // Services that resolve collaborators through app($context, ...) see the same graph.
        $this->context->setContainer($container);

        foreach (
            [
                StockLocationRepository::class,
                StockTransferRepository::class,
                StockMovementRepository::class,
                StockLocationResolver::class,
                StockLocationService::class,
                StockLevelStore::class,
                StockRepository::class,
                InventoryService::class,
                // Cost/barcode/write-off Task 6: built from commerce.stock.adjustment_reasons.
                StockReasons::class,
                AdminStockController::class,
                AdminStockLocationController::class,
                // Widened in Task 6 to take the StockLocationResolver.
                CheckoutService::class,
                DraftOrderService::class,
                DraftFinalizationService::class,
            ] as $id
        ) {
            self::assertInstanceOf($id, $container->get($id), $id);
            self::assertSame($container->get($id), $container->get($id), "shared: {$id}");
        }

        $location = $container->get(StockLocationService::class)
            ->create($this->context, ['name' => 'Warehouse 1', 'code' => 'WH1']);
        $main = $container->get(StockLocationResolver::class)->defaultFor($this->context, '');

        $index = $container->get(AdminStockLocationController::class)
            ->index(new StockLocationListQuery(), Request::create('/x'));
        self::assertSame(200, $index->getStatusCode());
        self::assertSame(['MAIN', 'WH1'], array_column($this->json($index)['data'], 'code'));

        // D1: the repository writes its level rows through the shared StockLevelStore.
        self::assertSame(
            $container->get(StockLevelStore::class),
            (new \ReflectionProperty(StockRepository::class, 'levelStore'))
                ->getValue($container->get(StockRepository::class)),
            'StockRepository is wired with the shared StockLevelStore'
        );
        $container->get(StockRepository::class)->ensureRow($this->context, '', 'varwiring001', true);
        $adjusted = $container->get(AdminStockController::class)->adjust(
            new StockAdjustmentData(delta: 5, location_uuid: (string) $location['uuid']),
            Request::create('/x', 'POST'),
            'varwiring001'
        );
        self::assertSame(200, $adjusted->getStatusCode(), (string) $adjusted->getContent());
        self::assertSame(5, $this->json($adjusted)['data']['location_quantity']);

        $transfer = $container->get(InventoryService::class)->transfer(
            $this->context,
            (string) $location['uuid'],
            $main,
            [['variant_uuid' => 'varwiring001', 'quantity' => 2]],
            'wiring-key'
        );
        $shown = $container->get(AdminStockController::class)
            ->showTransfer(Request::create('/x'), (string) $transfer['transfer']['uuid']);
        self::assertSame(200, $shown->getStatusCode());
        self::assertSame(
            2,
            $container->get(StockRepository::class)->quantity($this->context, '', 'varwiring001', $main)
        );
        self::assertSame(
            1,
            $container->get(StockMovementRepository::class)
                ->paginate($this->context, '', ['reason' => 'transfer_in'], 1, 10)['total']
        );
    }

    public function testMigrationClassesAreInstantiable(): void
    {
        foreach (
            [
            CreateCommerceCatalogTables::class,
            CreateCommerceInventoryTables::class,
            CreateCommerceCartTables::class,
            CreateCommerceOrderTables::class,
            PrecreateDiscountRedemptionsOnMysql::class,
            CreateCommerceDiscountTables::class,
            ] as $migration
        ) {
            self::assertInstanceOf($migration, new $migration());
        }
    }

    public function testProviderMetadataComesFromComposerExtra(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../../composer.json'), true);
        self::assertSame(
            $composer['extra']['glueful']['version'],
            CommerceServiceProvider::composerVersion()
        );

        $provider = new CommerceServiceProvider($this->contextContainer());
        self::assertSame('Commerce', $provider->getName());
        self::assertSame(CommerceServiceProvider::composerVersion(), $provider->getVersion());
    }

    /** @return list<class-string> */
    private function expectedServiceIds(): array
    {
        return [
            \Glueful\Extensions\Commerce\Wishlist\WishlistService::class,
            \Glueful\Extensions\Commerce\Orders\GuestOrderClaimService::class,
            \Glueful\Extensions\Commerce\Http\Storefront\AccountWishlistController::class,
            ProductRepository::class,
            VariantRepository::class,
            CatalogService::class,
            StockRepository::class,
            InventoryService::class,
            StockReasons::class,
            DiscountRepository::class,
            DiscountService::class,
            PricingEngine::class,
            CartRepository::class,
            CartService::class,
            CartPruner::class,
            TaxCalculator::class,
            ShippingRateProvider::class,
            OrderNumberGenerator::class,
            OrderRepository::class,
            CheckoutService::class,
            OrderPaymentService::class,
            TenantAdopter::class,
            ExpiryService::class,
            OrderPaymentConfirmationHandler::class,
            ProductController::class,
            CategoryController::class,
            ReviewController::class,
            CartController::class,
            CheckoutController::class,
            OrderController::class,
            AdminProductController::class,
            AdminStockController::class,
            AdminDiscountController::class,
            AdminOrderController::class,
            AdminVariantLookupController::class,
            // Stock locations (1.15.0).
            StockLevelStore::class,
            StockLocationRepository::class,
            StockTransferRepository::class,
            StockMovementRepository::class,
            StockLocationResolver::class,
            StockLocationService::class,
            AdminStockLocationController::class,
        ];
    }

    /** @return array<string,mixed> */
    private function json(HttpResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
