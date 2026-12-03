<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Events\EventDispatcher;
use Glueful\Events\EventService;
use Glueful\Events\ListenerProvider;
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
use Glueful\Extensions\Commerce\Invoices\ConfigSellerIdentityProvider;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Orders\CheckoutService;
use Glueful\Extensions\Commerce\Orders\ExpiryService;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Orders\OrderPaymentService;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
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
use Glueful\Extensions\Commerce\Tests\Support\QueryLoggingPdoStatement;
use Symfony\Component\HttpFoundation\Request;

/**
 * Movement cost snapshot (design spec §5.3): `commerce_stock_movements.unit_cost` is written
 * once by the single movement writer. Order, release and refund-restock movements carry their
 * order line's `unit_cost` snapshot (so a later cost edit cannot make the two disagree); a
 * transfer resolves each variant's cost once and both rows of the pair carry it; unknown cost
 * is NULL, never 0. System movements write no note.
 */
final class MovementCostTest extends CommerceTestCase
{
    private const TENANT = '';

    protected function setUp(): void
    {
        parent::setUp();

        $listeners = new ListenerProvider();
        $this->bind(EventService::class, new EventService(new EventDispatcher($listeners), $listeners));
    }

    public function testOrderMovementCarriesTheLineSnapshot(): void
    {
        $variant = $this->seedVariant('MC-ORDER', 1000, 300);
        $orderUuid = $this->placeOrder([[$variant, 2]]);

        // A cost edit after checkout changes neither the line nor the movement.
        $this->catalog()->updateVariant($this->context, $variant, ['cost_price' => 900]);

        $movement = $this->movement($orderUuid, 'order', $variant);
        self::assertSame(300, $movement['unit_cost']);
        self::assertSame($this->lineCost($orderUuid, $variant), $movement['unit_cost']);
    }

    public function testReleaseAndRefundRestockCarryTheLineSnapshot(): void
    {
        // Release by expiry: the variant cost moved after checkout; the movement keeps the line's.
        $expiring = $this->seedVariant('MC-EXPIRE', 1000, 210);
        $expiredOrder = $this->placeOrder([[$expiring, 1]]);
        $this->catalog()->updateVariant($this->context, $expiring, ['cost_price' => 999]);
        $this->connection->table('commerce_orders')
            ->where('uuid', '=', $expiredOrder)
            ->update(['placed_at' => gmdate('Y-m-d H:i:s', time() - 7200)]);
        $expired = (new ExpiryService(new OrderRepository(), new StockRepository(), new SentinelTenantResolver()))
            ->expireStale($this->context);
        self::assertSame(1, $expired);
        self::assertSame(210, $this->movement($expiredOrder, 'release', $expiring)['unit_cost']);

        // Release by admin cancel.
        $canceling = $this->seedVariant('MC-CANCEL', 1000, 220);
        $canceledOrder = $this->placeOrder([[$canceling, 1]]);
        $this->catalog()->updateVariant($this->context, $canceling, ['cost_price' => 999]);
        $response = $this->adminOrders()->cancel(
            Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}'),
            $canceledOrder
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(220, $this->movement($canceledOrder, 'release', $canceling)['unit_cost']);

        // Refund restock.
        $refunding = $this->seedVariant('MC-REFUND', 1000, 230);
        $paidOrder = $this->placeOrder([[$refunding, 2]]);
        (new OrderPaymentService(new OrderRepository()))->markPaid($this->context, self::TENANT, $paidOrder);
        $this->catalog()->updateVariant($this->context, $refunding, ['cost_price' => 999]);
        $line = $this->line($paidOrder, $refunding);
        $refund = $this->refunds()->issue($this->context, $paidOrder, new RefundInput(null, 'full', [[
            'order_line_uuid' => (string) $line['uuid'],
            'quantity' => 2,
            'amount' => (int) $line['line_total'],
        ]], true), 'mc-refund-1');
        self::assertSame(230, $this->movement((string) $refund['uuid'], 'refund_restock', $refunding)['unit_cost']);
    }

