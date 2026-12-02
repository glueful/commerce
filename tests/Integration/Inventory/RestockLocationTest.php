<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Extensions\Commerce\Http\Admin\AdminOrderController;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Invoices\ConfigSellerIdentityProvider;
use Glueful\Extensions\Commerce\Orders\ExpiryService;
use Glueful\Extensions\Commerce\Orders\OrderPaymentService;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundInput;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundService;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Stock locations spec §7.5 "Restock paths": expiry, admin cancel and refund
 * return stock to the location the order line claimed it from (the line's
 * `stock_location_uuid`), falling back to the tenant default when that location
 * is gone or archived, and record the movement at the ACTUAL destination.
 */
final class RestockLocationTest extends CommerceTestCase
{
    private const VARIANT = 'rstvariant01';
    private const ORDER = 'rstorder0001';

    /** The original default (MAIN), captured before any test moves the default marker. */
    private string $mainLocation;
    private StockLocationResolver $resolver;
    private StockLocationService $locations;
    private StockRepository $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $repository = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($repository);
        $this->locations = new StockLocationService($repository, $this->resolver, new SentinelTenantResolver());
        $this->stock = new StockRepository(null, $this->resolver);
        $this->mainLocation = $this->resolver->defaultFor($this->context, '');
    }

    public function testExpiryReleasesToTheLineLocation(): void
    {
        $wh1 = $this->createLocation('WH1');
        $this->seedStock(4);
        $this->seedOrder('pending_payment', $wh1);

        $expired = (new ExpiryService(new OrderRepository(), new StockRepository(), new SentinelTenantResolver()))
            ->expireStale($this->context, new \DateTimeImmutable('2026-08-11 09:00:00', new \DateTimeZone('UTC')));

        self::assertSame(1, $expired);
        $this->assertRestockedTo($wh1, 2, 'release');
    }

    public function testAdminCancelReleasesToTheLineLocation(): void
    {
        $wh1 = $this->createLocation('WH1');
        $this->seedStock(4);
        $this->seedOrder('pending_payment', $wh1);

        $controller = new AdminOrderController(
            $this->context,
            new OrderRepository(),
            new StockRepository(),
            new OrderPaymentService(new OrderRepository()),
            new SentinelTenantResolver(),
            new RefundRepository(),
            new ConfigSellerIdentityProvider()
        );
        $response = $controller->cancel(
            Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}'),
            self::ORDER
        );

        self::assertSame(200, $response->getStatusCode());
        $this->assertRestockedTo($wh1, 2, 'release');
    }

    public function testRefundRestockReturnsToTheLineLocation(): void
    {
        $wh1 = $this->createLocation('WH1');
        $this->seedStock(4);
        $this->seedOrder('paid', $wh1);

        $this->refund(1);

        $this->assertRestockedTo($wh1, 1, 'refund_restock');
    }

    public function testRestockAfterDefaultChangeStillUsesStampedLocation(): void
    {
        $main = $this->mainLocation;
        $wh1 = $this->createLocation('WH1');
        $this->seedStock(4);
        $this->seedOrder('paid', $main);
        $this->locations->makeDefault($this->context, $wh1);
        self::assertSame($wh1, $this->main());

        $this->refund(1);

        $this->assertRestockedTo($main, 1, 'refund_restock');
        self::assertSame(0, $this->stock->quantity($this->context, '', self::VARIANT, $wh1));
    }

    public function testRestockToArchivedLocationFallsBackToDefaultAndRecordsIt(): void
    {
        $main = $this->mainLocation;
        $wh2 = $this->createLocation('WH2');
        $this->seedStock(4);
        // The order's line is stamped WH2 directly by the fixture; WH2 never held stock,
        // so it is empty and can be archived before the refund restocks that line.
        $this->seedOrder('paid', $wh2);
        $this->locations->archive($this->context, $wh2);

        $this->refund(2);

        self::assertSame(6, $this->stock->quantity($this->context, '', self::VARIANT, $main));
        self::assertSame(0, $this->stock->quantity($this->context, '', self::VARIANT, $wh2));
        self::assertSame(6, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame($main, $this->lastMovement()['location_uuid']);
    }

    public function testRestockWithoutAStampFallsBackToTheDefault(): void
    {
        $this->seedStock(4);
        $this->seedOrder('pending_payment', null);

        (new ExpiryService(new OrderRepository(), new StockRepository(), new SentinelTenantResolver()))
            ->expireStale($this->context, new \DateTimeImmutable('2026-08-11 09:00:00', new \DateTimeZone('UTC')));

        $this->assertRestockedTo($this->mainLocation, 2, 'release');
    }

    /**
     * R4: a restock falling back to the default checks the default is active
     * under its shared lock, like any receipt with no location (R20). Archive
     * refuses the default, so the archived default is simulated by a direct
     * update. Both fallbacks (no stamp, and a stamped location since archived)
     * are refused with "Location is archived." and write nothing.
     */
    public function testRestockFallbackRefusesAnArchivedDefault(): void
    {
        $wh2 = $this->createLocation('WH2');
        $this->seedStock(4);
        $this->locations->archive($this->context, $wh2);
        $this->connection->table('commerce_stock_locations')
            ->where('uuid', '=', $this->mainLocation)
            ->update(['status' => 'archived']);

        foreach ([null, $wh2] as $lineLocation) {
            try {
                $this->stock->restock($this->context, '', self::VARIANT, 2, $lineLocation, 'release', 'ref-r4');
                self::fail('Expected the archived default to be refused.');
            } catch (\Glueful\Validation\ValidationException $e) {
                self::assertSame(['location_uuid' => ['Location is archived.']], $e->errors());
            }
        }

        self::assertSame(4, $this->stock->quantity($this->context, '', self::VARIANT));
        self::assertSame(4, $this->stock->quantity($this->context, '', self::VARIANT, $this->mainLocation));
        self::assertSame(
            0,
            $this->connection->table('commerce_stock_movements')->where('reference_uuid', '=', 'ref-r4')->count()
        );
    }

    // --- assertions -------------------------------------------------------

    /** Seeded stock is 4 at MAIN; a restock of `$qty` lands at `$location` and raises the total. */
    private function assertRestockedTo(string $location, int $qty, string $reason): void
    {
        $expectedAtMain = $location === $this->mainLocation ? 4 + $qty : 4;
        self::assertSame(
            $expectedAtMain,
            $this->stock->quantity($this->context, '', self::VARIANT, $this->mainLocation)
        );
        if ($location !== $this->mainLocation) {
            self::assertSame($qty, $this->stock->quantity($this->context, '', self::VARIANT, $location));
        }
        self::assertSame(4 + $qty, $this->stock->quantity($this->context, '', self::VARIANT), 'the total rises too');
        $movement = $this->lastMovement();
        self::assertSame($reason, $movement['reason']);
        self::assertSame($qty, (int) $movement['delta']);
        self::assertSame($location, $movement['location_uuid']);
    }

    /** @return array<string,mixed> */
    private function lastMovement(): array
    {
        $row = $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', self::VARIANT)
            ->orderBy('id', 'DESC')
            ->first();
        self::assertNotNull($row);

        return $row;
    }

    // --- fixtures ---------------------------------------------------------

    private function refund(int $quantity): void
    {
        $line = $this->connection->table('commerce_order_lines')->where('order_uuid', '=', self::ORDER)->first();
        self::assertNotNull($line);

        (new RefundService(
            new OrderRepository(),
            new RefundRepository(),
            new StockRepository(),
            new SentinelTenantResolver()
        ))->issue(
            $this->context,
            self::ORDER,
            new RefundInput($quantity * 500, 'return', [
                ['order_line_uuid' => (string) $line['uuid'], 'quantity' => $quantity, 'amount' => $quantity * 500],
            ], true),
            'idem-' . $quantity . '-' . substr(md5((string) microtime(true)), 0, 6)
        );
    }

    private function seedStock(int $quantity): void
    {
        $this->stock->ensureRow($this->context, '', self::VARIANT, true);
        $this->stock->increment($this->context, '', self::VARIANT, $quantity);
    }

    private function seedOrder(string $status, ?string $lineLocation): void
    {
        $this->connection->table('commerce_orders')->insert([
            'uuid' => self::ORDER,
            'tenant_uuid' => '',
            'order_number' => 'ORD-RST-1',
            'status' => $status,
            'origin' => 'admin',
            'fulfillment_status' => 'unfulfilled',
            'marketplace_partitioned' => false,
            'email' => 'buyer@example.com',
            'currency' => 'USD',
            'subtotal' => 1000,
            'grand_total' => 1000,
            'placed_at' => '2026-08-11 07:00:00',
        ]);
        $this->connection->table('commerce_order_lines')->insert([
            'uuid' => 'rstline00001',
            'order_uuid' => self::ORDER,
            'variant_uuid' => self::VARIANT,
            'product_name' => 'Blue Mug',
            'sku' => 'MUG-BLUE',
            'unit_price' => 500,
            'quantity' => 2,
            'line_total' => 1000,
            'stock_location_uuid' => $lineLocation,
        ]);
    }

    private function main(): string
    {
        return $this->resolver->defaultFor($this->context, '');
    }

    private function createLocation(string $code): string
    {
        return (string) $this->locations->create($this->context, ['name' => $code, 'code' => $code])['uuid'];
    }
}
