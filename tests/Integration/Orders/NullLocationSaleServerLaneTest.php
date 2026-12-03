<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Orders;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Exceptions\SerializationFailureException;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Extensions\Commerce\Cart\CartRepository;
use Glueful\Extensions\Commerce\Cart\CartService;
use Glueful\Extensions\Commerce\Catalog\AddonRepository;
use Glueful\Extensions\Commerce\Catalog\DownloadRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Orders\CheckoutService;
use Glueful\Extensions\Commerce\Orders\DraftAttemptRepository;
use Glueful\Extensions\Commerce\Orders\DraftFinalizationService;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\PurchasableLineResolver;
use Glueful\Extensions\Commerce\Payments\ManualPaymentCollector;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\ShippingQuote;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\DefaultReadHook;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Commerce\Tests\Support\ServerRaceLane;
use Glueful\Extensions\Commerce\Tests\Support\StockLaneFixtures;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;

/**
 * Ruling R24 (batch A2 review, Important #1), on the server lane (PostgreSQL
 * READ COMMITTED, MySQL 5.7 / 8.0 REPEATABLE READ).
 *
 * Checkout, and finalize of a draft without a stock location, claim at the
 * tenant default they read by a PLAIN read and pass to the claim as an
 * explicit location. For a legacy (unadopted) variant the claim's adoption
 * then reads the default again, with the shared lock. A makeDefault that
 * commits between the two reads (on MySQL: anywhere after the transaction's
 * snapshot) used to put the opening balance at the new default and the
 * claim at the old one, which holds nothing: a spurious out-of-stock
 * (InsufficientStockException at checkout, a 409 line conflict at finalize).
 *
 * Now the claim knows its location is the plain-read default; when adoption's
 * fresh default differs it throws a retryable SerializationFailureException
 * before anything is written, the outermost transaction replays, and the
 * replay reads the new default by both reads and sells from it.
 */
final class NullLocationSaleServerLaneTest extends CommerceTestCase
{
    use ServerRaceLane;
    use StockLaneFixtures;

    private Connection $server;
    private ApplicationContext $serverContext;
    private StockRepository $stock;
    private StockLocationService $locationService;
    private StockLocationResolver $resolver;
    private DefaultReadHook $defaultReads;

    public function testCheckoutOfALegacyVariantReplaysWhenTheDefaultMovesAfterItsPlainRead(): void
    {
        $tenant = 'r1salechk001';
        $this->bootLane($tenant);

        try {
            $variant = $this->seedPurchasable($tenant, 'r1chkprd0001', 'r1chkvar0001');
            $this->seedLegacyStock($tenant, $variant, 5);
            $main = $this->resolver->defaultFor($this->serverContext, $tenant);
            $wh1 = $this->createLocation('WH1');

            $carts = $this->carts($tenant);
            ['cart' => $cart, 'token' => $token] = $carts->create($this->serverContext);
            $carts->addLine($this->serverContext, $cart, $variant, 2);

            $this->defaultReads->afterNextPlainRead(fn () => $this->makeDefaultElsewhere($tenant, $wh1));
            $placed = $this->checkout($tenant)->placeOrder(
                $this->serverContext,
                (string) $token,
                ['email' => 'buyer@example.com', 'user_uuid' => null],
                ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
                'std'
            );

            self::assertSame(
                [$main, $wh1],
                $this->defaultReads->plainReads,
                'the first attempt read the old default, the replay the new one'
            );
            self::assertSame([$wh1 => 3], $this->levelsOf($tenant, $variant), 'sold from the new default');
            self::assertSame(3, $this->stock->quantity($this->serverContext, $tenant, $variant));
            $orderUuid = (string) $placed['order']['uuid'];
            self::assertSame($wh1, $this->lineLocation($orderUuid));
        } finally {
            $this->purgeOrderTenant($tenant);
        }
    }

