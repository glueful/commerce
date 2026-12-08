<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Reports;

use Glueful\Extensions\Commerce\Reports\ProductSalesReportRepository;
use Glueful\Extensions\Commerce\Reports\ReportWindow;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;

/**
 * Products report net sales and gross margin. `net_sales_minor` sums the order lines'
 * `net_amount` (price less discounts, excluding tax); `net_refunded_minor` scales each refund
 * line by its order line's `net_amount / charged_amount`, rounded half up and capped at the
 * line's net; `gross_margin_minor = net_sales - net_refunded - cost`. A line with no recorded
 * split falls back to its line total and the refund amount as entered, and withholds the margin.
 *
 * Runs on SQLite by default; with `COMMERCE_TEST_DB_DRIVER=pgsql` or `mysql` against that engine,
 * which is what proves the integer-only rounding is portable.
 */
final class ProductSalesNetReportTest extends CommerceTestCase
{
    private const TENANT = 'netrpt000001';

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

    public function testDiscountsAndTaxAreOutOfNetSalesAndMargin(): void
    {
        // Exclusive: 3 × 1000, 600 discount, 240 tax on top.
        $this->seedOrder('nro00000001', '2026-06-05 09:00:00');
        $this->seedOrderLine('nrl00000001', 'nro00000001', 'nrvarA00001', 3, 3000, 400, 2400, 2640);
        // Inclusive: 2 × 1000 containing 300 tax.
        $this->seedOrder('nro00000002', '2026-06-06 09:00:00');
        $this->seedOrderLine('nrl00000002', 'nro00000002', 'nrvarB00001', 2, 2000, 500, 1700, 2000);

        $items = $this->items('2026-06-01', '2026-06-30');

        $this->assertItem($items['nrvarA00001'], [
            'revenue_minor' => 3000,
            'net_sales_minor' => 2400,
            'net_refunded_minor' => 0,
            'cost_minor' => 1200,
            'gross_margin_minor' => 1200,
        ]);
        $this->assertItem($items['nrvarB00001'], [
            'revenue_minor' => 2000,
            'net_sales_minor' => 1700,
            'cost_minor' => 1000,
            'gross_margin_minor' => 700,
        ]);
    }

    public function testAPartialRefundTakesOutOnlyItsNetPart(): void
    {
        $this->seedOrder('nro00000003', '2026-06-05 09:00:00');
        $this->seedOrderLine('nrl00000003', 'nro00000003', 'nrvarA00001', 3, 3000, 400, 2400, 2640);
        // Half of what was charged, one unit back: 1320 × 2400 / 2640 = 1200 net.
        $this->seedRefund('nrr00000003', 'nro00000003', 1320, '2026-06-10 09:00:00');
        $this->seedRefundLine('nrr00000003', 'nrl00000003', 1, 1320);

        $this->assertItem($this->onlyItem('2026-06-01', '2026-06-30'), [
            'attributed_refunded_minor' => 1320,
            'net_sales_minor' => 2400,
            'net_refunded_minor' => 1200,
            'cost_minor' => 800,
            'gross_margin_minor' => 400,
        ]);
    }

    public function testTheNetPartRoundsHalfUp(): void
    {
        // Two lines, each 8 charged of which 6 is net.
        $this->seedOrder('nro00000004', '2026-06-05 09:00:00');
        $this->seedOrderLine('nrl00000004', 'nro00000004', 'nrvarA00001', 1, 8, 1, 6, 8);
        $this->seedOrderLine('nrl00000005', 'nro00000004', 'nrvarB00001', 1, 8, 1, 6, 8);
        // 1 × 6 / 8 = 0.75 -> 1, and 2 × 6 / 8 = 1.5 -> 2 (the exact half rounds up).
        $this->seedRefund('nrr00000004', 'nro00000004', 3, '2026-06-10 09:00:00');
        $this->seedRefundLine('nrr00000004', 'nrl00000004', 0, 1);
        $this->seedRefundLine('nrr00000004', 'nrl00000005', 0, 2);

        $items = $this->items('2026-06-01', '2026-06-30');

        self::assertSame(1, $items['nrvarA00001']['net_refunded_minor']);
        self::assertSame(2, $items['nrvarB00001']['net_refunded_minor']);
    }

    public function testARefundLineClaimingMoreThanTheChargeIsCappedAtTheLinesNet(): void
    {
        $this->seedOrder('nro00000006', '2026-06-05 09:00:00');
        $this->seedOrderLine('nrl00000006', 'nro00000006', 'nrvarA00001', 3, 3000, 400, 2400, 2640);
        // The operator put shipping on the line: 3000 refunded against 2640 charged.
        $this->seedRefund('nrr00000006', 'nro00000006', 3000, '2026-06-10 09:00:00');
        $this->seedRefundLine('nrr00000006', 'nrl00000006', 3, 3000);

        $this->assertItem($this->onlyItem('2026-06-01', '2026-06-30'), [
            'net_sales_minor' => 2400,
            'net_refunded_minor' => 2400,
            'cost_minor' => 0,
            'gross_margin_minor' => 0,
        ]);
    }

    public function testALineWithNoRecordedSplitFallsBackToItsGrossFigures(): void
    {
        $this->seedOrder('nro00000007', '2026-06-05 09:00:00');
        $this->seedOrderLine('nrl00000007', 'nro00000007', 'nrvarA00001', 2, 2000, 300);
        $this->seedRefund('nrr00000007', 'nro00000007', 500, '2026-06-10 09:00:00');
        $this->seedRefundLine('nrr00000007', 'nrl00000007', 0, 500);

        // The gross fallback is flagged, and the margin is withheld rather than
        // computed from it.
        $this->assertItem($this->onlyItem('2026-06-01', '2026-06-30'), [
            'net_sales_minor' => 2000,
            'net_refunded_minor' => 500,
            'cost_minor' => 600,
            'sold_quantity_without_net' => 2,
            'refund_lines_without_net' => 1,
            'gross_margin_minor' => null,
        ]);
    }

    public function testNetSalesIsASortKey(): void
    {
        $this->seedOrder('nro00000008', '2026-06-05 09:00:00');
        // A grosses more, B nets more.
        $this->seedOrderLine('nrl00000008', 'nro00000008', 'nrvarA00001', 1, 5000, null, 1000, 5000);
        $this->seedOrderLine('nrl00000009', 'nro00000008', 'nrvarB00001', 1, 3000, null, 3000, 3000);

        $sorted = fn (string $sort): array => array_column(
            (new ProductSalesReportRepository())->paginate(
                $this->context,
                self::TENANT,
                ReportWindow::fromDates('2026-06-01', '2026-06-30', 'day'),
                $sort,
                1,
                10
            )['items'],
            'variant_uuid'
        );

        self::assertSame(['nrvarA00001', 'nrvarB00001'], $sorted('revenue'));
        self::assertSame(['nrvarB00001', 'nrvarA00001'], $sorted('net_sales'));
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
