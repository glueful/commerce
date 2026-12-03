<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Bootstrap\ApplicationContext;

/**
 * Read-only integrity scans for per-location stock (stock locations spec §10), surfaced by
 * {@see \Glueful\Extensions\Commerce\Support\DiagnosticsReport}. Every scan is cross-tenant,
 * deterministically ordered, and returns an empty list on a healthy install.
 *
 * Diagnostics must never repair or create anything: this class issues SELECTs only and never
 * touches the default-location resolver (which lazily creates a default on first use).
 *
 * Raw SQL (the query builder cannot express the aggregate/anti-join shapes): booleans are
 * bound as parameters (`tracked = ?` with `true`), never a literal `1`, so the SQL is valid on
 * PostgreSQL as well as SQLite/MySQL -- see {@see \Glueful\Extensions\Commerce\Reports\StockReportRepository}.
 */
final class StockIntegrityScanner
{
    /**
     * Tracked variants that HAVE level rows but whose `commerce_stock.quantity` differs from
     * their SUM(level quantity). A tracked variant with no level rows is "not yet adopted"
     * (lazy adoption, spec §7.3) -- legitimate, so deliberately not reported.
     *
     * @return list<array{tenant_uuid: string, variant_uuid: string, total: int, levels_sum: int}>
     */
    public function levelDrift(ApplicationContext $context): array
    {
        $rows = db($context)->table('commerce_stock')->executeRaw(
            'SELECT s.tenant_uuid AS tenant_uuid, s.variant_uuid AS variant_uuid, '
                . 's.quantity AS total, SUM(l.quantity) AS levels_sum '
                . 'FROM commerce_stock s '
                . 'INNER JOIN commerce_stock_levels l '
                . 'ON l.tenant_uuid = s.tenant_uuid AND l.variant_uuid = s.variant_uuid '
                . 'WHERE s.tracked = ? '
                . 'GROUP BY s.tenant_uuid, s.variant_uuid, s.quantity '
                . 'HAVING s.quantity <> SUM(l.quantity) '
                . 'ORDER BY s.tenant_uuid ASC, s.variant_uuid ASC',
            [true]
        );

        return array_map(static fn (array $row): array => [
            'tenant_uuid' => (string) $row['tenant_uuid'],
            'variant_uuid' => (string) $row['variant_uuid'],
            'total' => (int) $row['total'],
            'levels_sum' => (int) $row['levels_sum'],
        ], $rows);
    }

    /**
     * Level rows whose location does not exist for the SAME tenant.
     *
     * @return list<array{tenant_uuid: string, variant_uuid: string, location_uuid: string, quantity: int}>
     */
    public function orphanLevels(ApplicationContext $context): array
    {
        $rows = db($context)->table('commerce_stock_levels')->executeRaw(
            'SELECT l.tenant_uuid AS tenant_uuid, l.variant_uuid AS variant_uuid, '
                . 'l.location_uuid AS location_uuid, l.quantity AS quantity '
                . 'FROM commerce_stock_levels l '
                . 'LEFT JOIN commerce_stock_locations loc '
                . 'ON loc.tenant_uuid = l.tenant_uuid AND loc.uuid = l.location_uuid '
                . 'WHERE loc.uuid IS NULL '
                . 'ORDER BY l.tenant_uuid ASC, l.variant_uuid ASC, l.location_uuid ASC',
            []
        );

        return $this->levelRows($rows);
    }

    /**
     * Non-zero level quantities held at an archived location.
     *
     * @return list<array{tenant_uuid: string, variant_uuid: string, location_uuid: string, quantity: int}>
     */
    public function stockOnArchivedLocations(ApplicationContext $context): array
    {
        $rows = db($context)->table('commerce_stock_levels')->executeRaw(
            'SELECT l.tenant_uuid AS tenant_uuid, l.variant_uuid AS variant_uuid, '
                . 'l.location_uuid AS location_uuid, l.quantity AS quantity '
                . 'FROM commerce_stock_levels l '
                . 'INNER JOIN commerce_stock_locations loc '
                . 'ON loc.tenant_uuid = l.tenant_uuid AND loc.uuid = l.location_uuid '
                . "WHERE loc.status = 'archived' AND l.quantity <> 0 "
                . 'ORDER BY l.tenant_uuid ASC, l.variant_uuid ASC, l.location_uuid ASC',
            []
        );

        return $this->levelRows($rows);
    }

    /**
     * Tenants (the sentinel `''` included) with tracked stock but no location carrying a
     * default marker.
     *
     * @return list<string>
     */
    public function tenantsWithoutDefault(ApplicationContext $context): array
    {
        $rows = db($context)->table('commerce_stock')->executeRaw(
            'SELECT DISTINCT s.tenant_uuid AS tenant_uuid '
                . 'FROM commerce_stock s '
                . 'WHERE s.tracked = ? '
                . 'AND NOT EXISTS ('
                . 'SELECT 1 FROM commerce_stock_locations loc '
                . 'WHERE loc.tenant_uuid = s.tenant_uuid AND loc.default_marker IS NOT NULL'
                . ') '
                . 'ORDER BY s.tenant_uuid ASC',
            [true]
        );

        return array_map(static fn (array $row): string => (string) $row['tenant_uuid'], $rows);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array{tenant_uuid: string, variant_uuid: string, location_uuid: string, quantity: int}>
     */
    private function levelRows(array $rows): array
    {
        return array_map(static fn (array $row): array => [
            'tenant_uuid' => (string) $row['tenant_uuid'],
            'variant_uuid' => (string) $row['variant_uuid'],
            'location_uuid' => (string) $row['location_uuid'],
            'quantity' => (int) $row['quantity'],
        ], $rows);
    }
}