    public function testTransferPairCarriesOneSnapshotPerVariant(): void
    {
        $a = $this->seedVariant('MC-TA', 1000, 410);
        $b = $this->seedVariant('MC-TB', 1000, null);
        $repository = new StockLocationRepository();
        $resolver = new StockLocationResolver($repository);
        $locations = new StockLocationService($repository, $resolver, new SentinelTenantResolver());
        $main = $resolver->defaultFor($this->context, self::TENANT);
        $wh1 = (string) $locations->create($this->context, ['name' => 'WH1', 'code' => 'WH1'])['uuid'];
        $inventory = new InventoryService(
            new StockRepository(null, $resolver),
            new SentinelTenantResolver(),
            locations: $resolver,
            transfers: new StockTransferRepository(),
        );

        $this->connection->getPDO()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [QueryLoggingPdoStatement::class]);
        QueryLoggingPdoStatement::$queries = [];

        // A repeated variant line is summed into one pair and one value.
        $result = $inventory->transfer($this->context, $main, $wh1, [
            ['variant_uuid' => $a, 'quantity' => 2],
            ['variant_uuid' => $b, 'quantity' => 1],
            ['variant_uuid' => $a, 'quantity' => 3],
        ], 'mc-transfer-1');

        $variantReads = array_values(array_filter(
            QueryLoggingPdoStatement::$queries,
            static fn (string $sql): bool => str_contains($sql, 'commerce_variants')
        ));
        self::assertCount(1, $variantReads, 'one cost read covers every variant of the transfer');

