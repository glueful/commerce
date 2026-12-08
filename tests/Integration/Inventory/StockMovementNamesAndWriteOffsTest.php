<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Extensions\Commerce\Inventory\StockMovementRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;

/**
 * {@see StockMovementRepository} at the SQL level: history rows name their product and SKU,
 * and the write-off totals aggregate per reason with cost coverage. Runs on SQLite by default;
 * with `COMMERCE_TEST_DB_DRIVER=pgsql` or `mysql` against that engine, which is what proves the
 * grouped `SUM(CASE ...)` query and the batched name reads are portable.
 */
final class StockMovementNamesAndWriteOffsTest extends CommerceTestCase
{
    private const TENANT = 'wonames00001';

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

    public function testRowsNameTheirProductAndSku(): void
    {
        $this->seedVariant('wnvar0000001', 'wnprd0000001', 'Blue mug', 'MUG-BLUE');
        $this->seedMovement('wnmov0000001', 'wnvar0000001', 4, 'received', null, '2026-06-01 09:00:00');
        $this->seedMovement('wnmov0000002', 'wnvargone001', -1, 'damaged', null, '2026-06-02 09:00:00');

        $items = (new StockMovementRepository())->paginate($this->context, self::TENANT, [], 1, 10)['items'];

        self::assertCount(2, $items);
        self::assertSame(
            [null, null, null],
            [$items[0]['product_uuid'], $items[0]['product_name'], $items[0]['sku']]
        );
        self::assertSame(
            ['wnprd0000001', 'Blue mug', 'MUG-BLUE'],
            [$items[1]['product_uuid'], $items[1]['product_name'], $items[1]['sku']]
        );
    }

    public function testWriteOffTotalsAggregatePerReasonOverTheWindow(): void
    {
        $this->seedMovement('wnmov0000011', 'wnvar0000001', -2, 'damaged', 150, '2026-06-03 09:00:00');
        $this->seedMovement('wnmov0000012', 'wnvar0000001', -3, 'damaged', null, '2026-06-04 23:59:59');
        $this->seedMovement('wnmov0000013', 'wnvar0000002', -1, 'expired', 400, '2026-06-04 12:00:00');
        // Outside the window, and not a write-off.
        $this->seedMovement('wnmov0000014', 'wnvar0000001', -5, 'damaged', 150, '2026-06-05 00:00:00');
        $this->seedMovement('wnmov0000015', 'wnvar0000001', -7, 'order', 150, '2026-06-03 10:00:00');

        $summary = (new StockMovementRepository())->writeOffSummary(
            $this->context,
            self::TENANT,
            ['from' => '2026-06-01', 'to' => '2026-06-04']
        );
        $byReason = array_column($summary['reasons'], null, 'reason');

        self::assertSame(
            ['reason' => 'damaged', 'movement_count' => 2, 'quantity' => 5, 'cost_minor' => 300,
                'quantity_without_cost' => 3],
            $byReason['damaged']
        );
        self::assertSame(
            ['reason' => 'expired', 'movement_count' => 1, 'quantity' => 1, 'cost_minor' => 400,
                'quantity_without_cost' => 0],
            $byReason['expired']
        );
        self::assertSame(
            ['movement_count' => 3, 'quantity' => 6, 'cost_minor' => 700, 'quantity_without_cost' => 3],
            $summary['totals']
        );

        $oneVariant = (new StockMovementRepository())->writeOffSummary(
            $this->context,
            self::TENANT,
            ['variant_uuid' => 'wnvar0000002']
        );
        self::assertSame(1, $oneVariant['totals']['quantity']);
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function seedVariant(string $uuid, string $productUuid, string $name, string $sku): void
    {
        $this->connection->table('commerce_products')->insert([
            'uuid' => $productUuid,
            'tenant_uuid' => self::TENANT,
            'slug' => 'slug-' . $productUuid,
            'name' => $name,
        ]);
        $this->connection->table('commerce_variants')->insert([
            'uuid' => $uuid,
            'tenant_uuid' => self::TENANT,
            'product_uuid' => $productUuid,
            'sku' => $sku,
            'option_values' => '{}',
            'price' => 1000,
            'currency' => 'USD',
        ]);
    }

    private function seedMovement(
        string $uuid,
        string $variantUuid,
        int $delta,
        string $reason,
        ?int $unitCost,
        string $createdAt
    ): void {
        $this->connection->table('commerce_stock_movements')->insert([
            'uuid' => $uuid,
            'tenant_uuid' => self::TENANT,
            'variant_uuid' => $variantUuid,
            'delta' => $delta,
            'reason' => $reason,
            'unit_cost' => $unitCost,
            'created_at' => $createdAt,
        ]);
    }

    private function cleanup(): void
    {
        $this->connection->table('commerce_stock_movements')->where('tenant_uuid', '=', self::TENANT)->delete();
        $this->connection->table('commerce_variants')->where('tenant_uuid', '=', self::TENANT)->delete();
        // Products soft-delete; a re-run must not trip the uuid unique index.
        $this->connection->table('commerce_products')->withTrashed()->where('tenant_uuid', '=', self::TENANT)
            ->forceDelete();
    }
}
