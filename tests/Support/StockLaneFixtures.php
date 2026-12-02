<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

/**
 * Stock-location fixtures shared by the server-lane tests
 * (StockLocationRaceTest, StockLocationServerLaneTest). The using class
 * provides `$server` (the parent's {@see \Glueful\Database\Connection}),
 * `$serverContext` (its {@see \Glueful\Bootstrap\ApplicationContext}),
 * `$stock` (a {@see \Glueful\Extensions\Commerce\Inventory\StockRepository})
 * and `$locationService` (a
 * {@see \Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService}).
 */
trait StockLaneFixtures
{
    /**
     * Legacy (pre-levels) stock: a tracked total with no level rows, the only
     * state in which a write adopts. The only way to recreate it is to delete
     * the level rows directly.
     */
    private function seedLegacyStock(string $tenant, string $variant, int $quantity): void
    {
        $this->stock->ensureRow($this->serverContext, $tenant, $variant, true);
        $this->stock->increment($this->serverContext, $tenant, $variant, $quantity);
        $this->server->table('commerce_stock_levels')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', $variant)
            ->delete();
    }

    private function createLocation(string $code): string
    {
        $created = $this->locationService->create($this->serverContext, ['name' => $code, 'code' => $code]);

        return (string) $created['uuid'];
    }

    /** @return array<string,int> location_uuid => quantity, straight from the table, by location */
    private function levelsOf(string $tenant, string $variant): array
    {
        $levels = [];
        foreach (
            $this->server->table('commerce_stock_levels')
                ->where('tenant_uuid', '=', $tenant)
                ->where('variant_uuid', '=', $variant)
                ->get() as $row
        ) {
            $levels[(string) $row['location_uuid']] = (int) $row['quantity'];
        }
        ksort($levels);

        return $levels;
    }
}
