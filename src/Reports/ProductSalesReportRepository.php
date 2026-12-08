<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Reports;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Orders\OrderScope;

/**
 * Products report's raw-SQL ranked-variant aggregate (design spec §4.2, plan
 * Global Constraints "Products" bullet): two INDEPENDENT activity branches --
 * sales and refunds -- each independently grouped by `variant_uuid`, combined
 * with `UNION ALL`, then OUTER-grouped by `variant_uuid` again. The count
 * query counts that same outer grouped result (`COUNT(DISTINCT variant_uuid)`
 * over the union, equivalent to counting the outer GROUP BY's row count).
 *
 * Sales branch: `commerce_order_lines` joined to a private two-branch
 * `report_at` derived table over `commerce_orders` (mirrors
 * {@see SalesReportRepository}'s derived table, but projects `uuid AS
 * order_uuid` instead of the money columns, since this branch only needs the
 * join key and `status`), filtered to the revenue statuses
 * `('paid','fulfilled','refunded')`. This branch is windowed on the ORDER's
 * own report time (`placed_at`, falling back to `created_at` -- never
 * `WHERE COALESCE(...)`, which would defeat the folded indexes). It is
 * grouped by variant with snapshot `MAX(product_name)`/`MAX(sku)`,
 * `SUM(quantity)`, `SUM(line_total) AS revenue_minor`, and ZERO refund
 * columns.
 *
 * Refund branch: `commerce_refund_lines` joined to `commerce_refunds`
 * (`tenant_uuid = ?`, `status = 'completed'`, windowed on `completed_at` --
 * decision 5, independent of the underlying order's own window membership)
 * joined to `commerce_order_lines` through BOTH `order_line_uuid` (which
 * specific line was refunded) AND the refund's own `order_uuid` (the joined
 * order line must belong to the refund's order). Refund lines are optional
 * in the as-built refund contract: an INNER JOIN through
 * `commerce_refund_lines` means a completed refund with NO lines contributes
 * NO rows to this branch, so it is never assignable to a product (design
 * spec §4.2). This branch does not filter on the underlying order's own
 * status -- the refund's own `completed` status is the only gate. It is
 * grouped by variant with ZERO sales columns and `SUM(refund line amount)`/
 * `SUM(refund line quantity)` as `attributed_refunded_minor`/
 * `attributed_refunded_quantity`.
 *
 * This preserves a June-completed refund for a May order as a refund-only
 * variant row in June's report (the sales branch has no June rows for that
 * order, but the refund branch does).
 *
 * Snapshot columns (`product_name`/`sku`) are `MAX()`'d over whichever
 * branch(es) produced rows for a variant -- `commerce_order_lines` never
 * updates these columns after insert, so they always reflect the order-time
 * snapshot even if the live catalog product/variant is later renamed.
 *
 * Cost (cost/barcode/write-off design §7) follows the same two branches,
 * from the immutable `commerce_order_lines.unit_cost` snapshot. The sales
 * branch sums `unit_cost * quantity` over lines with a known cost
 * (`sold_cost_minor`) and `quantity` over lines whose cost is NULL
 * (`sold_quantity_without_cost`); the refund branch does the same with the
 * refund line's quantity (`refunded_cost_minor`,
 * `refunded_quantity_without_cost`), so a refund reverses its cost in the
 * refund's window. Every new column sits at the same position in both
 * branches (`UNION ALL` is positional). Unknown cost is never summed as 0:
 * `cost_minor = sold_cost - refunded_cost` is the known part, or null when
 * no unit in the row has a known cost.
 *
 * Net sales: `revenue_minor` and `attributed_refunded_minor` are gross (list
 * price × quantity; the refund amount as entered). `net_sales_minor` sums the
 * order line's `net_amount` snapshot -- price less discounts, excluding tax
 * ({@see \Glueful\Extensions\Commerce\Pricing\LineNetAmounts}) -- and
 * `net_refunded_minor` each refund line's net part ({@see self::netRefundSql()}).
 * `gross_margin_minor = net_sales - net_refunded - cost_minor`, null whenever
 * either unknown-cost count is above 0. The two unknown counts are reported
 * separately, never netted.
 *
 * Reliability: three more counts say where the net figures above are not
 * trustworthy, and any of them above 0 also withholds the margin.
 * `sold_quantity_without_net` sums the units on in-window sold lines with no
 * recorded net split (`net_amount` or `charged_amount` NULL -- lines written
 * before migration 028), whose net sales fell back to the line total.
 * `refund_lines_without_net` counts in-window completed refund LINES (any
 * quantity, money-only quantity-0 lines included) against such order lines,
 * whose net part fell back to the amount as entered -- the sale itself may sit
 * outside the window. `unattributed_refund_count` counts the distinct
 * in-window completed refunds with no refund lines at all on orders that
 * contain the row's variant: their money is in no product row, so the row's
 * margin cannot account for it. It is looked up for the page's variants after
 * pagination ({@see self::unattributedRefundCounts()}) and never adds a row of
 * its own -- a variant with no other activity in the window is not listed.
 *
 * Integer arithmetic only (minor units; the one division is exact) so the SQL
 * stays portable across SQLite, MySQL and PostgreSQL.
 *
 * Sort: `revenue` orders by the OUTER `SUM(revenue_minor) DESC`; `quantity`
 * orders by the OUTER `SUM(quantity) DESC`; `net_sales` by the OUTER
 * `SUM(net_sales_minor) DESC`. Ties ALWAYS break
 * `variant_uuid ASC` -- unconditional, not merely a value-tie fallback --
 * so pagination is deterministic across pages.
 */
