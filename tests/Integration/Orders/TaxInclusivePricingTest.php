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
use Glueful\Extensions\Commerce\Contracts\InclusiveTaxCalculator;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Http\Admin\AdminOrderDraftController;
use Glueful\Extensions\Commerce\Http\Admin\OrderProjection;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Orders\CheckoutService;
use Glueful\Extensions\Commerce\Orders\DraftAttemptRepository;
use Glueful\Extensions\Commerce\Orders\DraftCleanupService;
use Glueful\Extensions\Commerce\Orders\DraftFinalizationService;
use Glueful\Extensions\Commerce\Orders\DraftOrderService;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\PurchasableLineResolver;
use Glueful\Extensions\Commerce\Payments\ManualPaymentCollector;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\ShippingQuote;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Support\DiagnosticsReport;
use Glueful\Extensions\Commerce\Tax\DbTaxCalculator;
use Glueful\Extensions\Commerce\Tax\DelegatingTaxCalculator;
use Glueful\Extensions\Commerce\Tax\FlatRateTaxCalculator;
use Glueful\Extensions\Commerce\Tax\TaxConfigurationException;
use Glueful\Extensions\Commerce\Tax\TaxRateRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Tax-inclusive prices across every pricing path (design §5, §6, §8): storefront checkout
 * quote and placement, admin draft re-pricing and draft finalization, in both modes, through
 * the real DelegatingTaxCalculator and seeded 20% VAT rates (shipping taxable). Also: the mode
 * frozen on the order, failing closed for a calculator that cannot extract (D4), and the
 * diagnostics check that flags it.
 */
final class TaxInclusivePricingTest extends CommerceTestCase
{
    private const KEY = 'tax-inclusive-key-0001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->insertRate(['rate_bps' => 2000, 'label' => 'VAT', 'shipping_taxable' => true]);

