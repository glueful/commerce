<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Orders;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Events\EventDispatcher;
use Glueful\Events\EventService;
use Glueful\Events\ListenerProvider;
use Glueful\Extensions\Commerce\Cart\CartRepository;
use Glueful\Extensions\Commerce\Cart\CartService;
use Glueful\Extensions\Commerce\Catalog\AddonRepository;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\DownloadRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Http\Admin\AdminOrderDraftController;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Marketplace\SellerOrderRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerRepository;
use Glueful\Extensions\Commerce\Orders\CheckoutService;
use Glueful\Extensions\Commerce\Orders\DraftAttemptRepository;
use Glueful\Extensions\Commerce\Orders\DraftCleanupService;
use Glueful\Extensions\Commerce\Orders\DraftFinalizationService;
use Glueful\Extensions\Commerce\Orders\DraftOrderService;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Orders\OrderPaymentService;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\PurchasableLineResolver;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundInput;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundService;
use Glueful\Extensions\Commerce\Payments\ManualPaymentCollector;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\ShippingQuote;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Order-line cost snapshot (design spec §5.2): `commerce_order_lines.unit_cost` is copied
 * once from the variant's `cost_price` when the line is priced authoritatively -- at
 * checkout, or at draft finalization (replacing the draft's advisory value) -- and is never
 * rewritten afterwards. Unknown cost is NULL, never 0.
 */
final class LineCostSnapshotTest extends CommerceTestCase
{
    private const TENANT = '';

    protected function setUp(): void
    {
        parent::setUp();

        $listeners = new ListenerProvider();
        $this->bind(EventService::class, new EventService(new EventDispatcher($listeners), $listeners));
    }

    public function testCheckoutWritesTheVariantCostOntoEachLine(): void
    {
        $a = $this->seedVariant('LCS-A', 1000, 400);
        $b = $this->seedVariant('LCS-B', 2500, 0);
        $token = $this->cartWith([[$a, 2], [$b, 1]]);

        $order = $this->checkout()->placeOrder($this->context, $token, $this->buyer(), $this->addresses(), 'std');

        $lines = $this->linesBySku((string) $order['order']['uuid']);
        self::assertSame(400, $lines['LCS-A']['unit_cost']);
        self::assertSame(0, $lines['LCS-B']['unit_cost'], 'a recorded zero cost is free stock, kept as 0');
    }

    public function testCheckoutWritesNullWhenTheVariantHasNoCost(): void
    {
        $variant = $this->seedVariant('LCS-NULL', 1000, null);
        $token = $this->cartWith([[$variant, 1]]);

        $order = $this->checkout()->placeOrder($this->context, $token, $this->buyer(), $this->addresses(), 'std');

        $line = $this->linesBySku((string) $order['order']['uuid'])['LCS-NULL'];
        self::assertArrayHasKey('unit_cost', $line);
        self::assertNull($line['unit_cost'], 'unknown cost is NULL, never 0');
    }

    public function testACostEditAfterCheckoutDoesNotChangeTheLine(): void
    {
        $variant = $this->seedVariant('LCS-EDIT', 1000, 300);
        $token = $this->cartWith([[$variant, 1]]);
        $order = $this->checkout()->placeOrder($this->context, $token, $this->buyer(), $this->addresses(), 'std');

        $this->catalog()->updateVariant($this->context, $variant, ['cost_price' => 900]);
        $this->catalog()->updateVariant($this->context, $variant, ['cost_price' => null]);

        self::assertSame(300, $this->linesBySku((string) $order['order']['uuid'])['LCS-EDIT']['unit_cost']);
    }

    public function testADraftLineCarriesAdvisoryCostThenFinalizeReplacesIt(): void
    {
        $variant = $this->seedVariant('LCS-DRAFT', 1000, 300);
        $uuid = $this->createDraft();
        $this->addDraftLine($uuid, $variant, 2);

        self::assertSame(300, $this->linesBySku($uuid)['LCS-DRAFT']['unit_cost'], 'advisory value on the draft');

        $this->catalog()->updateVariant($this->context, $variant, ['cost_price' => 400]);
        $response = $this->finalize($uuid, 'lcs-finalize-key-0001', 1);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $lines = $this->linesBySku($uuid);
        self::assertCount(1, $lines);
        self::assertSame(400, $lines['LCS-DRAFT']['unit_cost'], 'finalize writes the authoritative cost');

        $movement = $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', $variant)
            ->where('reason', '=', 'order')
            ->first();
        self::assertIsArray($movement, 'finalize writes the order movement');
        self::assertSame(400, (int) $movement['unit_cost'], 'the order movement carries the finalized line snapshot');
    }

    public function testFinalizedDraftLineCostNeverChangesAgain(): void
    {
        $variant = $this->seedVariant('LCS-FINAL', 1000, null);
        $uuid = $this->createDraft();
        $this->addDraftLine($uuid, $variant, 1);
        $this->catalog()->updateVariant($this->context, $variant, ['cost_price' => 250]);
        $response = $this->finalize($uuid, 'lcs-finalize-key-0002', 1);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(250, $this->linesBySku($uuid)['LCS-FINAL']['unit_cost']);

        $this->catalog()->updateVariant($this->context, $variant, ['cost_price' => 999]);
        $replay = $this->finalize($uuid, 'lcs-finalize-key-0002', 1);
        self::assertSame(200, $replay->getStatusCode(), (string) $replay->getContent());

        self::assertSame(250, $this->linesBySku($uuid)['LCS-FINAL']['unit_cost']);
    }

    public function testRefundLeavesUnitCostUntouched(): void
    {
        $variant = $this->seedVariant('LCS-REFUND', 1000, 350);
        $token = $this->cartWith([[$variant, 2]]);
        $order = $this->checkout()->placeOrder($this->context, $token, $this->buyer(), $this->addresses(), 'std');
        $orderUuid = (string) $order['order']['uuid'];
        (new OrderPaymentService(new OrderRepository()))->markPaid($this->context, self::TENANT, $orderUuid);
        $this->catalog()->updateVariant($this->context, $variant, ['cost_price' => 800]);

        $refunds = new RefundService(
            new OrderRepository(),
            new RefundRepository(),
            new StockRepository(),
            new SentinelTenantResolver()
        );
        $before = $this->linesBySku($orderUuid)['LCS-REFUND'];
        $refundLines = [[
            'order_line_uuid' => (string) $before['uuid'],
            'quantity' => 2,
            'amount' => (int) $before['line_total'],
        ]];
        $refunds->issue($this->context, $orderUuid, new RefundInput(null, 'full', $refundLines, true), 'lcs-refund-1');

        $line = $this->linesBySku($orderUuid)['LCS-REFUND'];
        self::assertSame(350, $line['unit_cost']);
        self::assertSame(
            1,
            $this->connection->table('commerce_refunds')->where('order_uuid', '=', $orderUuid)->count(),
            'the refund happened'
        );
    }

    public function testMarketplacePartitionedCheckoutSnapshotsCostPerLine(): void
    {
        $this->context->mergeConfigDefaults('commerce', ['marketplace' => ['enabled' => true]]);
        $this->connection->table('commerce_marketplace_settings')->insert([
            'uuid' => 'mktsetlcs001',
            'tenant_uuid' => self::TENANT,
            'status' => 'active',
        ]);
        foreach (['sellerLCSA01', 'sellerLCSB01'] as $seller) {
            $this->connection->table('commerce_sellers')->insert([
                'uuid' => $seller,
                'tenant_uuid' => self::TENANT,
                'slug' => strtolower($seller),
                'name' => $seller,
                'status' => 'active',
            ]);
        }
        $x = $this->seedVariant('LCS-MX', 5000, 1200, 'sellerLCSA01');
        $y = $this->seedVariant('LCS-MY', 3000, null, 'sellerLCSB01');
        $token = $this->cartWith([[$x, 1], [$y, 3]]);

        $order = $this->checkout(true)->placeOrder($this->context, $token, $this->buyer(), $this->addresses(), 'std');

        self::assertTrue((bool) $order['order']['marketplace_partitioned']);
        $lines = $this->linesBySku((string) $order['order']['uuid']);
        self::assertSame('sellerLCSA01', $lines['LCS-MX']['seller_uuid']);
        self::assertSame(1200, $lines['LCS-MX']['unit_cost']);
        self::assertSame('sellerLCSB01', $lines['LCS-MY']['seller_uuid']);
        self::assertNull($lines['LCS-MY']['unit_cost']);
    }

    // -----------------------------------------------------------------
    // fixtures
    // -----------------------------------------------------------------

    private function catalog(): CatalogService
    {
        return new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new StockRepository(),
            null,
            new ShippingClassRepository()
        );
    }

    private function seedVariant(string $sku, int $price, ?int $cost, ?string $sellerUuid = null): string
    {
        $variant = ['sku' => $sku, 'option_values' => [], 'price' => $price, 'currency' => 'USD'];
        if ($cost !== null) {
            $variant['cost_price'] = $cost;
        }
        $product = $this->catalog()->createProduct($this->context, [
            'slug' => strtolower($sku),
            'name' => $sku,
            'type' => 'physical',
            'status' => 'active',
            'variants' => [$variant],
        ]);
        $variantUuid = (string) $product['variants'][0]['uuid'];
        (new StockRepository())->increment($this->context, self::TENANT, $variantUuid, 100);

        if ($sellerUuid !== null) {
            $this->connection->table('commerce_products')
                ->where('uuid', '=', $product['uuid'])
                ->update(['seller_uuid' => $sellerUuid]);
        }

        return $variantUuid;
    }

    /** @param list<array{0:string,1:int}> $lines */
    private function cartWith(array $lines): string
    {
        $cart = $this->cart();
        ['cart' => $row, 'token' => $token] = $cart->create($this->context);
        foreach ($lines as [$variantUuid, $quantity]) {
            $row = $cart->addLine($this->context, $row, $variantUuid, $quantity);
        }

        return $token;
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
            new SellerOrderRepository()
        );
    }

    private function createDraft(): string
    {
        $response = $this->draftController()->store($this->request('/commerce/admin/orders/drafts', []));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return (string) $this->json($response)['data']['uuid'];
    }

    private function addDraftLine(string $uuid, string $variantUuid, int $quantity): void
    {
        $response = $this->draftController()->storeLine(
            $this->request('/commerce/admin/orders/drafts/' . $uuid . '/lines', [
                'variant_uuid' => $variantUuid,
                'quantity' => $quantity,
            ]),
            $uuid
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    }

    private function finalize(string $uuid, string $key, int $expectedRevision): HttpResponse
    {
        return $this->draftController()->finalize(
            Request::create(
                '/commerce/admin/orders/drafts/' . $uuid . '/finalize',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X_IDEMPOTENCY_KEY' => $key],
                json_encode(['expected_revision' => $expectedRevision], JSON_THROW_ON_ERROR)
            ),
            $uuid
        );
    }

    /** @param array<string,mixed> $body */
    private function request(string $path, array $body): Request
    {
        return Request::create(
            $path,
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR)
        );
    }

    private function draftController(): AdminOrderDraftController
    {
        $tenants = new SentinelTenantResolver();
        $discounts = new DiscountRepository();
        $drafts = new DraftOrderService(
            new OrderRepository(),
            $this->resolver(),
            new PricingEngine(),
            $this->shipping(),
            $this->tax(),
            $discounts,
            new DiscountService($discounts, $tenants),
            new DraftCleanupService(new OrderRepository(), $tenants),
            $tenants,
            new MarketplaceMode()
        );
        $finalization = new DraftFinalizationService(
            new OrderRepository(),
            new DraftAttemptRepository(),
            $this->resolver(),
            new PricingEngine(),
            $this->shipping(),
            $this->tax(),
            $discounts,
            new DiscountService($discounts, $tenants),
            new StockRepository(),
            new OrderNumberGenerator(),
            $tenants,
            new MarketplaceMode()
        );

        return new AdminOrderDraftController($this->context, $drafts, $finalization);
    }

    private function resolver(): PurchasableLineResolver
    {
        return new PurchasableLineResolver(
            new VariantRepository(),
            new ProductRepository(),
            new AddonRepository(),
            new ShippingClassRepository()
        );
    }

    private function shipping(): ShippingRateProvider
    {
        return new class implements ShippingRateProvider {
            public function quote(ApplicationContext $context, array $lines, array $shippingAddress): array
            {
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

    /** @return array{email: string, user_uuid: null} */
    private function buyer(): array
    {
        return ['email' => 'buyer@example.com', 'user_uuid' => null];
    }

    /** @return array{shipping: array{country: string}, billing: array{country: string}} */
    private function addresses(): array
    {
        return ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']];
    }

    /**
     * Raw order-line rows keyed by sku, `unit_cost` normalised to `?int` so the assertions
     * distinguish NULL from 0 on every driver.
     *
     * @return array<string,array<string,mixed>>
     */
    private function linesBySku(string $orderUuid): array
    {
        $rows = $this->connection->table('commerce_order_lines')
            ->where('order_uuid', '=', $orderUuid)
            ->orderBy('id', 'ASC')
            ->get();

        $bySku = [];
        foreach ($rows as $row) {
            $row['unit_cost'] = array_key_exists('unit_cost', $row) && $row['unit_cost'] !== null
                ? (int) $row['unit_cost']
                : ($row['unit_cost'] ?? null);
            $bySku[(string) $row['sku']] = $row;
        }

        return $bySku;
    }

    /** @return array<string,mixed> */
    private function json(HttpResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
