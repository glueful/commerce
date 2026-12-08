<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Reports;

use Glueful\Extensions\Commerce\Reports\ProductSalesReportRepository;
use Glueful\Extensions\Commerce\Reports\ReportWindow;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;

/**
 * Products report reliability counts. `sold_quantity_without_net` sums units sold in the window
 * on order lines with no recorded net split; `refund_lines_without_net` counts refund lines (any
 * quantity) completed in the window against such lines, wherever the sale fell; and
 * `unattributed_refund_count` counts the distinct completed in-window refunds with no lines at
 * all on orders containing the row's variant. Any of them above 0 withholds `gross_margin_minor`.
 *
 * Runs on SQLite by default; with `COMMERCE_TEST_DB_DRIVER=pgsql` or `mysql` against that engine.
 */
final class ProductSalesReliabilityTest extends CommerceTestCase
{
    private const TENANT = 'relrpt000001';

    private bool $external = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (ServerLane::driver() !== null) {
            $this->external = true;
            $this->connection = ServerLane::migratedConnection();
            $this->context = ServerLane::context($this->connection);
            $this->cleanup();
        }
    }

    protected function tearDown(): void
    {
        if ($this->external) {
            $this->cleanup();
        }
        parent::tearDown();
    }

    public function testACleanRowHasZeroCountsAndAMargin(): void
    {
        $this->seedOrder('rlo00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('rll00000001', 'rlo00000001', 'rlvarA00001', 2, 2000, 300, 1800, 2000);
        $this->seedRefund('rlr00000001', 'rlo00000001', 1000, '2026-06-10 09:00:00');
        $this->seedRefundLine('rlr00000001', 'rll00000001', 1, 1000);

        // 1800 net - 900 net refunded - (600 - 300) cost.
        $this->assertItem($this->onlyItem(), [
            'sold_quantity_without_net' => 0,
            'refund_lines_without_net' => 0,
            'unattributed_refund_count' => 0,
            'gross_margin_minor' => 600,
        ]);
    }

    public function testUnitsSoldWithoutASplitAloneWithholdTheMargin(): void
    {
        $this->seedOrder('rlo00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('rll00000001', 'rlo00000001', 'rlvarA00001', 2, 2000, 300, 2000, 2000);
        $this->seedOrderLine('rll00000002', 'rlo00000001', 'rlvarA00001', 3, 3000, 300);

        $this->assertItem($this->onlyItem(), [
            'cost_minor' => 1500,
            'sold_quantity_without_cost' => 0,
            'sold_quantity_without_net' => 3,
            'refund_lines_without_net' => 0,
            'unattributed_refund_count' => 0,
            'gross_margin_minor' => null,
        ]);
    }

    public function testARefundLineAgainstALineWithoutASplitAloneWithholdsTheMargin(): void
    {
        // In-window sale with a split, costed.
        $this->seedOrder('rlo00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('rll00000001', 'rlo00000001', 'rlvarA00001', 2, 2000, 300, 2000, 2000);
        // A May sale written before the split existed, one unit refunded in June.
        $this->seedOrder('rlo00000002', '2026-05-05 09:00:00');
        $this->seedOrderLine('rll00000002', 'rlo00000002', 'rlvarA00001', 1, 1000, 300);
        $this->seedRefund('rlr00000002', 'rlo00000002', 1000, '2026-06-10 09:00:00');
        $this->seedRefundLine('rlr00000002', 'rll00000002', 1, 1000);

        $this->assertItem($this->onlyItem(), [
            'cost_minor' => 300,
            'sold_quantity_without_cost' => 0,
            'refunded_quantity_without_cost' => 0,
            'sold_quantity_without_net' => 0,
            'refund_lines_without_net' => 1,
            'unattributed_refund_count' => 0,
            'gross_margin_minor' => null,
        ]);
    }

    public function testAMoneyOnlyRefundLineOnAnOldSaleOutsideTheWindowIsCounted(): void
    {
        $this->seedOrder('rlo00000001', '2026-05-05 09:00:00');
        $this->seedOrderLine('rll00000001', 'rlo00000001', 'rlvarA00001', 2, 2000, 300);
        $this->seedRefund('rlr00000001', 'rlo00000001', 250, '2026-06-10 09:00:00');
        $this->seedRefundLine('rlr00000001', 'rll00000001', 0, 250);

        $this->assertItem($this->onlyItem(), [
            'quantity' => 0,
            'attributed_refunded_quantity' => 0,
            'attributed_refunded_minor' => 250,
            'sold_quantity_without_net' => 0,
            'refund_lines_without_net' => 1,
            'unattributed_refund_count' => 0,
            'gross_margin_minor' => null,
        ]);
    }

    public function testAnUnattributedRefundAloneWithholdsTheMarginOfEveryVariantOnItsOrder(): void
    {
        $this->seedOrder('rlo00000001', '2026-06-05 09:00:00');
        // Two lines of A on the one order still count the refund once for A.
        $this->seedOrderLine('rll00000001', 'rlo00000001', 'rlvarA00001', 1, 1000, 300, 1000, 1000);
        $this->seedOrderLine('rll00000002', 'rlo00000001', 'rlvarA00001', 1, 1000, 300, 1000, 1000);
        $this->seedOrderLine('rll00000003', 'rlo00000001', 'rlvarB00001', 1, 500, 100, 500, 500);
        $this->seedRefund('rlr00000001', 'rlo00000001', 400, '2026-06-10 09:00:00');

        // Neither a refund completed outside the window nor one not completed counts.
        $this->seedRefund('rlr00000002', 'rlo00000001', 100, '2026-07-02 09:00:00');
        $this->seedRefund('rlr00000003', 'rlo00000001', 100, '2026-06-11 09:00:00', 'pending');

        $items = $this->items();
        self::assertCount(2, $items);
        foreach (['rlvarA00001', 'rlvarB00001'] as $variant) {
            $this->assertItem($items[$variant], [
                'sold_quantity_without_net' => 0,
                'refund_lines_without_net' => 0,
                'unattributed_refund_count' => 1,
                'gross_margin_minor' => null,
            ]);
        }
    }

    public function testARefundWithLinesIsNotUnattributed(): void
    {
        $this->seedOrder('rlo00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('rll00000001', 'rlo00000001', 'rlvarA00001', 1, 1000, 300, 1000, 1000);
        $this->seedOrderLine('rll00000002', 'rlo00000001', 'rlvarB00001', 1, 500, 100, 500, 500);
        // The refund's line is on A only; B's row is still not touched by it.
        $this->seedRefund('rlr00000001', 'rlo00000001', 200, '2026-06-10 09:00:00');
        $this->seedRefundLine('rlr00000001', 'rll00000001', 0, 200);

        $items = $this->items();
        $this->assertItem($items['rlvarA00001'], [
            'unattributed_refund_count' => 0,
            'gross_margin_minor' => 500,
        ]);
        $this->assertItem($items['rlvarB00001'], [
            'unattributed_refund_count' => 0,
            'gross_margin_minor' => 400,
        ]);
    }

    public function testAllThreeCountsTogether(): void
    {
        // In-window sale without a split.
        $this->seedOrder('rlo00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('rll00000001', 'rlo00000001', 'rlvarA00001', 2, 2000, 300);
        // A May line without a split, refunded twice in June (one money-only line).
        $this->seedOrder('rlo00000002', '2026-05-05 09:00:00');
        $this->seedOrderLine('rll00000002', 'rlo00000002', 'rlvarA00001', 1, 1000, 300);
        $this->seedRefund('rlr00000002', 'rlo00000002', 1000, '2026-06-10 09:00:00');
        $this->seedRefundLine('rlr00000002', 'rll00000002', 1, 1000);
        $this->seedRefund('rlr00000005', 'rlo00000002', 100, '2026-06-13 09:00:00');
        $this->seedRefundLine('rlr00000005', 'rll00000002', 0, 100);
        // Two line-less refunds on the June order.
        $this->seedRefund('rlr00000003', 'rlo00000001', 50, '2026-06-11 09:00:00');
        $this->seedRefund('rlr00000004', 'rlo00000001', 60, '2026-06-12 09:00:00');

        $this->assertItem($this->onlyItem(), [
            'sold_quantity_without_net' => 2,
            'refund_lines_without_net' => 2,
            'unattributed_refund_count' => 2,
            'gross_margin_minor' => null,
        ]);
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    /** @param array<string,int|null> $expected */
    private function assertItem(array $item, array $expected): void
    {
        foreach ($expected as $key => $value) {
            self::assertArrayHasKey($key, $item);
            self::assertSame($value, $item[$key], "item.{$key}");
        }
    }

    /** @return array<string,mixed> */
    private function onlyItem(): array
    {
        $items = $this->items();
        self::assertCount(1, $items);

        return array_values($items)[0];
    }

    /** @return array<string,array<string,mixed>> keyed by variant_uuid, over June 2026 */
    private function items(): array
    {
        $result = (new ProductSalesReportRepository())->paginate(
            $this->context,
            self::TENANT,
            ReportWindow::fromDates('2026-06-01', '2026-06-30', 'day'),
            'revenue',
            1,
            100
        );
        self::assertSame(count($result['items']), $result['total']);

        $byVariant = [];
        foreach ($result['items'] as $item) {
            $byVariant[$item['variant_uuid']] = $item;
        }

        return $byVariant;
    }

    private function seedOrder(string $uuid, string $placedAt): void
    {
        $this->connection->table('commerce_orders')->insert([
            'uuid' => $uuid,
            'tenant_uuid' => self::TENANT,
            'order_number' => 'ORD-' . $uuid,
            'status' => 'paid',
            'email' => 'buyer@example.com',
            'user_uuid' => null,
            'guest_token_hash' => str_repeat('a', 64),
            'currency' => 'USD',
            'subtotal' => 0,
            'grand_total' => 0,
            'placed_at' => $placedAt,
            'created_at' => $placedAt,
        ]);
    }

    /** `$netAmount`/`$chargedAmount` omitted = a line written before the split was recorded. */
    private function seedOrderLine(
        string $uuid,
        string $orderUuid,
        string $variantUuid,
        int $quantity,
        int $lineTotal,
        ?int $unitCost,
        ?int $netAmount = null,
        ?int $chargedAmount = null,
    ): void {
        $this->connection->table('commerce_order_lines')->insert([
            'uuid' => $uuid,
            'order_uuid' => $orderUuid,
            'variant_uuid' => $variantUuid,
            'product_name' => 'Widget ' . $variantUuid,
            'sku' => 'SKU-' . $variantUuid,
            'option_values' => '{}',
            'unit_price' => intdiv($lineTotal, $quantity),
            'quantity' => $quantity,
            'line_total' => $lineTotal,
            'unit_cost' => $unitCost,
            'net_amount' => $netAmount,
            'charged_amount' => $chargedAmount,
        ]);
    }

    private function seedRefund(
        string $uuid,
        string $orderUuid,
        int $amount,
        string $completedAt,
        string $status = 'completed',
    ): void {
        $this->connection->table('commerce_refunds')->insert([
            'uuid' => $uuid,
            'tenant_uuid' => self::TENANT,
            'order_uuid' => $orderUuid,
            'idempotency_key' => 'idem-' . $uuid,
            'request_fingerprint' => str_repeat('f', 40),
            'amount' => $amount,
            'currency' => 'USD',
            'method' => 'manual',
            'status' => $status,
            'completed_at' => $completedAt,
        ]);
    }

    private function seedRefundLine(string $refundUuid, string $orderLineUuid, int $quantity, int $amount): void
    {
        $this->connection->table('commerce_refund_lines')->insert([
            'refund_uuid' => $refundUuid,
            'order_line_uuid' => $orderLineUuid,
            'quantity' => $quantity,
            'amount' => $amount,
        ]);
    }

    private function cleanup(): void
    {
        $orders = $this->connection->table('commerce_orders')->where('tenant_uuid', '=', self::TENANT)->get();
        foreach ($orders as $order) {
            $this->connection->table('commerce_order_lines')->where('order_uuid', '=', (string) $order['uuid'])
                ->delete();
        }
        $refunds = $this->connection->table('commerce_refunds')->where('tenant_uuid', '=', self::TENANT)->get();
        foreach ($refunds as $refund) {
            $this->connection->table('commerce_refund_lines')->where('refund_uuid', '=', (string) $refund['uuid'])
                ->delete();
        }
        $this->connection->table('commerce_refunds')->where('tenant_uuid', '=', self::TENANT)->delete();
        $this->connection->table('commerce_orders')->where('tenant_uuid', '=', self::TENANT)->delete();
    }
}