        $listeners = new ListenerProvider();
        $this->bind(EventService::class, new EventService(new EventDispatcher($listeners), $listeners));
    }

    // -----------------------------------------------------------------
    // Storefront checkout: quote and placement
    // -----------------------------------------------------------------

    public function testInclusiveQuoteAndPlacedOrderAgreeAndTheTaxIsNotAdded(): void
    {
        $this->inclusive();
        [$token] = $this->seedCart('SKU-INC-1', 1200);
        $cart = $this->cart()->byToken($this->context, $token);
        self::assertNotNull($cart);

        $quote = $this->checkout()->quote($this->context, $cart, ['country' => 'GB'], 'std');
        $order = $this->place($token);

        // 1200 contains 200 VAT; shipping 600 contains 100.
        self::assertSame(300, $quote['totals']->taxTotal);
        self::assertSame(1800, $quote['totals']->grandTotal);
        self::assertSame(300, (int) $order['tax_total']);
        self::assertSame(1800, (int) $order['grand_total']);
        self::assertTrue((bool) $this->orderRow((string) $order['uuid'])['prices_include_tax']);
    }

    public function testExclusiveModeIsUnchanged(): void
    {
        [$token] = $this->seedCart('SKU-EXC-1', 1200);
        $cart = $this->cart()->byToken($this->context, $token);
        self::assertNotNull($cart);

        $quote = $this->checkout()->quote($this->context, $cart, ['country' => 'GB'], 'std');
        $order = $this->place($token);

        self::assertSame(360, $quote['totals']->taxTotal);
        self::assertSame(2160, $quote['totals']->grandTotal);
        self::assertSame(2160, (int) $order['grand_total']);
        self::assertFalse((bool) $this->orderRow((string) $order['uuid'])['prices_include_tax']);
    }

    public function testInclusiveFixedDiscountIsTakenOffTheGrossPrice(): void
    {
        $this->inclusive();
        [$token] = $this->seedCart('SKU-INC-FIX', 1200);
        $this->seedDiscount('TAKE200', 'fixed', 200);
        $cart = $this->cart()->byToken($this->context, $token);
        self::assertNotNull($cart);
        $this->cart()->applyDiscount($this->context, $cart, 'TAKE200');

        $order = $this->place($token);

        // 1000 gross after the discount contains 167 (166.67); shipping 600 contains 100.
        self::assertSame(200, (int) $order['discount_total']);
        self::assertSame(267, (int) $order['tax_total']);
        self::assertSame(1600, (int) $order['grand_total']);
    }

    public function testInclusiveFreeShippingExtractsNothingFromShipping(): void
    {
        $this->inclusive();
        [$token] = $this->seedCart('SKU-INC-FS', 1200);
        $this->seedDiscount('SHIPFREE', 'free_shipping', 0);
        $cart = $this->cart()->byToken($this->context, $token);
        self::assertNotNull($cart);
        $this->cart()->applyDiscount($this->context, $cart, 'SHIPFREE');

        $order = $this->place($token);

        self::assertSame(0, (int) $order['shipping_total']);
        self::assertSame(200, (int) $order['tax_total']);
        self::assertSame(1200, (int) $order['grand_total']);
    }

    public function testACalculatorThatCannotExtractFailsClosedAndWritesNoOrder(): void
    {
        $this->inclusive();
        [$token, $variantUuid] = $this->seedCart('SKU-INC-FAIL', 1200);

        try {
            $this->checkout($this->exclusiveOnlyTax())
                ->placeOrder($this->context, $token, $this->buyer(), $this->addresses(), 'std');
            self::fail('an exclusive-only calculator must not price a tax-inclusive order');
        } catch (TaxConfigurationException $e) {
            self::assertStringContainsString('prices_include_tax', $e->getMessage());
        }

        self::assertSame(0, $this->connection->table('commerce_orders')->count());
        $stock = $this->connection->table('commerce_stock')->where('variant_uuid', '=', $variantUuid)->first();
        self::assertSame(5, (int) ($stock['quantity'] ?? -1), 'no stock was claimed');
    }

    // -----------------------------------------------------------------
    // Net sales per line (net_amount / charged_amount)
    // -----------------------------------------------------------------

    public function testAnInclusiveLineRecordsItsPriceLessDiscountAndContainedTax(): void
    {
        $this->inclusive();
        [$token] = $this->seedCart('SKU-NET-INC', 1200);
        $this->seedDiscount('TAKE200', 'fixed', 200);
        $cart = $this->cart()->byToken($this->context, $token);
        self::assertNotNull($cart);
        $this->cart()->applyDiscount($this->context, $cart, 'TAKE200');

        $order = $this->place($token);

        // 1000 charged after the discount, of which 167 is VAT.
        self::assertSame(['net_amount' => 833, 'charged_amount' => 1000], $this->netSplit((string) $order['uuid']));
    }

    public function testAnExclusiveLineRecordsItsDiscountedPriceAndAddsItsTaxToTheCharge(): void
    {
        [$token] = $this->seedCart('SKU-NET-EXC', 1200);
        $this->seedDiscount('TAKE200', 'fixed', 200);
        $cart = $this->cart()->byToken($this->context, $token);
        self::assertNotNull($cart);
        $this->cart()->applyDiscount($this->context, $cart, 'TAKE200');

        $order = $this->place($token);

        self::assertSame(['net_amount' => 1000, 'charged_amount' => 1200], $this->netSplit((string) $order['uuid']));
    }

    public function testAnAggregateCalculatorsTaxIsSplitBetweenTheLineAndShipping(): void
    {
        $this->inclusive();
        [$token] = $this->seedCart('SKU-NET-AGG', 1200);

        $placed = $this->checkout($this->aggregateInclusiveTax())
            ->placeOrder($this->context, $token, $this->buyer(), $this->addresses(), 'std');

        // 300 of tax over 1200 merchandise and 600 shipping: 200 is the line's.
        self::assertSame(300, (int) $placed['order']['tax_total']);
        self::assertSame(
            ['net_amount' => 1000, 'charged_amount' => 1200],
            $this->netSplit((string) $placed['order']['uuid'])
        );
    }

    public function testADraftLineHasNoSplitUntilItIsFinalized(): void
    {
        $this->inclusive();
        $uuid = $this->deliveryDraft('SKU-NET-DRF', 1200);
        self::assertSame(['net_amount' => null, 'charged_amount' => null], $this->netSplit($uuid));

        $finalized = $this->finalize($uuid);
        self::assertSame(200, $finalized->getStatusCode(), (string) $finalized->getContent());

        self::assertSame(['net_amount' => 1000, 'charged_amount' => 1200], $this->netSplit($uuid));
    }

    // -----------------------------------------------------------------
    // Admin drafts: re-pricing and finalization
    // -----------------------------------------------------------------

    public function testInclusiveDraftRepricesAndFinalizesWithTheModeFrozen(): void
    {
        $this->inclusive();
        $uuid = $this->deliveryDraft('SKU-DRF-INC', 1200);

        $draft = $this->orderRow($uuid);
        self::assertSame(300, (int) $draft['tax_total'], 'advisory totals use the same rule');
        self::assertSame(1800, (int) $draft['grand_total']);
        self::assertTrue((bool) $draft['prices_include_tax']);

        $order = $this->json($this->finalize($uuid))['data'];

        self::assertSame(300, (int) $order['tax_total']);
        self::assertSame(1800, (int) $order['grand_total']);
        self::assertTrue($order['prices_include_tax']);
        self::assertTrue((bool) $this->orderRow($uuid)['prices_include_tax']);
    }

    public function testExclusiveDraftFinalizesAsToday(): void
    {
        $uuid = $this->deliveryDraft('SKU-DRF-EXC', 1200);

        $order = $this->json($this->finalize($uuid))['data'];

        self::assertSame(360, (int) $order['tax_total']);
        self::assertSame(2160, (int) $order['grand_total']);
        self::assertFalse($order['prices_include_tax']);
    }

    public function testADraftIsFrozenWithTheModeInForceAtFinalization(): void
    {
        $uuid = $this->deliveryDraft('SKU-DRF-SWITCH', 1200);
        self::assertFalse((bool) $this->orderRow($uuid)['prices_include_tax']);

        $this->inclusive();
        $order = $this->json($this->finalize($uuid))['data'];

        self::assertSame(1800, (int) $order['grand_total']);
        self::assertTrue($order['prices_include_tax']);
    }

    public function testDraftFinalizationFailsClosedAndTheDraftStaysADraft(): void
    {
        $uuid = $this->deliveryDraft('SKU-DRF-FAIL', 1200);
        $this->inclusive();

        try {
            $this->finalizationService($this->exclusiveOnlyTax())->finalize($this->context, $uuid, self::KEY, 2);
            self::fail('an exclusive-only calculator must not finalize a tax-inclusive order');
        } catch (TaxConfigurationException) {
        }

        $row = $this->orderRow($uuid);
        self::assertNull($row['order_number']);
        self::assertFalse((bool) $row['prices_include_tax']);
    }

    // -----------------------------------------------------------------
    // Projection and diagnostics
    // -----------------------------------------------------------------

    public function testProjectionPublishesABoolean(): void
    {
        $cases = [[1, true], ['1', true], ['t', true], [true, true], [0, false], ['0', false], ['f', false]];
        foreach ($cases as [$raw, $bool]) {
            self::assertSame($bool, OrderProjection::forAdmin(['prices_include_tax' => $raw])['prices_include_tax']);
        }
    }

    public function testDiagnosticsFlagsAnInclusiveStoreWithACalculatorThatCannotExtract(): void
    {
        $this->bind(TaxCalculator::class, $this->exclusiveOnlyTax());
        self::assertSame(
            ['prices_include_tax' => false, 'inclusive_supported' => false, 'status' => 'ok'],
            DiagnosticsReport::build($this->context)['tax']
        );

        $this->inclusive();
        self::assertSame('misconfigured', DiagnosticsReport::build($this->context)['tax']['status']);

        $this->bind(TaxCalculator::class, $this->taxCalculator());
        self::assertSame(
            ['prices_include_tax' => true, 'inclusive_supported' => true, 'status' => 'ok'],
            DiagnosticsReport::build($this->context)['tax']
        );
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function inclusive(): void
    {
        $this->context->mergeConfigDefaults('commerce', ['tax' => ['prices_include_tax' => true]]);
    }

    private function taxCalculator(): TaxCalculator
    {
        return new DelegatingTaxCalculator(
            new DbTaxCalculator(new TaxRateRepository(), new SentinelTenantResolver()),
            new FlatRateTaxCalculator()
        );
    }

    /** A third-party calculator that only adds tax: no InclusiveTaxCalculator. */
    private function exclusiveOnlyTax(): TaxCalculator
    {
        return new class implements TaxCalculator {
            public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
            {
                return new TaxQuote(intdiv($taxableAmount * 2000 + 5000, 10000));
            }
        };
    }

    /** An inclusive calculator that only returns one figure for the whole order (no breakdown). */
    private function aggregateInclusiveTax(): TaxCalculator
    {
        return new class implements TaxCalculator, InclusiveTaxCalculator {
            public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
            {
                return new TaxQuote(intdiv($taxableAmount * 2000 + 5000, 10000));
            }

            public function quoteInclusive(ApplicationContext $context, int $grossAmount, array $shippingAddress): TaxQuote
            {
                return new TaxQuote(intdiv($grossAmount * 2000 + 6000, 12000));
            }

            public function quoteDetailedInclusive(
                ApplicationContext $context,
                array $taxableLines,
                int $shippingAmount,
                array $shippingAddress
            ): TaxQuote {
                throw new \LogicException('Not a line calculator.');
            }
        };
    }

    /** @return array{net_amount:int|null, charged_amount:int|null} the order's only line */
    private function netSplit(string $orderUuid): array
    {
        $lines = $this->connection->table('commerce_order_lines')->where('order_uuid', '=', $orderUuid)->get();
        self::assertCount(1, $lines);
        $line = $lines[0];

        return [
            'net_amount' => $line['net_amount'] === null ? null : (int) $line['net_amount'],
            'charged_amount' => $line['charged_amount'] === null ? null : (int) $line['charged_amount'],
        ];
    }

    private function shipping(): ShippingRateProvider
    {
        return new class implements ShippingRateProvider {
            public function quote(ApplicationContext $context, array $lines, array $shippingAddress): array
            {
                return [new ShippingQuote('std', 'Standard', 600)];
            }
        };
    }

    private function checkout(?TaxCalculator $tax = null): CheckoutService
    {
        return new CheckoutService(
            $this->cart(),
            new DiscountRepository(),
            new DiscountService(new DiscountRepository(), new SentinelTenantResolver()),
            new StockRepository(),
            new PricingEngine(),
            $this->shipping(),
            $tax ?? $this->taxCalculator(),
            new OrderNumberGenerator(),
            new OrderRepository(),
            new DownloadRepository(),
            new ManualPaymentCollector(),
            new SentinelTenantResolver()
        );
    }

    /** @return array<string,mixed> the placed order */
    private function place(string $token): array
    {
        $placed = $this->checkout()->placeOrder($this->context, $token, $this->buyer(), $this->addresses(), 'std');

        return $placed['order'];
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

    private function draftService(): DraftOrderService
    {
        $tenants = new SentinelTenantResolver();
        $discounts = new DiscountRepository();

        return new DraftOrderService(
            new OrderRepository(),
            $this->resolver(),
            new PricingEngine(),
            $this->shipping(),
            $this->taxCalculator(),
            $discounts,
            new DiscountService($discounts, $tenants),
            new DraftCleanupService(new OrderRepository(), $tenants),
            $tenants,
            new MarketplaceMode()
        );
    }

    private function finalizationService(?TaxCalculator $tax = null): DraftFinalizationService
    {
        $tenants = new SentinelTenantResolver();
        $discounts = new DiscountRepository();

        return new DraftFinalizationService(
            new OrderRepository(),
            new DraftAttemptRepository(),
            $this->resolver(),
            new PricingEngine(),
            $this->shipping(),
            $tax ?? $this->taxCalculator(),
            $discounts,
            new DiscountService($discounts, $tenants),
            new StockRepository(),
            new OrderNumberGenerator(),
            $tenants,
            new MarketplaceMode()
        );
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

    private function controller(): AdminOrderDraftController
    {
        return new AdminOrderDraftController($this->context, $this->draftService(), $this->finalizationService());
    }

    /** A delivery draft with one line, a GB address and the std method: revision 2. */
    private function deliveryDraft(string $sku, int $price): string
    {
        $variantUuid = $this->seedProduct($sku, $price);

        $created = $this->controller()->store($this->request(['fulfillment_mode' => 'delivery']));
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $uuid = (string) $this->json($created)['data']['uuid'];

        $line = $this->controller()->storeLine(
            $this->request(['variant_uuid' => $variantUuid, 'quantity' => 1]),
            $uuid
        );
        self::assertSame(201, $line->getStatusCode(), (string) $line->getContent());

        $updated = $this->controller()->update($this->request([
            'addresses' => ['shipping' => ['country' => 'GB', 'line1' => '1 High St']],
            'shipping_method' => 'std',
        ]), $uuid);
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getContent());

        return $uuid;
    }

    private function finalize(string $uuid): HttpResponse
    {
        $response = $this->controller()->finalize(
            Request::create(
                '/commerce/admin/orders/drafts/' . $uuid . '/finalize',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X_IDEMPOTENCY_KEY' => self::KEY],
                json_encode(['expected_revision' => 2], JSON_THROW_ON_ERROR)
            ),
            $uuid
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $response;
    }

    /** @param array<string,mixed> $body */
    private function request(array $body): Request
    {
        return Request::create(
            '/commerce/admin/orders/drafts',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }

    private function seedProduct(string $sku, int $price): string
    {
        $catalog = new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new StockRepository()
        );
        $product = $catalog->createProduct($this->context, [
            'slug' => strtolower($sku),
            'name' => $sku,
            'type' => 'physical',
            'status' => 'active',
            'variants' => [[
                'sku' => $sku,
                'option_values' => [],
                'price' => $price,
                'currency' => 'USD',
            ]],
        ]);
        $variantUuid = (string) $product['variants'][0]['uuid'];
        (new StockRepository())->increment($this->context, '', $variantUuid, 5);

        return $variantUuid;
    }

    /** @return array{0: string, 1: string} token, variant_uuid */
    private function seedCart(string $sku, int $price): array
    {
        $variantUuid = $this->seedProduct($sku, $price);
        ['cart' => $cart, 'token' => $token] = $this->cart()->create($this->context);
        $this->cart()->addLine($this->context, $cart, $variantUuid, 1);

        return [$token, $variantUuid];
    }

    private function seedDiscount(string $code, string $type, int $value): void
    {
        $this->connection->table('commerce_discounts')->insert([
            'uuid' => 'disc' . substr(md5($code), 0, 8),
            'tenant_uuid' => '',
            'code' => $code,
            'type' => $type,
            'value' => $value,
            'usage_limit' => null,
            'once_per_buyer' => 0,
            'usage_count' => 0,
            'status' => 'active',
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function insertRate(array $overrides): void
    {
        $this->connection->table('commerce_tax_rates')->insert(array_merge([
            'uuid' => 'rate' . substr(md5((string) random_int(0, PHP_INT_MAX)), 0, 8),
            'tenant_uuid' => '',
            'country' => 'GB',
            'state' => null,
            'postcode_pattern' => null,
            'rate_bps' => 0,
            'label' => 'Tax',
            'priority' => 0,
            'shipping_taxable' => false,
            'class' => 'standard',
        ], $overrides));
    }

    /** @return array{email: string, user_uuid: null} */
    private function buyer(): array
    {
        return ['email' => 'buyer@example.com', 'user_uuid' => null];
    }

    /** @return array{shipping: array{country: string}, billing: array{country: string}} */
    private function addresses(): array
    {
        return ['shipping' => ['country' => 'GB'], 'billing' => ['country' => 'GB']];
    }

    /** @return array<string,mixed> */
    private function orderRow(string $uuid): array
    {
        $row = $this->connection->table('commerce_orders')->where('uuid', '=', $uuid)->first();
        self::assertIsArray($row);

        return $row;
    }

    /** @return array<string,mixed> */
    private function json(HttpResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
