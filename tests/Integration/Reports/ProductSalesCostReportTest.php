<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Reports;

use Glueful\Extensions\Commerce\Reports\ProductSalesReportRepository;
use Glueful\Extensions\Commerce\Reports\ReportWindow;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;

/**
 * Products report cost and gross margin (cost/barcode/write-off design §7,
 * plan Task 11). Cost follows the report's two independent branches: the
 * sales branch sums `unit_cost × quantity` over lines with a known cost, the
 * refund branch reverses `unit_cost × refund quantity` in the refund's own
 * window. Unknown cost (`unit_cost IS NULL`) is counted, never treated as 0:
 * `sold_quantity_without_cost` and `refunded_quantity_without_cost` are
 * reported separately and never netted, and any unknown unit withholds the
 * margin. A row with no known-cost unit at all reports `cost_minor = null`.
 *
 * Runs on SQLite by default. With `COMMERCE_TEST_DB_DRIVER=pgsql` or `mysql`
 * the same cases run against that engine (integer arithmetic only, portable
 * CASE/SUM, `UNION ALL` column types), with per-test tenant cleanup.
 */
final class ProductSalesCostReportTest extends CommerceTestCase
{
    private const TENANT = 'costrpt00001';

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

    public function testFullyCostedSalesGiveCostAndMargin(): void
    {
        $this->seedOrder('cro00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('crl00000001', 'cro00000001', 'crvarA00001', 3, 3000, 400);
        $this->seedOrder('cro00000002', '2026-06-06 09:00:00');
        $this->seedOrderLine('crl00000002', 'cro00000002', 'crvarA00001', 1, 1000, 450);

        $item = $this->onlyItem('2026-06-01', '2026-06-30');

        $this->assertItem($item, [
            'quantity' => 4,
            'revenue_minor' => 4000,
            'attributed_refunded_minor' => 0,
            'attributed_refunded_quantity' => 0,
            'cost_minor' => 1650,
            'sold_quantity_without_cost' => 0,
            'refunded_quantity_without_cost' => 0,
            'gross_margin_minor' => 2350,
        ]);
    }

    public function testAFullRefundInTheSameWindowGivesZeroCostAndZeroMargin(): void
    {
        $this->seedOrder('cro00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('crl00000001', 'cro00000001', 'crvarA00001', 2, 2000, 600);
        $this->seedRefund('crr00000001', 'cro00000001', 2000, '2026-06-07 09:00:00');
        $this->seedRefundLine('crr00000001', 'crl00000001', 2, 2000);

        $item = $this->onlyItem('2026-06-01', '2026-06-30');

        $this->assertItem($item, [
            'quantity' => 2,
            'revenue_minor' => 2000,
            'attributed_refunded_minor' => 2000,
            'attributed_refunded_quantity' => 2,
            'cost_minor' => 0,
            'sold_quantity_without_cost' => 0,
            'refunded_quantity_without_cost' => 0,
            'gross_margin_minor' => 0,
        ]);
    }

    public function testARefundWhoseSaleIsOutsideTheWindowReversesCostInTheRefundWindow(): void
    {
        // Sale in May (2 × 1000, cost 600 each); one unit refunded in June.
        $this->seedOrder('cro00000001', '2026-05-15 09:00:00');
        $this->seedOrderLine('crl00000001', 'cro00000001', 'crvarA00001', 2, 2000, 600);
        $this->seedRefund('crr00000001', 'cro00000001', 1000, '2026-06-10 09:00:00');
        $this->seedRefundLine('crr00000001', 'crl00000001', 1, 1000);

        // Refund window: revenue 0, refunded amount lands here, cost reversed
        // here; margin = refunded cost − refunded amount = 600 − 1000.
        $this->assertItem($this->onlyItem('2026-06-01', '2026-06-30'), [
            'quantity' => 0,
            'revenue_minor' => 0,
            'attributed_refunded_minor' => 1000,
            'attributed_refunded_quantity' => 1,
            'cost_minor' => -600,
            'sold_quantity_without_cost' => 0,
            'refunded_quantity_without_cost' => 0,
            'gross_margin_minor' => -400,
        ]);

        // The sale's own window is unchanged by the later refund.
        $this->assertItem($this->onlyItem('2026-05-01', '2026-05-31'), [
            'quantity' => 2,
            'revenue_minor' => 2000,
            'attributed_refunded_minor' => 0,
            'attributed_refunded_quantity' => 0,
            'cost_minor' => 1200,
            'sold_quantity_without_cost' => 0,
            'refunded_quantity_without_cost' => 0,
            'gross_margin_minor' => 800,
        ]);
    }

    public function testAnUnknownCostRefundAgainstCostedSalesMakesMarginNull(): void
    {
        // In-window sales are fully costed.
        $this->seedOrder('cro00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('crl00000001', 'cro00000001', 'crvarA00001', 2, 2000, 500);

        // A pre-cost (May) line of the same variant, refunded in June.
        $this->seedOrder('cro00000002', '2026-05-05 09:00:00');
        $this->seedOrderLine('crl00000002', 'cro00000002', 'crvarA00001', 1, 1000, null);
        $this->seedRefund('crr00000001', 'cro00000002', 1000, '2026-06-08 09:00:00');
        $this->seedRefundLine('crr00000001', 'crl00000002', 1, 1000);

        $this->assertItem($this->onlyItem('2026-06-01', '2026-06-30'), [
            'quantity' => 2,
            'revenue_minor' => 2000,
            'attributed_refunded_minor' => 1000,
            'attributed_refunded_quantity' => 1,
            'cost_minor' => 1000,
            'sold_quantity_without_cost' => 0,
            'refunded_quantity_without_cost' => 1,
            'gross_margin_minor' => null,
        ]);
    }

    public function testUnknownSaleAndUnknownRefundOfEqualQuantityDoNotCancel(): void
    {
        // Review Focus 9: an unknown-cost sale of 3 and an unknown-cost refund
        // of 3 in one window report 3 and 3 -- never a net 0 -- and no margin.
        $this->seedOrder('cro00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('crl00000001', 'cro00000001', 'crvarA00001', 3, 3000, null);
        $this->seedRefund('crr00000001', 'cro00000001', 3000, '2026-06-06 09:00:00');
        $this->seedRefundLine('crr00000001', 'crl00000001', 3, 3000);

        $this->assertItem($this->onlyItem('2026-06-01', '2026-06-30'), [
            'quantity' => 3,
            'revenue_minor' => 3000,
            'attributed_refunded_minor' => 3000,
            'attributed_refunded_quantity' => 3,
            'cost_minor' => null,
            'sold_quantity_without_cost' => 3,
            'refunded_quantity_without_cost' => 3,
            'gross_margin_minor' => null,
        ]);
    }

    public function testPartiallyCostedSalesReportTheKnownCostAndNullMargin(): void
    {
        $this->seedOrder('cro00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('crl00000001', 'cro00000001', 'crvarA00001', 2, 2000, 300);
        $this->seedOrder('cro00000002', '2026-06-06 09:00:00');
        $this->seedOrderLine('crl00000002', 'cro00000002', 'crvarA00001', 1, 1000, null);

        $this->assertItem($this->onlyItem('2026-06-01', '2026-06-30'), [
            'quantity' => 3,
            'revenue_minor' => 3000,
            'attributed_refunded_minor' => 0,
            'attributed_refunded_quantity' => 0,
            'cost_minor' => 600,
            'sold_quantity_without_cost' => 1,
            'refunded_quantity_without_cost' => 0,
            'gross_margin_minor' => null,
        ]);
    }

    public function testHistoricalLinesWithoutCostAreUnknownNotZero(): void
    {
        // A line written before cost snapshots existed never sets unit_cost.
        $this->seedOrder('cro00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('crl00000001', 'cro00000001', 'crvarH00001', 4, 2000);

        // A costed variant in the same window is unaffected by its neighbour.
        $this->seedOrder('cro00000002', '2026-06-05 10:00:00');
        $this->seedOrderLine('crl00000002', 'cro00000002', 'crvarK00001', 1, 500, 0);

        $items = $this->items('2026-06-01', '2026-06-30');
        self::assertSame(['crvarH00001', 'crvarK00001'], array_keys($items));

        $this->assertItem($items['crvarH00001'], [
            'quantity' => 4,
            'revenue_minor' => 2000,
            'attributed_refunded_minor' => 0,
            'attributed_refunded_quantity' => 0,
            'cost_minor' => null,
            'sold_quantity_without_cost' => 4,
            'refunded_quantity_without_cost' => 0,
            'gross_margin_minor' => null,
        ]);

        // A known cost of zero is a real cost, not "unknown".
        $this->assertItem($items['crvarK00001'], [
            'quantity' => 1,
            'revenue_minor' => 500,
            'attributed_refunded_minor' => 0,
            'attributed_refunded_quantity' => 0,
            'cost_minor' => 0,
            'sold_quantity_without_cost' => 0,
            'refunded_quantity_without_cost' => 0,
            'gross_margin_minor' => 500,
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
    private function onlyItem(string $from, string $to): array
    {
        $items = $this->items($from, $to);
        self::assertCount(1, $items);

        return array_values($items)[0];
    }

    /** @return array<string,array<string,mixed>> keyed by variant_uuid */
    private function items(string $from, string $to): array
    {
        $result = (new ProductSalesReportRepository())->paginate(
            $this->context,
            self::TENANT,
            ReportWindow::fromDates($from, $to, 'day'),
            'revenue',
            1,
            100
        );
        self::assertSame(count($result['items']), $result['total']);

        $byVariant = [];
        foreach ($result['items'] as $item) {
            $byVariant[$item['variant_uuid']] = $item;
        }
        ksort($byVariant);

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

    /**
     * `$unitCost` omitted = a historical line that never set the column.
     *
     * Every line records a net split equal to its line total (no discount, no
     * tax) so the net figures equal the gross ones and only cost decides
     * whether the margin is reported -- a line with no split withholds it.
     */
    private function seedOrderLine(
        string $uuid,
        string $orderUuid,
        string $variantUuid,
        int $quantity,
        int $lineTotal,
        ?int $unitCost = null,
    ): void {
        $row = [
            'uuid' => $uuid,
            'order_uuid' => $orderUuid,
            'variant_uuid' => $variantUuid,
            'product_name' => 'Widget ' . $variantUuid,
            'sku' => 'SKU-' . $variantUuid,
            'option_values' => '{}',
            'unit_price' => intdiv($lineTotal, $quantity),
            'quantity' => $quantity,
            'line_total' => $lineTotal,
            'net_amount' => $lineTotal,
            'charged_amount' => $lineTotal,
        ];
        if (func_num_args() >= 6) {
            $row['unit_cost'] = $unitCost;
        }
        $this->connection->table('commerce_order_lines')->insert($row);
    }

    private function seedRefund(string $uuid, string $orderUuid, int $amount, string $completedAt): void
    {
        $this->connection->table('commerce_refunds')->insert([
            'uuid' => $uuid,
            'tenant_uuid' => self::TENANT,
            'order_uuid' => $orderUuid,
            'idempotency_key' => 'idem-' . $uuid,
            'request_fingerprint' => str_repeat('f', 40),
            'amount' => $amount,
            'currency' => 'USD',
            'method' => 'manual',
            'status' => 'completed',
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
