<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Orders;

use Glueful\Auth\UserIdentity;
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
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Support\LargestRemainder;
use Glueful\Extensions\Commerce\Tax\DbTaxCalculator;
use Glueful\Extensions\Commerce\Tax\DelegatingTaxCalculator;
use Glueful\Extensions\Commerce\Tax\DiscountAllocation;
use Glueful\Extensions\Commerce\Tax\FlatRateTaxCalculator;
use Glueful\Extensions\Commerce\Tax\InclusiveTax;
use Glueful\Extensions\Commerce\Tax\TaxRateRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The stored per-line money of a placed order adds up to the order's totals (1.19.0 net
 * sales, {@see \Glueful\Extensions\Commerce\Pricing\LineNetAmounts}), over the matrix
 *
 *   path        storefront checkout | admin draft finalized
 *   tax mode    prices exclude tax  | prices include tax
 *   calculator  per line (DbTaxCalculator via the delegator: a TaxBreakdown)
 *               | aggregate (FlatRateTaxCalculator: one figure for merchandise + shipping)
 *
 * every case with three lines at awkward amounts (333 x 3, 1999 x 1, 47 x 7), a 12.5% code,
 * 599 of shipping, a 17.5% rate that taxes shipping, and -- drafts only -- a 10% manual
 * discount on one line and a 123 manual order discount, so every split has a remainder.
 *
 * Invariant 1, the charge: Σ line `charged_amount` + shipping charged == `grand_total`.
 *   `charged_amount` never contains shipping, so "shipping charged" is shipping plus the tax
 *   ON shipping when that tax is added (exclusive), and `shipping_total` alone when it is
 *   already inside the price (inclusive). The shipping tax is not stored: it is `tax_total`
 *   less Σ line tax, where a line's tax is `charged_amount - net_amount` in both modes. That
 *   derived figure is then checked against what the calculator charges shipping on its own
 *   ({@see self::expectedShippingTax()}), so invariant 1 is not a rearrangement of itself.
 *
 * Invariant 2, the discount: Σ per-line discount == the merchandise part of `discount_total`.
 *   No case waives shipping (no free_shipping code; `shipping_total` stays 599), so the whole
 *   `discount_total` is merchandise. The per-line discount comes from:
 *   - drafts: `commerce_order_lines.discount_amount`, written at finalization from
 *     `DiscountPlan::lineDiscounts` (the line's manual discount + its code share + its order
 *     discount share);
 *   - checkout: `discount_amount` is only populated on the marketplace partition path (it
 *     stays 0 on a plain checkout), so the per-line discount is the one LineNetAmounts
 *     subtracted: `unit_price x quantity` less the discounted amount (`charged_amount` when
 *     inclusive, `net_amount` when exclusive), cross-checked against
 *     {@see DiscountAllocation::allocate()} -- the allocation checkout and tax both use.
 *   Drafts check the derived figure against `discount_amount` as well.
 */
final class OrderTotalsInvariantTest extends CommerceTestCase
{
    private const KEY = 'totals-invariant-key-01';
    private const ACTOR = 'operator0001';
    private const RATE_BPS = 1750;
    private const SHIPPING = 599;
    private const CODE = 'TWELVEHALF';
    private const CODE_BPS = 1250;