    public function testFinalizeOfADraftWithoutALocationReplaysWhenTheDefaultMovesAfterItsPlainRead(): void
    {
        $tenant = 'r1salefin001';
        $this->bootLane($tenant);

        try {
            $variant = $this->seedPurchasable($tenant, 'r1finprd0001', 'r1finvar0001');
            $this->seedLegacyStock($tenant, $variant, 5);
            $main = $this->resolver->defaultFor($this->serverContext, $tenant);
            $wh1 = $this->createLocation('WH1');
            $this->seedDraft($tenant, 'r1finord0001', 'r1finlin0001', $variant, 2);

            $this->defaultReads->afterNextPlainRead(fn () => $this->makeDefaultElsewhere($tenant, $wh1));
            $result = $this->finalization($tenant)->finalize(
                $this->serverContext,
                'r1finord0001',
                'r1-finalize-key-0001',
                0
            );

            self::assertSame('pending_payment', (string) $result['order']['status']);
            self::assertSame(
                [$main, $wh1],
                $this->defaultReads->plainReads,
                'the first attempt read the old default, the replay the new one'
            );
            self::assertSame([$wh1 => 3], $this->levelsOf($tenant, $variant), 'sold from the new default');
            self::assertSame(3, $this->stock->quantity($this->serverContext, $tenant, $variant));
            self::assertSame($wh1, $this->lineLocation('r1finord0001'));
        } finally {
            $this->purgeOrderTenant($tenant);
        }
    }

    /**
     * R7 (batch A3 review, Minor 1): the default moves AND another session
     * adopts the variant at the new default, both committed inside this
     * checkout's window. Here they commit just before the claim's adoption
     * locks the total row, i.e. after its plain "has levels?" check said no
     * (an interceptor runs them right before that locking read). Adoption's
     * locking re-check then finds levels and used to return early, leaving the
     * claim at the plain-read default, which holds nothing: a spurious
     * InsufficientStockException. Now levels that appeared between the plain
     * and the locking check make a plain-default claim replay, and the replay
     * sells from the new default.
     */
    public function testCheckoutReplaysWhenAnotherSessionAdoptsAtTheNewDefaultInsideItsWindow(): void
    {
        $tenant = 'r7salechk001';
        $this->bootLane($tenant);

        try {
            $variant = $this->seedPurchasable($tenant, 'r7chkprd0001', 'r7chkvar0001');
            $this->seedLegacyStock($tenant, $variant, 5);
            $main = $this->resolver->defaultFor($this->serverContext, $tenant);
            $wh1 = $this->createLocation('WH1');

            $carts = $this->carts($tenant);
            ['cart' => $cart, 'token' => $token] = $carts->create($this->serverContext);
            $carts->addLine($this->serverContext, $cart, $variant, 2);

            $fired = false;
            QueryExecutor::addQueryInterceptorCallback(
                function (string $sql) use ($tenant, $variant, $wh1, &$fired): void {
                    if ($fired || stripos($sql, 'SELECT quantity, tracked FROM commerce_stock WHERE') === false) {
                        return;
                    }
                    $fired = true;
                    $this->makeDefaultElsewhere($tenant, $wh1);
                    $this->receiveElsewhere($tenant, $variant, 1);
                }
            );
            $this->defaultReads->afterNextPlainRead(static function (): void {
            });
            $placed = $this->checkout($tenant)->placeOrder(
                $this->serverContext,
                (string) $token,
                ['email' => 'buyer@example.com', 'user_uuid' => null],
                ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
                'std'
            );

            self::assertTrue($fired, 'the other session must have adopted inside the window');
            self::assertSame(
                [$main, $wh1],
                $this->defaultReads->plainReads,
                'the first attempt read the old default, the replay the new one'
            );
            self::assertSame([$wh1 => 4], $this->levelsOf($tenant, $variant), 'adopted at wh1 (5 + 1), sold 2 there');
            self::assertSame(4, $this->stock->quantity($this->serverContext, $tenant, $variant));
            self::assertSame($wh1, $this->lineLocation((string) $placed['order']['uuid']));
        } finally {
            QueryExecutor::clearQueryInterceptors();
            $this->purgeOrderTenant($tenant);
        }
    }