final class ProductSalesReportRepository
{
    private const REVENUE_STATUSES = "'paid','fulfilled','refunded'";

    /** An order line (`ol`) written before migration 028 recorded no net split. */
    private const NO_NET_SPLIT = '(ol.net_amount IS NULL OR ol.charged_amount IS NULL)';

    /** Sort key (public API) => outer SELECT-list alias. */
    private const SORT_COLUMNS = [
        'revenue' => 'revenue_minor',
        'quantity' => 'quantity',
        'net_sales' => 'net_sales_minor',
    ];

    /**
     * @return array{
     *     items: list<array{
     *         variant_uuid: string,
     *         sku: string,
     *         product_name: string,
     *         quantity: int,
     *         revenue_minor: int,
     *         attributed_refunded_minor: int,
     *         attributed_refunded_quantity: int,
     *         net_sales_minor: int,
     *         net_refunded_minor: int,
     *         cost_minor: int|null,
     *         gross_margin_minor: int|null,
     *         sold_quantity_without_cost: int,
     *         refunded_quantity_without_cost: int,
     *         sold_quantity_without_net: int,
     *         refund_lines_without_net: int,
     *         unattributed_refund_count: int
     *     }>,
     *     total: int
     * }
     */
    public function paginate(
        ApplicationContext $context,
        string $tenant,
        ReportWindow $window,
        string $sort,
        int $page,
        int $perPage
    ): array {
        if (!isset(self::SORT_COLUMNS[$sort])) {
            throw new \InvalidArgumentException("Unsupported products sort field: {$sort}");
        }
        $sortColumn = self::SORT_COLUMNS[$sort];

        $from = $window->fromSql();
        $to = $window->toExclusiveSql();
        $activitySql = $this->activityUnionSql();

        // Binding order: sales branch [tenant, from, to, tenant, from, to]
        // (the two-branch report_at derived table), then refund branch
        // [tenant, from, to] -- 9 params total, identical for both queries
        // below.
        $bindings = [$tenant, $from, $to, $tenant, $from, $to, $tenant, $from, $to];

        $totalRow = db($context)->table('commerce_order_lines')->executeRawFirst(
            'SELECT COUNT(DISTINCT variant_uuid) AS total FROM (' . $activitySql . ') activity',
            $bindings
        );
        $total = (int) ($totalRow['total'] ?? 0);

        $rows = db($context)->table('commerce_order_lines')->executeRaw(
            'SELECT variant_uuid, '
                . 'MAX(sku) AS sku, '
                . 'MAX(product_name) AS product_name, '
                . 'SUM(quantity) AS quantity, '
                . 'SUM(revenue_minor) AS revenue_minor, '
                . 'SUM(attributed_refunded_minor) AS attributed_refunded_minor, '
                . 'SUM(attributed_refunded_quantity) AS attributed_refunded_quantity, '
                . 'SUM(net_sales_minor) AS net_sales_minor, '
                . 'SUM(net_refunded_minor) AS net_refunded_minor, '
                . 'SUM(sold_cost_minor) AS sold_cost_minor, '
                . 'SUM(sold_quantity_without_cost) AS sold_quantity_without_cost, '
                . 'SUM(refunded_cost_minor) AS refunded_cost_minor, '
                . 'SUM(refunded_quantity_without_cost) AS refunded_quantity_without_cost, '
                . 'SUM(sold_quantity_without_net) AS sold_quantity_without_net, '
                . 'SUM(refund_lines_without_net) AS refund_lines_without_net '
                . 'FROM (' . $activitySql . ') activity '
                . 'GROUP BY variant_uuid '
                . "ORDER BY {$sortColumn} DESC, variant_uuid ASC "
                . 'LIMIT ? OFFSET ?',
            [...$bindings, $perPage, max(0, $page - 1) * $perPage]
        );

        $unattributed = $this->unattributedRefundCounts(
            $context,
            $tenant,
            $from,
            $to,
            array_map(static fn (array $row): string => (string) $row['variant_uuid'], $rows)
        );

        return [
            'items' => array_map(
                fn (array $row): array => $this->projectRow(
                    $row,
                    $unattributed[(string) $row['variant_uuid']] ?? 0
                ),
                $rows
            ),
            'total' => $total,
        ];
    }