    /** sku => [unit price, quantity] */
    private const LINES = [
        'INV-A' => [333, 3],
        'INV-B' => [1999, 1],
        'INV-C' => [47, 7],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->insertRate();
        $this->context->mergeConfigDefaults('commerce', ['tax' => ['flat_rate_bps' => self::RATE_BPS]]);
        $this->seedDiscount();

        $listeners = new ListenerProvider();
        $this->bind(EventService::class, new EventService(new EventDispatcher($listeners), $listeners));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function matrix(): iterable
    {
        foreach (['checkout', 'draft'] as $path) {
            foreach ([false => 'exclusive', true => 'inclusive'] as $inclusive => $mode) {
                foreach (['line', 'aggregate'] as $calculator) {
                    yield "{$path} {$mode} {$calculator}" => [$path, (bool) $inclusive, $calculator];
                }
            }
        }
    }

    #[DataProvider('matrix')]
    public function testLineChargesAndDiscountsAddUpToTheOrderTotals(
        string $path,
        bool $inclusive,
        string $calculator
    ): void {
        if ($inclusive) {
            $this->context->mergeConfigDefaults('commerce', ['tax' => ['prices_include_tax' => true]]);
        }
        $tax = $calculator === 'line' ? $this->lineTax() : new FlatRateTaxCalculator();

        $orderUuid = $path === 'checkout' ? $this->placeCheckout($tax) : $this->finalizeDraft($tax);

        $this->assertInvariants($orderUuid, $path, $inclusive, $calculator);
    }

    /**
     * Pinned by hand so the matrix cannot pass vacuously. Subtotal 999 + 1999 + 329 = 3327; the
     * 12.5% code is 416 (415.875), spread by largest remainder as 125 / 250 / 41, leaving
     * 874 / 1749 / 288. At 17.5% each line's own tax is 153 (152.95) / 306 (306.075) / 50 (50.4)
     * and shipping's is 105 (104.825): tax 614, grand total 2911 + 599 + 614 = 4124.
     */
    public function testPinnedExclusivePerLineCheckout(): void
    {
        $orderUuid = $this->placeCheckout($this->lineTax());

        $order = $this->orderRow($orderUuid);
        self::assertSame(3327, (int) $order['subtotal']);
        self::assertSame(416, (int) $order['discount_total']);
        self::assertSame(599, (int) $order['shipping_total']);
        self::assertSame(614, (int) $order['tax_total']);
        self::assertSame(4124, (int) $order['grand_total']);

        self::assertSame([
            'INV-A' => ['net_amount' => 874, 'charged_amount' => 1027],
            'INV-B' => ['net_amount' => 1749, 'charged_amount' => 2055],
            'INV-C' => ['net_amount' => 288, 'charged_amount' => 338],
        ], $this->splitsBySku($orderUuid));

        $this->assertInvariants($orderUuid, 'checkout', false, 'line');
    }

    /**
     * Pinned: the same cart, prices including tax, the aggregate calculator. Grand total
     * 2911 + 599 = 3510 contains round(3510 x 1750 / 11750) = 523 (522.77). Split by largest
     * remainder over 874 / 1749 / 288 / 599: 130.23 / 260.61 / 42.91 / 89.25 -> 130 / 261 / 43
     * / 89, so the lines net 744 / 1488 / 245 and shipping carries 89 of the tax.
     */
    public function testPinnedInclusiveAggregateCheckout(): void
    {
        $this->context->mergeConfigDefaults('commerce', ['tax' => ['prices_include_tax' => true]]);

        $orderUuid = $this->placeCheckout(new FlatRateTaxCalculator());

        $order = $this->orderRow($orderUuid);
        self::assertSame(416, (int) $order['discount_total']);
        self::assertSame(523, (int) $order['tax_total']);
        self::assertSame(3510, (int) $order['grand_total']);
        self::assertSame([
            'INV-A' => ['net_amount' => 744, 'charged_amount' => 874],
            'INV-B' => ['net_amount' => 1488, 'charged_amount' => 1749],
            'INV-C' => ['net_amount' => 245, 'charged_amount' => 288],
        ], $this->splitsBySku($orderUuid));

        $this->assertInvariants($orderUuid, 'checkout', true, 'aggregate');
    }

    // -----------------------------------------------------------------
    // The invariants
    // -----------------------------------------------------------------

    private function assertInvariants(string $orderUuid, string $path, bool $inclusive, string $calculator): void
    {
        $order = $this->orderRow($orderUuid);
        $lines = $this->lineRows($orderUuid);
        self::assertCount(count(self::LINES), $lines);
        self::assertSame((bool) $inclusive, (bool) $order['prices_include_tax']);
        self::assertSame(self::SHIPPING, (int) $order['shipping_total'], 'no case waives shipping');

        $charged = 0;
        $lineTax = 0;
        $lineDiscounts = [];
        $discounted = [];
        foreach ($lines as $line) {
            self::assertNotNull($line['net_amount'], 'a placed line records its net amount');
            self::assertNotNull($line['charged_amount'], 'a placed line records its charged amount');
            $net = (int) $line['net_amount'];
            $lineCharged = (int) $line['charged_amount'];
            $extended = (int) $line['unit_price'] * (int) $line['quantity'];
            $amount = $inclusive ? $lineCharged : $net;

            self::assertGreaterThanOrEqual(0, $lineCharged - $net, 'a line never carries negative tax');
            $charged += $lineCharged;
            $lineTax += $lineCharged - $net;
            $discounted[(string) $line['uuid']] = $amount;
            $lineDiscounts[(string) $line['uuid']] = $extended - $amount;
        }

        // Invariant 1: what the lines and shipping were charged is the grand total.
        $shippingTax = (int) $order['tax_total'] - $lineTax;
        self::assertSame(
            $this->expectedShippingTax($inclusive, $calculator, $discounted, (int) $order['tax_total']),
            $shippingTax,
            'the tax left over for shipping is what the calculator charged shipping'
        );
        $shippingCharged = (int) $order['shipping_total'] + ($inclusive ? 0 : $shippingTax);
        self::assertSame((int) $order['grand_total'], $charged + $shippingCharged, 'Σ charged + shipping');

        // Invariant 2: the per-line discounts are the merchandise discount.
        $merchandiseDiscount = (int) $order['discount_total'];
        self::assertGreaterThan(0, $merchandiseDiscount);
        self::assertSame($merchandiseDiscount, array_sum($lineDiscounts), 'Σ line discount');
        self::assertSame((int) $order['subtotal'] - $merchandiseDiscount, array_sum($discounted));

        if ($path === 'draft') {
            $stored = [];
            foreach ($lines as $line) {
                $stored[(string) $line['uuid']] = (int) $line['discount_amount'];
            }
            self::assertSame($stored, $lineDiscounts, 'the stored discount_amount is what the split subtracted');
        } else {
            $allocated = DiscountAllocation::allocate(
                array_map(static fn (array $line): array => [
                    'line_uuid' => (string) $line['uuid'],
                    'unit_price' => (int) $line['unit_price'],
                    'quantity' => (int) $line['quantity'],
                ], $lines),
                ['type' => 'percentage', 'value' => self::CODE_BPS],
                $merchandiseDiscount
            );
            self::assertEquals($allocated, array_filter($lineDiscounts), 'checkout split = DiscountAllocation');
        }
    }

    /**
     * Shipping's tax, worked out the way each calculator taxes shipping: the per-line calculator
     * taxes it separately (half-up, or extracted when inclusive); an aggregate figure is split by
     * largest remainder over the discounted lines and shipping, as LineNetAmounts documents.
     *
     * @param array<string,int> $discounted line uuid => discounted extended amount
     */
    private function expectedShippingTax(bool $inclusive, string $calculator, array $discounted, int $taxTotal): int
    {
        if ($calculator === 'line') {
            return $inclusive
                ? InclusiveTax::extract(self::SHIPPING, self::RATE_BPS)
                : intdiv(self::SHIPPING * self::RATE_BPS + 5000, 10000);
        }

        return LargestRemainder::distribute($discounted + [':shipping' => self::SHIPPING], $taxTotal)[':shipping'];
    }

    // -----------------------------------------------------------------
    // Placing orders
    // -----------------------------------------------------------------

    private function placeCheckout(TaxCalculator $tax): string
    {
        $cart = $this->cart();
        ['cart' => $row, 'token' => $token] = $cart->create($this->context);
        foreach (self::LINES as $sku => [$price, $quantity]) {
            $cart->addLine($this->context, $row, $this->seedProduct($sku, $price), $quantity);
        }
        $row = $cart->byToken($this->context, $token);
        self::assertNotNull($row);
        $cart->applyDiscount($this->context, $row, self::CODE);

        $placed = $this->checkout($tax)->placeOrder(
            $this->context,
            $token,
            ['email' => 'buyer@example.com', 'user_uuid' => null],
            ['shipping' => ['country' => 'GB'], 'billing' => ['country' => 'GB']],
            'std'
        );

        return (string) $placed['order']['uuid'];
    }

    private function finalizeDraft(TaxCalculator $tax): string
    {
        $controller = $this->controller($tax);
        $created = $controller->store($this->request(['fulfillment_mode' => 'delivery']));
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $uuid = (string) $this->json($created)['data']['uuid'];

        foreach (self::LINES as $sku => [$price, $quantity]) {
            $body = ['variant_uuid' => $this->seedProduct($sku, $price), 'quantity' => $quantity];
            if ($sku === 'INV-B') {
                $body['manual_discount'] = ['type' => 'percentage', 'value' => 1000, 'reason' => 'shelf wear'];
            }
            $line = $controller->storeLine($this->request($body), $uuid);
            self::assertSame(201, $line->getStatusCode(), (string) $line->getContent());
        }

        $this->ok($controller->update($this->request([
            'addresses' => ['shipping' => ['country' => 'GB', 'line1' => '1 High St']],
            'shipping_method' => 'std',
            'discount_code' => self::CODE,
            'manual_discount' => ['type' => 'amount', 'value' => 123, 'reason' => 'loyal customer'],
        ]), $uuid));

        $this->ok($controller->finalize(Request::create(
            '/commerce/admin/orders/drafts/' . $uuid . '/finalize',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_IDEMPOTENCY_KEY' => self::KEY],
            json_encode(['expected_revision' => (int) $this->orderRow($uuid)['draft_revision']], JSON_THROW_ON_ERROR)
        ), $uuid));

        $order = $this->orderRow($uuid);
        self::assertNotNull($order['order_number'], 'the draft was finalized');
        self::assertNotNull($order['manual_discount_type'], 'the order discount survived finalization');

        return $uuid;
    }

    // -----------------------------------------------------------------
    // Services
    // -----------------------------------------------------------------

    private function lineTax(): TaxCalculator
    {
        return new DelegatingTaxCalculator(
            new DbTaxCalculator(new TaxRateRepository(), new SentinelTenantResolver()),
            new FlatRateTaxCalculator()
        );
    }

    private function shipping(): ShippingRateProvider
    {
        return new class implements ShippingRateProvider {
            public function quote(ApplicationContext $context, array $lines, array $shippingAddress): array
            {
                return [new ShippingQuote('std', 'Standard', 599)];
            }
        };
    }

    private function checkout(TaxCalculator $tax): CheckoutService
    {
        return new CheckoutService(
            $this->cart(),
            new DiscountRepository(),
            new DiscountService(new DiscountRepository(), new SentinelTenantResolver()),
            new StockRepository(),
            new PricingEngine(),
            $this->shipping(),
            $tax,
            new OrderNumberGenerator(),
            new OrderRepository(),
            new DownloadRepository(),
            new ManualPaymentCollector(),
            new SentinelTenantResolver()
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

    private function controller(TaxCalculator $tax): AdminOrderDraftController
    {
        $tenants = new SentinelTenantResolver();
        $discounts = new DiscountRepository();
        $resolver = new PurchasableLineResolver(
            new VariantRepository(),
            new ProductRepository(),
            new AddonRepository(),
            new ShippingClassRepository()
        );

        return new AdminOrderDraftController(
            $this->context,
            new DraftOrderService(
                new OrderRepository(),
                $resolver,
                new PricingEngine(),
                $this->shipping(),
                $tax,
                $discounts,
                new DiscountService($discounts, $tenants),
                new DraftCleanupService(new OrderRepository(), $tenants),
                $tenants,
                new MarketplaceMode()
            ),
            new DraftFinalizationService(
                new OrderRepository(),
                new DraftAttemptRepository(),
                $resolver,
                new PricingEngine(),
                $this->shipping(),
                $tax,
                $discounts,
                new DiscountService($discounts, $tenants),
                new StockRepository(),
                new OrderNumberGenerator(),
                $tenants,
                new MarketplaceMode()
            )
        );
    }

    // -----------------------------------------------------------------
    // Fixtures and reads
    // -----------------------------------------------------------------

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
        (new StockRepository())->increment($this->context, '', $variantUuid, 20);

        return $variantUuid;
    }

    private function seedDiscount(): void
    {
        $this->connection->table('commerce_discounts')->insert([
            'uuid' => 'discInvar001',
            'tenant_uuid' => '',
            'code' => self::CODE,
            'type' => 'percentage',
            'value' => self::CODE_BPS,
            'usage_limit' => null,
            'once_per_buyer' => 0,
            'usage_count' => 0,
            'status' => 'active',
        ]);
    }

    private function insertRate(): void
    {
        $this->connection->table('commerce_tax_rates')->insert([
            'uuid' => 'rateInvar001',
            'tenant_uuid' => '',
            'country' => 'GB',
            'state' => null,
            'postcode_pattern' => null,
            'rate_bps' => self::RATE_BPS,
            'label' => 'VAT',
            'priority' => 0,
            'shipping_taxable' => true,
            'class' => 'standard',
        ]);
    }

    /** @param array<string,mixed> $body */
    private function request(array $body): Request
    {
        $request = Request::create(
            '/commerce/admin/orders/drafts',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
        $request->attributes->set('auth.user', new UserIdentity(self::ACTOR));

        return $request;
    }

    private function ok(HttpResponse $response): void
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    /** @return array<string,mixed> */
    private function orderRow(string $uuid): array
    {
        $row = $this->connection->table('commerce_orders')->where('uuid', '=', $uuid)->first();
        self::assertIsArray($row);

        return $row;
    }

    /** @return list<array<string,mixed>> */
    private function lineRows(string $orderUuid): array
    {
        return $this->connection->table('commerce_order_lines')
            ->where('order_uuid', '=', $orderUuid)
            ->orderBy('id', 'ASC')
            ->get();
    }

    /** @return array<string,array{net_amount:int, charged_amount:int}> sku => split */
    private function splitsBySku(string $orderUuid): array
    {
        $splits = [];
        foreach ($this->lineRows($orderUuid) as $line) {
            $splits[(string) $line['sku']] = [
                'net_amount' => (int) $line['net_amount'],
                'charged_amount' => (int) $line['charged_amount'],
            ];
        }
        ksort($splits);

        return $splits;
    }

    /** @return array<string,mixed> */
    private function json(HttpResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