    /**
     * R25 (final review 2, Recommendation 2): the other way round. Another session's first
     * sale of the same legacy variant adopts it at the UNCHANGED default inside this
     * checkout's window (an interceptor runs it right before the claim's adoption locks the
     * total row, after the plain "has levels?" check said no). The locking re-check finds
     * levels, reads the default under the shared lock, sees it is still the plain-read
     * default and goes on: no replay (one plain default read), and the claim sells from the
     * level the other session's adoption created.
     */
    public function testCheckoutDoesNotReplayWhenAnotherFirstSaleAdoptsAtTheUnchangedDefault(): void
    {
        $tenant = 'r25salechk01';
        $this->bootLane($tenant);

        try {
            $variant = $this->seedPurchasable($tenant, 'r25chkprd001', 'r25chkvar001');
            $this->seedLegacyStock($tenant, $variant, 5);
            $main = $this->resolver->defaultFor($this->serverContext, $tenant);
            $this->createLocation('WH1');

            $carts = $this->carts($tenant);
            ['cart' => $cart, 'token' => $token] = $carts->create($this->serverContext);
            $carts->addLine($this->serverContext, $cart, $variant, 2);

            $fired = false;
            QueryExecutor::addQueryInterceptorCallback(
                function (string $sql) use ($tenant, $variant, &$fired): void {
                    if ($fired || stripos($sql, 'SELECT quantity, tracked FROM commerce_stock WHERE') === false) {
                        return;
                    }
                    $fired = true;
                    $this->sellElsewhere($tenant, $variant, 1);
                }
            );
            // Records every plain default read from here on (the hook itself does nothing).
            $this->defaultReads->afterNextPlainRead(static function (): void {
            });
            $placed = $this->checkout($tenant)->placeOrder(
                $this->serverContext,
                (string) $token,
                ['email' => 'buyer@example.com', 'user_uuid' => null],
                ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
                'std'
            );

            self::assertTrue($fired, 'the other session must have adopted inside the window');
            self::assertSame([$main], $this->defaultReads->plainReads, 'one attempt: nothing was replayed');
            self::assertSame([$main => 2], $this->levelsOf($tenant, $variant), 'adopted at main (5), sold 1 + 2 there');
            self::assertSame(2, $this->stock->quantity($this->serverContext, $tenant, $variant));
            self::assertSame($main, $this->lineLocation((string) $placed['order']['uuid']));
        } finally {
            QueryExecutor::clearQueryInterceptors();
            $this->purgeOrderTenant($tenant);
        }
    }

    /**
     * The replay terminates: it is bounded by the outermost frame's RetryBudget
     * (the framework default, 3 attempts in all). Here the default moves after
     * EVERY attempt's plain read, so every attempt refuses before writing; the
     * last SerializationFailureException reaches the caller and nothing was
     * written (no level, no order, the total intact, the draft still a draft).
     */
    public function testTheReplayIsBoundedByTheRetryBudgetAndWritesNothing(): void
    {
        $tenant = 'r1salebud001';
        $this->bootLane($tenant);

        try {
            $variant = $this->seedPurchasable($tenant, 'r1budprd0001', 'r1budvar0001');
            $this->seedLegacyStock($tenant, $variant, 5);
            $main = $this->resolver->defaultFor($this->serverContext, $tenant);
            $wh1 = $this->createLocation('WH1');
            $this->seedDraft($tenant, 'r1budord0001', 'r1budlin0001', $variant, 2);

            $this->defaultReads->afterEveryPlainRead(
                fn (string $read) => $this->makeDefaultElsewhere($tenant, $read === $main ? $wh1 : $main)
            );
            try {
                $this->finalization($tenant)->finalize($this->serverContext, 'r1budord0001', 'r1-budget-key-00001', 0);
                self::fail('Expected the retry budget to run out.');
            } catch (SerializationFailureException) {
                // the last attempt's failure, once the budget is spent
            }

            self::assertSame([$main, $wh1, $main], $this->defaultReads->plainReads, 'three attempts, then it stops');
            self::assertSame([], $this->levelsOf($tenant, $variant), 'nothing adopted');
            self::assertSame(5, $this->stock->quantity($this->serverContext, $tenant, $variant));
            $order = $this->server->table('commerce_orders')->where('uuid', '=', 'r1budord0001')->first();
            self::assertIsArray($order);
            self::assertSame('draft', (string) $order['status']);
        } finally {
            $this->purgeOrderTenant($tenant);
        }
    }