    private function activityUnionSql(): string
    {
        return $this->salesBranchSql() . ' UNION ALL ' . $this->refundBranchSql();
    }

    /**
     * Sales branch: grouped by variant, snapshot `MAX()`s, summed
     * quantity/revenue, ZERO refund columns.
     */
    private function salesBranchSql(): string
    {
        return 'SELECT ol.variant_uuid AS variant_uuid, '
            . 'MAX(ol.sku) AS sku, '
            . 'MAX(ol.product_name) AS product_name, '
            . 'SUM(ol.quantity) AS quantity, '
            . 'SUM(ol.line_total) AS revenue_minor, '
            . '0 AS attributed_refunded_minor, '
            . '0 AS attributed_refunded_quantity, '
            . 'SUM(COALESCE(ol.net_amount, ol.line_total)) AS net_sales_minor, '
            . '0 AS net_refunded_minor, '
            . 'SUM(CASE WHEN ol.unit_cost IS NOT NULL THEN ol.unit_cost * ol.quantity ELSE 0 END) AS sold_cost_minor, '
            . 'SUM(CASE WHEN ol.unit_cost IS NULL THEN ol.quantity ELSE 0 END) AS sold_quantity_without_cost, '
            . '0 AS refunded_cost_minor, '
            . '0 AS refunded_quantity_without_cost, '
            . 'SUM(CASE WHEN ' . self::NO_NET_SPLIT . ' THEN ol.quantity ELSE 0 END) AS sold_quantity_without_net, '
            . '0 AS refund_lines_without_net '
            . 'FROM commerce_order_lines ol '
            . 'JOIN ' . $this->reportOrdersDerivedTableSql() . ' ro ON ol.order_uuid = ro.order_uuid '
            . 'WHERE ro.status IN (' . self::REVENUE_STATUSES . ') '
            . 'GROUP BY ol.variant_uuid';
    }

