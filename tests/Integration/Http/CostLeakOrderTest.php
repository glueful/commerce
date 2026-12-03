<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Cart\CartRepository;
use Glueful\Extensions\Commerce\Cart\CartService;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\DownloadRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Http\Admin\AdminOrderController;
use Glueful\Extensions\Commerce\Http\DTOs\AddCartLineData;
use Glueful\Extensions\Commerce\Http\DTOs\ApplyDiscountData;
use Glueful\Extensions\Commerce\Http\DTOs\CheckoutPlaceData;
use Glueful\Extensions\Commerce\Http\DTOs\CheckoutQuoteData;
use Glueful\Extensions\Commerce\Http\DTOs\OrderListQuery;
use Glueful\Extensions\Commerce\Http\DTOs\UpdateCartLineData;
use Glueful\Extensions\Commerce\Http\Storefront\CartController;
use Glueful\Extensions\Commerce\Http\Storefront\CheckoutController;
use Glueful\Extensions\Commerce\Http\Storefront\OrderController;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Invoices\ConfigSellerIdentityProvider;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Marketplace\SellerOrderRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookDeliveryRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookEndpointRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookEventRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookOutboxPublisher;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookPayloadProjector;
use Glueful\Extensions\Commerce\Orders\CheckoutService;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Orders\OrderPaymentService;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundRepository;
use Glueful\Extensions\Commerce\Payments\ManualPaymentCollector;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\ShippingQuote;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The order-line cost snapshot never reaches a shopper or a seller webhook (design spec §4,
 * §5.2): every storefront cart/checkout/order response and the seller `order.placed` payload
 * stay on their allowlists, asserted on the raw JSON so a nested leak is caught too. The
 * admin order line projection is the one surface that adds `unit_cost`.
 */
final class CostLeakOrderTest extends CommerceTestCase
{
    private const TENANT = '';

    /** @var list<list<array<string,mixed>>> lines each shipping quote call received */
    private array $shippingLinesSeen = [];

    public function testCartViewAndMutationsNeverShowUnitCost(): void
    {
        $controller = $this->cartController();
        [$token, $variantUuid] = $this->seedCartWithLine('LEAK-CART', 700);
        $this->connection->table('commerce_discounts')->insert([
            'uuid' => 'discleak001',
            'code' => 'LEAK10',
            'type' => 'percentage',
            'value' => 10,
            'usage_limit' => null,
            'once_per_buyer' => 0,
            'usage_count' => 0,
            'status' => 'active',
        ]);
        $request = static function (string $method) use ($token): Request {
            $request = Request::create('/commerce/cart', $method);
            $request->headers->set('X-Cart-Token', $token);

            return $request;
        };

        $this->assertNoCost($controller->show($request('GET')), 'show');
        $added = $controller->addLine(new AddCartLineData($variantUuid, 1), $request('POST'));
        $this->assertNoCost($added, 'addLine');
        $lineUuid = (string) $this->json($added)['data']['lines'][0]['line_uuid'];
        $this->assertNoCost(
            $controller->updateLine(new UpdateCartLineData(3), $request('PATCH'), $lineUuid),
            'updateLine'
        );
        $this->assertNoCost($controller->applyDiscount(new ApplyDiscountData('LEAK10'), $request('POST')), 'apply');
        $this->assertNoCost($controller->removeDiscount($request('DELETE')), 'removeDiscount');
        $this->assertNoCost($controller->removeLine($request('DELETE'), $lineUuid), 'removeLine');

        // The internal priced lines DO carry the snapshot -- the projection is what drops it.
        $cart = $this->cart()->byToken($this->context, $token);
        self::assertNotNull($cart);
        $cart = $this->cart()->addLine($this->context, $cart, $variantUuid, 1);
        self::assertSame(700, $this->cart()->pricedLines($this->context, $cart)[0]['unit_cost']);
    }