    // --- plumbing ------------------------------------------------------------

    private function bootLane(string $tenant): void
    {
        $this->server = ServerLane::migratedConnection();
        $this->serverContext = $this->laneContext($this->server);

        $this->defaultReads = new DefaultReadHook($this->server->getPDO());
        $locations = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($locations);
        $this->locationService = new StockLocationService(
            $locations,
            $this->resolver,
            $this->tenantResolver($tenant)
        );
        $this->stock = new StockRepository(null, $this->resolver);

        $this->purgeOrderTenant($tenant);
    }

    /** Another session makes `$location` the default and commits. */
    private function makeDefaultElsewhere(string $tenant, string $location): void
    {
        $other = new Connection($this->laneConfig());
        $repository = new StockLocationRepository();
        (new StockLocationService($repository, new StockLocationResolver($repository), $this->tenantResolver($tenant)))
            ->makeDefault($this->laneContext($other), $location);
    }

    /** Another session receives `$quantity` at the default (adopting the variant there) and commits. */
    private function receiveElsewhere(string $tenant, string $variant, int $quantity): void
    {
        $other = new Connection($this->laneConfig());
        (new StockRepository(null, new StockLocationResolver(new StockLocationRepository())))
            ->increment($this->laneContext($other), $tenant, $variant, $quantity);
    }

    /** Another session sells `$quantity` at the default (adopting the variant there) and commits. */
    private function sellElsewhere(string $tenant, string $variant, int $quantity): void
    {
        $other = new Connection($this->laneConfig());
        self::assertTrue(
            (new StockRepository(null, new StockLocationResolver(new StockLocationRepository())))
                ->decrement($this->laneContext($other), $tenant, $variant, $quantity)
        );
    }

    private function seedPurchasable(string $tenant, string $product, string $variant): string
    {
        $this->server->table('commerce_products')->insert([
            'uuid' => $product,
            'tenant_uuid' => $tenant,
            'slug' => $product,
            'name' => 'R24 product',
            'type' => 'physical',
            'status' => 'active',
        ]);
        $this->server->table('commerce_variants')->insert([
            'uuid' => $variant,
            'tenant_uuid' => $tenant,
            'product_uuid' => $product,
            'sku' => 'SKU-' . $variant,
            'option_values' => '[]',
            'price' => 1000,
            'currency' => 'USD',
        ]);

        return $variant;
    }

    private function seedDraft(string $tenant, string $order, string $line, string $variant, int $quantity): void
    {
        $this->server->table('commerce_orders')->insert([
            'uuid' => $order,
            'tenant_uuid' => $tenant,
            'order_number' => null,
            'status' => 'draft',
            'email' => null,
            'guest_token_hash' => null,
            'currency' => 'USD',
            'subtotal' => 1000 * $quantity,
            'grand_total' => 1000 * $quantity,
            'origin' => 'admin',
            'fulfillment_mode' => 'in_store',
            'draft_revision' => 0,
        ]);
        $this->server->table('commerce_order_lines')->insert([
            'uuid' => $line,
            'order_uuid' => $order,
            'variant_uuid' => $variant,
            'product_name' => 'R24 product',
            'sku' => 'SKU-' . $variant,
            'option_values' => '[]',
            'unit_price' => 1000,
            'quantity' => $quantity,
            'line_total' => 1000 * $quantity,
        ]);
    }