    /**
     * Refund branch: grouped by variant, ZERO sales columns, summed
     * refund-line amount/quantity. `commerce_refund_lines` INNER JOINed
     * through both `order_line_uuid` and `ol.order_uuid = r.order_uuid` --
     * a completed refund with no lines contributes no rows here.
     */
    private function refundBranchSql(): string
    {
        return 'SELECT ol.variant_uuid AS variant_uuid, '
            . 'MAX(ol.sku) AS sku, '
            . 'MAX(ol.product_name) AS product_name, '
            . '0 AS quantity, '
            . '0 AS revenue_minor, '
            . 'SUM(rl.amount) AS attributed_refunded_minor, '
            . 'SUM(rl.quantity) AS attributed_refunded_quantity, '
            . '0 AS net_sales_minor, '
            . 'SUM(' . self::netRefundSql() . ') AS net_refunded_minor, '
            . '0 AS sold_cost_minor, '
            . '0 AS sold_quantity_without_cost, '
            . 'SUM(CASE WHEN ol.unit_cost IS NOT NULL THEN ol.unit_cost * rl.quantity ELSE 0 END) '
            . 'AS refunded_cost_minor, '
            . 'SUM(CASE WHEN ol.unit_cost IS NULL THEN rl.quantity ELSE 0 END) AS refunded_quantity_without_cost, '
            . '0 AS sold_quantity_without_net, '
            . 'SUM(CASE WHEN ' . self::NO_NET_SPLIT . ' THEN 1 ELSE 0 END) AS refund_lines_without_net '
            . 'FROM commerce_refund_lines rl '
            . 'JOIN commerce_refunds r ON rl.refund_uuid = r.uuid '
            . 'JOIN commerce_order_lines ol ON rl.order_line_uuid = ol.uuid AND ol.order_uuid = r.order_uuid '
            . "WHERE r.tenant_uuid = ? AND r.status = 'completed' "
            . 'AND r.completed_at >= ? AND r.completed_at < ? '
            . 'GROUP BY ol.variant_uuid';
    }