    public function testCheckoutQuoteNeverShowsUnitCost(): void
    {
        [$token] = $this->seedCartWithLine('LEAK-QUOTE', 700);
        $request = Request::create('/commerce/checkout/quote', 'POST');
        $request->headers->set('X-Cart-Token', $token);

        $response = $this->checkoutController()->quote(new CheckoutQuoteData(['country' => 'US']), $request);

        self::assertSame(200, $response->getStatusCode());
        $this->assertNoCost($response, 'quote');
    }

    public function testShippingProvidersNeverReceiveUnitCost(): void
    {
        [$token] = $this->seedCartWithLine('LEAK-SHIP', 700);
        $quote = Request::create('/commerce/checkout/quote', 'POST');
        $quote->headers->set('X-Cart-Token', $token);
        $this->checkoutController()->quote(new CheckoutQuoteData(['country' => 'US']), $quote);
        $place = Request::create('/commerce/checkout', 'POST');
        $place->headers->set('X-Cart-Token', $token);
        $this->checkoutController()->place(
            new CheckoutPlaceData(
                buyer: ['email' => 'buyer@example.com'],
                addresses: ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
                shipping_method: 'std'
            ),
            $place
        );

        // A shipping provider may be third-party code: the private cost snapshot never reaches it.
        self::assertNotSame([], $this->shippingLinesSeen);
        foreach ($this->shippingLinesSeen as $lines) {
            self::assertNotSame([], $lines);
            foreach ($lines as $line) {
                self::assertArrayNotHasKey('unit_cost', $line);
                self::assertArrayHasKey('unit_price', $line);
            }
        }
        self::assertSame(700, (int) $this->connection->table('commerce_order_lines')->first()['unit_cost']);
    }

    public function testPlaceOrderResponseNeverShowsUnitCost(): void
    {
        [$token] = $this->seedCartWithLine('LEAK-PLACE', 700);
        $request = Request::create('/commerce/checkout', 'POST');
        $request->headers->set('X-Cart-Token', $token);

        $response = $this->checkoutController()->place(
            new CheckoutPlaceData(
                buyer: ['email' => 'buyer@example.com'],
                addresses: ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
                shipping_method: 'std'
            ),
            $request
        );

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $this->assertNoCost($response, 'place');
        self::assertSame(700, (int) $this->connection->table('commerce_order_lines')->first()['unit_cost']);
    }

    public function testStorefrontOrderShowListAndGuestAccessNeverShowUnitCost(): void
    {
        [$token] = $this->seedCartWithLine('LEAK-ORDER', 700);
        $placed = $this->checkout()->placeOrder(
            $this->context,
            $token,
            ['email' => 'buyer@example.com', 'user_uuid' => 'userLEAK0001'],
            ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
            'std'
        );
        $number = (string) $placed['order']['order_number'];
        self::assertSame(700, (int) $this->connection->table('commerce_order_lines')->first()['unit_cost']);

        $guest = Request::create("/commerce/orders/{$number}", 'GET');
        $guest->headers->set('X-Order-Token', (string) $placed['guest_token']);
        $guestShow = $this->orderController()->show($guest, $number);
        self::assertSame(200, $guestShow->getStatusCode());
        self::assertNotEmpty($this->json($guestShow)['data']['lines']);
        $this->assertNoCost($guestShow, 'guest show');

        $owner = Request::create("/commerce/orders/{$number}", 'GET');
        $owner->attributes->set('user', ['uuid' => 'userLEAK0001']);
        $this->assertNoCost($this->orderController()->show($owner, $number), 'owner show');

        $list = Request::create('/commerce/orders', 'GET');
        $list->attributes->set('user', ['uuid' => 'userLEAK0001']);
        $mine = $this->orderController()->mine(new OrderListQuery(page: 1, per_page: 10), $list);
        self::assertSame(1, $this->json($mine)['total']);
        $this->assertNoCost($mine, 'mine');
    }