    private function lineLocation(string $order): ?string
    {
        $row = $this->server->table('commerce_order_lines')->where('order_uuid', '=', $order)->first();
        self::assertIsArray($row);

        return $row['stock_location_uuid'] === null ? null : (string) $row['stock_location_uuid'];
    }

    /** Every row of `$tenant` this test can write (the lane database is shared). */
    private function purgeOrderTenant(string $tenant): void
    {
        $orders = array_map(
            static fn (array $row): string => (string) $row['uuid'],
            $this->server->table('commerce_orders')->select(['uuid'])->where('tenant_uuid', '=', $tenant)->get()
        );
        foreach ($orders as $order) {
            $this->server->table('commerce_order_events')->where('order_uuid', '=', $order)->delete();
            $this->server->table('commerce_order_lines')->where('order_uuid', '=', $order)->delete();
        }
        $carts = array_map(
            static fn (array $row): string => (string) $row['uuid'],
            $this->server->table('commerce_carts')->select(['uuid'])->where('tenant_uuid', '=', $tenant)->get()
        );
        foreach ($carts as $cart) {
            $this->server->table('commerce_cart_lines')->where('cart_uuid', '=', $cart)->delete();
        }
        foreach (
            [
                'commerce_order_draft_attempts',
                'commerce_orders',
                'commerce_carts',
                'commerce_sequences',
                'commerce_variants',
            ] as $table
        ) {
            $this->server->table($table)->where('tenant_uuid', '=', $tenant)->delete();
        }
        // Soft-deletable: delete() would leave the row (and its uuid) behind.
        $this->server->table('commerce_products')->where('tenant_uuid', '=', $tenant)->forceDelete();
        $this->purgeStockTenant($this->server, $tenant);
    }

    private function tenantResolver(string $tenant): CurrentTenantResolver
    {
        return new class ($tenant) implements CurrentTenantResolver {
            public function __construct(private string $tenant)
            {
            }

            public function tenantUuid(ApplicationContext $context): string
            {
                return $this->tenant;
            }
        };
    }

    private function carts(string $tenant): CartService
    {
        return new CartService(
            new CartRepository(),
            new VariantRepository(),
            new ProductRepository(),
            $this->stock,
            new DiscountRepository(),
            new PricingEngine(),
            $this->tenantResolver($tenant)
        );
    }

    private function checkout(string $tenant): CheckoutService
    {
        $tenants = $this->tenantResolver($tenant);

        return new CheckoutService(
            $this->carts($tenant),
            new DiscountRepository(),
            new DiscountService(new DiscountRepository(), $tenants),
            $this->stock,
            new PricingEngine(),
            $this->shipping(),
            $this->tax(),
            new OrderNumberGenerator(),
            new OrderRepository(),
            new DownloadRepository(),
            new ManualPaymentCollector(),
            $tenants,
            locations: $this->resolver,
        );
    }

    private function finalization(string $tenant): DraftFinalizationService
    {
        $tenants = $this->tenantResolver($tenant);
        $discounts = new DiscountRepository();

        return new DraftFinalizationService(
            new OrderRepository(),
            new DraftAttemptRepository(),
            new PurchasableLineResolver(
                new VariantRepository(),
                new ProductRepository(),
                new AddonRepository(),
                new ShippingClassRepository()
            ),
            new PricingEngine(),
            $this->shipping(),
            $this->tax(),
            $discounts,
            new DiscountService($discounts, $tenants),
            $this->stock,
            new OrderNumberGenerator(),
            $tenants,
            new MarketplaceMode(),
            $this->resolver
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
}