    /**
     * Distinct completed refunds in the window that carry no refund lines at
     * all, per variant, over the orders containing each given variant. Same
     * refund gate as the refund branch (tenant, `completed`, `completed_at` in
     * the window); a refund counts once per variant however many of the
     * order's lines carry it.
     *
     * @param list<string> $variantUuids
     * @return array<string,int> keyed by variant_uuid; variants with none are absent
     */
    private function unattributedRefundCounts(
        ApplicationContext $context,
        string $tenant,
        string $from,
        string $to,
        array $variantUuids
    ): array {
        if ($variantUuids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($variantUuids), '?'));
        $rows = db($context)->table('commerce_refunds')->executeRaw(
            'SELECT ol.variant_uuid AS variant_uuid, COUNT(DISTINCT r.uuid) AS refund_count '
                . 'FROM commerce_refunds r '
                . 'JOIN commerce_order_lines ol ON ol.order_uuid = r.order_uuid '
                . "WHERE r.tenant_uuid = ? AND r.status = 'completed' "
                . 'AND r.completed_at >= ? AND r.completed_at < ? '
                . "AND ol.variant_uuid IN ({$placeholders}) "
                . 'AND NOT EXISTS (SELECT 1 FROM commerce_refund_lines rl WHERE rl.refund_uuid = r.uuid) '
                . 'GROUP BY ol.variant_uuid',
            [$tenant, $from, $to, ...$variantUuids]
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['variant_uuid']] = (int) $row['refund_count'];
        }

        return $counts;
    }

    /**
     * One refund line's net part: its amount scaled by the order line's `net_amount /
     * charged_amount`, rounded half up, and capped at the line's net amount when the refund
     * line claims the whole charge or more (an operator may attribute shipping to a line).
     * A line with no recorded split (written before migration 028) counts the refund amount
     * as it stands. Rounding is integer-only -- `(x - x % d) / d` over non-negative values --
     * because `/` on two integers truncates on SQLite and PostgreSQL but not on MySQL.
     */
    private static function netRefundSql(): string
    {
        $scaled = '(2 * rl.amount * ol.net_amount + ol.charged_amount)';
        $divisor = '(2 * ol.charged_amount)';

        return 'CASE '
            . 'WHEN ' . self::NO_NET_SPLIT . ' THEN rl.amount '
            . 'WHEN rl.amount >= ol.charged_amount THEN ol.net_amount '
            . "ELSE ({$scaled} - {$scaled} % {$divisor}) / {$divisor} "
            . 'END';
    }

    /**
     * The two-branch `report_at` derived table (mirrors
     * {@see SalesReportRepository}): branch 1 uses `placed_at` when present
     * and ranged; branch 2 falls back to `created_at` only when `placed_at
     * IS NULL`, ranged on `created_at`. Both branches start `tenant_uuid = ?`;
     * NEVER `WHERE COALESCE(...)`. Only `uuid`/`status` are projected -- this
     * branch needs the join key and the revenue-status filter, not the money
     * columns `SalesReportRepository` projects for its own aggregates.
     *
     * Binding order per use: `[tenant, from, to, tenant, from, to]`.
     */
    private function reportOrdersDerivedTableSql(): string
    {
        $notDraft = OrderScope::excludeDraftsSql();

        return '('
            . 'SELECT uuid AS order_uuid, status '
            . 'FROM commerce_orders '
            . 'WHERE ' . $notDraft
            . ' AND tenant_uuid = ? AND placed_at IS NOT NULL AND placed_at >= ? AND placed_at < ? '
            . 'UNION ALL '
            . 'SELECT uuid AS order_uuid, status '
            . 'FROM commerce_orders '
            . 'WHERE ' . $notDraft
            . ' AND tenant_uuid = ? AND placed_at IS NULL AND created_at >= ? AND created_at < ?'
            . ')';
    }

    /**
     * @param array<string,mixed> $row
     * @return array{
     *     variant_uuid: string,
     *     sku: string,
     *     product_name: string,
     *     quantity: int,
     *     revenue_minor: int,
     *     attributed_refunded_minor: int,
     *     attributed_refunded_quantity: int,
     *     net_sales_minor: int,
     *     net_refunded_minor: int,
     *     cost_minor: int|null,
     *     gross_margin_minor: int|null,
     *     sold_quantity_without_cost: int,
     *     refunded_quantity_without_cost: int,
     *     sold_quantity_without_net: int,
     *     refund_lines_without_net: int,
     *     unattributed_refund_count: int
     * }
     */
    private function projectRow(array $row, int $unattributedRefunds): array
    {
        $quantity = (int) $row['quantity'];
        $revenue = (int) $row['revenue_minor'];
        $refunded = (int) $row['attributed_refunded_minor'];
        $refundedQuantity = (int) $row['attributed_refunded_quantity'];
        $netSales = (int) $row['net_sales_minor'];
        $netRefunded = (int) $row['net_refunded_minor'];
        $soldWithoutCost = (int) $row['sold_quantity_without_cost'];
        $refundedWithoutCost = (int) $row['refunded_quantity_without_cost'];
        $soldWithoutNet = (int) $row['sold_quantity_without_net'];
        $refundLinesWithoutNet = (int) $row['refund_lines_without_net'];

        // Units whose cost is known, per branch. When neither branch has one,
        // the row's cost is unknown (null), not a zero cost.
        $costedUnits = ($quantity - $soldWithoutCost) + ($refundedQuantity - $refundedWithoutCost);
        $cost = $costedUnits > 0
            ? (int) $row['sold_cost_minor'] - (int) $row['refunded_cost_minor']
            : null;

        // Any unknown unit, on either branch, withholds the margin. The two
        // counts are never netted against each other. So does any net figure
        // that fell back to gross, or any refund the row cannot account for.
        $reliable = $soldWithoutCost === 0
            && $refundedWithoutCost === 0
            && $soldWithoutNet === 0
            && $refundLinesWithoutNet === 0
            && $unattributedRefunds === 0;
        $margin = $cost !== null && $reliable
            ? $netSales - $netRefunded - $cost
            : null;

        return [
            'variant_uuid' => (string) $row['variant_uuid'],
            'sku' => (string) $row['sku'],
            'product_name' => (string) $row['product_name'],
            'quantity' => $quantity,
            'revenue_minor' => $revenue,
            'attributed_refunded_minor' => $refunded,
            'attributed_refunded_quantity' => $refundedQuantity,
            'net_sales_minor' => $netSales,
            'net_refunded_minor' => $netRefunded,
            'cost_minor' => $cost,
            'gross_margin_minor' => $margin,
            'sold_quantity_without_cost' => $soldWithoutCost,
            'refunded_quantity_without_cost' => $refundedWithoutCost,
            'sold_quantity_without_net' => $soldWithoutNet,
            'refund_lines_without_net' => $refundLinesWithoutNet,
            'unattributed_refund_count' => $unattributedRefunds,
        ];
    }
}