    public function testSellerOrderPlacedWebhookNeverShowsUnitCost(): void
    {
        $this->context->mergeConfigDefaults('commerce', ['marketplace' => ['enabled' => true]]);
        $this->connection->table('commerce_marketplace_settings')->insert([
            'uuid' => 'mktsetleak01',
            'tenant_uuid' => self::TENANT,
            'status' => 'active',
        ]);
        $this->connection->table('commerce_sellers')->insert([
            'uuid' => 'sellerLEAK01',
            'tenant_uuid' => self::TENANT,
            'slug' => 'sellerleak01',
            'name' => 'Seller Leak',
            'status' => 'active',
        ]);
        $this->connection->table('commerce_seller_webhook_endpoints')->insert([
            'uuid' => 'epleak000001',
            'tenant_uuid' => self::TENANT,
            'seller_uuid' => 'sellerLEAK01',
            'url' => 'https://example.test/hook',
            'subscribed_events' => json_encode(['order.placed'], JSON_THROW_ON_ERROR),
            'status' => 'active',
            'revision' => 0,
            'consecutive_failures' => 0,
            'created_by' => 'creatorLEAK1',
        ]);
        [$token] = $this->seedCartWithLine('LEAK-SELLER', 700, 'sellerLEAK01');

        $placed = $this->checkout(true)->placeOrder(
            $this->context,
            $token,
            ['email' => 'buyer@example.com', 'user_uuid' => null],
            ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
            'std'
        );

        self::assertTrue((bool) $placed['order']['marketplace_partitioned']);
        self::assertSame(700, (int) $this->connection->table('commerce_order_lines')->first()['unit_cost']);
        $events = $this->connection->table('commerce_seller_webhook_events')
            ->where('seller_uuid', '=', 'sellerLEAK01')
            ->get();
        self::assertCount(1, $events);
        self::assertSame('order.placed', $events[0]['event_type']);
        $payload = (string) $events[0]['payload'];
        self::assertStringContainsString('LEAK-SELLER', $payload, 'the payload does carry the line');
        self::assertStringNotContainsString('unit_cost', $payload);
        self::assertStringNotContainsString('cost_price', $payload);
        foreach ($this->connection->table('commerce_seller_webhook_deliveries')->get() as $delivery) {
            self::assertStringNotContainsString('unit_cost', (string) json_encode($delivery));
        }
    }

    public function testAdminOrderLinesShowUnitCost(): void
    {
        [$token] = $this->seedCartWithLine('LEAK-ADMIN', 700);
        [$tokenUnknown] = $this->seedCartWithLine('LEAK-ADMIN-NULL', null);
        $known = $this->checkout()->placeOrder(
            $this->context,
            $token,
            ['email' => 'buyer@example.com', 'user_uuid' => null],
            ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
            'std'
        );
        $unknown = $this->checkout()->placeOrder(
            $this->context,
            $tokenUnknown,
            ['email' => 'buyer@example.com', 'user_uuid' => null],
            ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
            'std'
        );

        $show = function (string $uuid): array {
            $response = $this->adminOrderController()
                ->show(Request::create("/commerce/admin/orders/{$uuid}", 'GET'), $uuid);
            self::assertSame(200, $response->getStatusCode());

            return $this->json($response)['data']['lines'][0];
        };

        $line = $show((string) $known['order']['uuid']);
        self::assertArrayHasKey('unit_cost', $line);
        self::assertSame(700, $line['unit_cost']);

        $nullLine = $show((string) $unknown['order']['uuid']);
        self::assertArrayHasKey('unit_cost', $nullLine);
        self::assertNull($nullLine['unit_cost'], 'unknown cost is null on the wire, never 0');
    }

    // -----------------------------------------------------------------
    // fixtures
    // -----------------------------------------------------------------

    private function assertNoCost(HttpResponse $response, string $step): void
    {
        $content = (string) $response->getContent();
        self::assertStringNotContainsString('unit_cost', $content, $step);
        self::assertStringNotContainsString('cost_price', $content, $step);
    }