        $rows = $this->connection->table('commerce_stock_movements')
            ->where('reference_uuid', '=', (string) $result['transfer']['uuid'])
            ->get();
        self::assertCount(4, $rows);
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row['variant_uuid'] . ':' . $row['reason']] = $this->normaliseCost($row['unit_cost']);
        }
        self::assertSame(410, $byKey[$a . ':transfer_out']);
        self::assertSame(410, $byKey[$a . ':transfer_in']);
        self::assertNull($byKey[$b . ':transfer_out']);
        self::assertNull($byKey[$b . ':transfer_in']);
    }

    public function testUnknownCostWritesNullNeverZero(): void
    {
        // A line without a snapshot: the movement stays NULL even once the variant gains a cost.
        $variant = $this->seedVariant('MC-NULL', 1000, null);
        $orderUuid = $this->placeOrder([[$variant, 1]]);
        $this->catalog()->updateVariant($this->context, $variant, ['cost_price' => 500]);
        $this->connection->table('commerce_orders')
            ->where('uuid', '=', $orderUuid)
            ->update(['placed_at' => gmdate('Y-m-d H:i:s', time() - 7200)]);
        (new ExpiryService(new OrderRepository(), new StockRepository(), new SentinelTenantResolver()))
            ->expireStale($this->context);

        $order = $this->movement($orderUuid, 'order', $variant);
        self::assertArrayHasKey('unit_cost', $order);
        self::assertNull($order['unit_cost']);
        self::assertNull($this->movement($orderUuid, 'release', $variant)['unit_cost']);

        // A manual adjustment on a variant without a cost.
        $bare = $this->seedVariant('MC-BARE', 1000, null);
        $this->inventory()->adjust($this->context, $bare, 3, 'adjustment', 'mc-adjust-ref');
        self::assertNull($this->movement('mc-adjust-ref', 'adjustment', $bare)['unit_cost']);

        // A recorded zero cost stays 0.
        $free = $this->seedVariant('MC-FREE', 1000, 0);
        $this->inventory()->adjust($this->context, $free, 1, 'adjustment', 'mc-adjust-free');
        self::assertSame(0, $this->movement('mc-adjust-free', 'adjustment', $free)['unit_cost']);
    }

    public function testSystemMovementsWriteNoNote(): void
    {
        $variant = $this->seedVariant('MC-NOTE', 1000, 120);
        $orderUuid = $this->placeOrder([[$variant, 1]]);
        $this->connection->table('commerce_orders')
            ->where('uuid', '=', $orderUuid)
            ->update(['placed_at' => gmdate('Y-m-d H:i:s', time() - 7200)]);
        (new ExpiryService(new OrderRepository(), new StockRepository(), new SentinelTenantResolver()))
            ->expireStale($this->context);

        $rows = $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', $variant)
            ->get();
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertArrayHasKey('note', $row);
            self::assertNull($row['note'], (string) $row['reason'] . ' movement writes no note');
            self::assertSame(120, $this->normaliseCost($row['unit_cost']));
        }
    }

    public function testASystemMovementWithoutAnExplicitCostIsRefused(): void
    {
        $variant = $this->seedVariant('MC-GUARD', 1000, 120);

        foreach (['order', 'release', 'refund_restock', 'transfer_in', 'transfer_out'] as $reason) {
            try {
                (new StockRepository())->recordMovement($this->context, self::TENANT, $variant, 1, $reason);
                self::fail("a '{$reason}' movement without a cost snapshot must be refused");
            } catch (\LogicException $e) {
                self::assertStringContainsString($reason, $e->getMessage());
            }
        }

        self::assertSame(
            0,
            $this->connection->table('commerce_stock_movements')->where('variant_uuid', '=', $variant)->count()
        );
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

    private function inventory(): InventoryService
    {
        $resolver = new StockLocationResolver(new StockLocationRepository());

        return new InventoryService(
            new StockRepository(null, $resolver),
            new SentinelTenantResolver(),
            locations: $resolver
        );
    }

    private function seedVariant(string $sku, int $price, ?int $cost): string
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

        return $variantUuid;
    }

    /** @param list<array{0:string,1:int}> $lines */
    private function placeOrder(array $lines): string
    {
        $cart = $this->cart();
        ['cart' => $row, 'token' => $token] = $cart->create($this->context);
        foreach ($lines as [$variantUuid, $quantity]) {
            $row = $cart->addLine($this->context, $row, $variantUuid, $quantity);
        }

        $placed = $this->checkout()->placeOrder(
            $this->context,
            $token,
            ['email' => 'buyer@example.com', 'user_uuid' => null],
            ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
            'std'
        );

        return (string) $placed['order']['uuid'];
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

    private function checkout(): CheckoutService
    {
        return new CheckoutService(
            $this->cart(),
            new DiscountRepository(),
            new DiscountService(new DiscountRepository(), new SentinelTenantResolver()),
            new StockRepository(),
            new PricingEngine(),
            new class implements ShippingRateProvider {
                public function quote(ApplicationContext $context, array $lines, array $shippingAddress): array
                {
                    return [new ShippingQuote('std', 'Standard', 500)];
                }
            },
            new class implements TaxCalculator {
                public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
                {
                    return new TaxQuote(0);
                }
            },
            new OrderNumberGenerator(),
            new OrderRepository(),
            new DownloadRepository(),
            new ManualPaymentCollector(),
            new SentinelTenantResolver()
        );
    }

    private function adminOrders(): AdminOrderController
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

    private function refunds(): RefundService
    {
        return new RefundService(
            new OrderRepository(),
            new RefundRepository(),
            new StockRepository(),
            new SentinelTenantResolver()
        );
    }

    /** @return array<string,mixed> */
    private function line(string $orderUuid, string $variantUuid): array
    {
        $line = $this->connection->table('commerce_order_lines')
            ->where('order_uuid', '=', $orderUuid)
            ->where('variant_uuid', '=', $variantUuid)
            ->first();
        self::assertNotNull($line);

        return $line;
    }

    private function lineCost(string $orderUuid, string $variantUuid): ?int
    {
        return $this->normaliseCost($this->line($orderUuid, $variantUuid)['unit_cost'] ?? null);
    }

    /**
     * The one movement for a reference/reason/variant, `unit_cost` normalised to `?int` so the
     * assertions distinguish NULL from 0 on every driver.
     *
     * @return array<string,mixed>
     */
    private function movement(string $reference, string $reason, string $variantUuid): array
    {
        $rows = $this->connection->table('commerce_stock_movements')
            ->where('reference_uuid', '=', $reference)
            ->where('reason', '=', $reason)
            ->where('variant_uuid', '=', $variantUuid)
            ->get();
        self::assertCount(1, $rows, "one {$reason} movement for {$reference}");
        $row = $rows[0];
        $row['unit_cost'] = $this->normaliseCost($row['unit_cost'] ?? null);

        return $row;
    }

    private function normaliseCost(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