    /** @return array{0: string, 1: string} */
    private function seedCartWithLine(string $sku, ?int $cost, ?string $sellerUuid = null): array
    {
        $catalog = new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new StockRepository()
        );
        $variant = ['sku' => $sku, 'option_values' => [], 'price' => 1000, 'currency' => 'USD'];
        if ($cost !== null) {
            $variant['cost_price'] = $cost;
        }
        $product = $catalog->createProduct($this->context, [
            'slug' => strtolower($sku),
            'name' => $sku,
            'type' => 'physical',
            'status' => 'active',
            'variants' => [$variant],
        ]);
        $variantUuid = (string) $product['variants'][0]['uuid'];
        (new StockRepository())->increment($this->context, self::TENANT, $variantUuid, 50);
        if ($sellerUuid !== null) {
            $this->connection->table('commerce_products')
                ->where('uuid', '=', $product['uuid'])
                ->update(['seller_uuid' => $sellerUuid]);
        }
        ['cart' => $cart, 'token' => $token] = $this->cart()->create($this->context);
        $this->cart()->addLine($this->context, $cart, $variantUuid, 1);

        return [$token, $variantUuid];
    }

    private function cartController(): CartController
    {
        return new CartController($this->context, $this->cart());
    }

    private function checkoutController(): CheckoutController
    {
        return new CheckoutController($this->context, $this->cart(), $this->checkout());
    }

    private function orderController(): OrderController
    {
        return new OrderController(
            $this->context,
            new OrderRepository(),
            $this->checkout(),
            new SentinelTenantResolver(),
            new RefundRepository()
        );
    }

    private function adminOrderController(): AdminOrderController
    {
        return new AdminOrderController(
            $this->context,
            new OrderRepository(),
            new StockRepository(),
            new OrderPaymentService(new OrderRepository()),
            new SentinelTenantResolver(),
            new RefundRepository(),
            new ConfigSellerIdentityProvider()
        );
    }

    private function checkout(bool $marketplace = false): CheckoutService
    {
        if (!$marketplace) {
            return new CheckoutService(
                $this->cart(),
                new DiscountRepository(),
                new DiscountService(new DiscountRepository(), new SentinelTenantResolver()),
                new StockRepository(),
                new PricingEngine(),
                $this->shipping(),
                $this->tax(),
                new OrderNumberGenerator(),
                new OrderRepository(),
                new DownloadRepository(),
                new ManualPaymentCollector(),
                new SentinelTenantResolver()
            );
        }

        return new CheckoutService(
            $this->cart(),
            new DiscountRepository(),
            new DiscountService(new DiscountRepository(), new SentinelTenantResolver()),
            new StockRepository(),
            new PricingEngine(),
            $this->shipping(),
            $this->tax(),
            new OrderNumberGenerator(),
            new OrderRepository(),
            new DownloadRepository(),
            new ManualPaymentCollector(),
            new SentinelTenantResolver(),
            new MarketplaceMode(),
            new SellerRepository(),
            new ProductRepository(),
            new SellerOrderRepository(),
            null,
            new SellerWebhookOutboxPublisher(
                new MarketplaceMode(),
                new SellerRepository(),
                new SellerWebhookEndpointRepository(),
                new SellerWebhookEventRepository(),
                new SellerWebhookDeliveryRepository(),
                new SellerWebhookPayloadProjector()
            )
        );
    }

    private function cart(): CartService
    {
        return new CartService(
            new CartRepository(),
            new VariantRepository(),
            new ProductRepository(),
            new StockRepository(),
            new DiscountRepository(),
            new PricingEngine(),
            new SentinelTenantResolver()
        );
    }

    private function shipping(): ShippingRateProvider
    {
        $seen = &$this->shippingLinesSeen;

        return new class ($seen) implements ShippingRateProvider {
            /** @param list<list<array<string,mixed>>> $seen */
            public function __construct(private array &$seen)
            {
            }

            public function quote(ApplicationContext $context, array $lines, array $shippingAddress): array
            {
                $this->seen[] = $lines;

                return [new ShippingQuote('std', 'Standard', 500)];
            }
        };
    }

    private function tax(): TaxCalculator
    {
        return new class implements TaxCalculator {
            public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
            {
                return new TaxQuote(0);
            }
        };
    }

    /** @return array<string,mixed> */
    private function json(HttpResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
