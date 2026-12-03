<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\StockReasons;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\StockAdjustmentCases;
use Glueful\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Cost/barcode/write-off plan, Task 8 (design spec §5.3/§5.4): the reason, direction,
 * receipt-cost and note rules live in {@see InventoryService::adjustAt()}, the one path
 * behind the admin endpoint, the seller endpoint and the CLI. A refusal is a
 * ValidationException naming the field and writes nothing.
 */
final class AdjustmentReasonTest extends CommerceTestCase
{
    use StockAdjustmentCases;

    private const TENANT = '';

    private string $variant = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->context->mergeConfigDefaults('commerce', [
            'stock' => ['adjustment_reasons' => self::CONFIGURED_REASONS],
        ]);

        $product = (new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new StockRepository()
        ))->createProduct($this->context, [
            'slug' => 'adjust-reasons',
            'name' => 'Adjust reasons',
            'type' => 'physical',
            'status' => 'active',
            'variants' => [[
                'sku' => 'ADJREASONS',
                'option_values' => [],
                'price' => 1000,
                'currency' => 'USD',
            ]],
        ]);
        $this->variant = (string) $product['variants'][0]['uuid'];
        $this->connection->table('commerce_variants')
            ->where('uuid', '=', $this->variant)
            ->update(['cost_price' => self::VARIANT_COST]);
        $this->inventory()->adjust($this->context, $this->variant, 20, 'received');
    }

    #[DataProvider('adjustmentCases')]
    public function testManualAdjustmentRules(
        int $delta,
        string $reason,
        ?string $note,
        ?int $unitCost,
        ?string $rejectedField
    ): void {
        $movementsBefore = $this->movementCount();
        $quantityBefore = $this->quantity();

        try {
            $result = $this->inventory()->adjustAt(
                $this->context,
                $this->variant,
                $delta,
                $reason,
                null,
                null,
                $note,
                $unitCost
            );
            if ($rejectedField !== null) {
                self::fail("Expected a 422 on {$rejectedField}.");
            }
        } catch (ValidationException $e) {
            if ($rejectedField === null) {
                throw $e;
            }
            self::assertSame([$rejectedField], array_keys($e->firstErrors()));
            self::assertSame($movementsBefore, $this->movementCount(), 'no movement is written');
            self::assertSame($quantityBefore, $this->quantity(), 'the level is unchanged');

            return;
        }

        self::assertSame($quantityBefore + $delta, $result['quantity']);
        self::assertSame($movementsBefore + 1, $this->movementCount());
        $this->assertAcceptedMovement($this->latestMovement(), $delta, $reason, $note, $unitCost);
        self::assertSame(self::VARIANT_COST, $this->costPrice(), 'cost_price is never written');
    }

    public function testSystemReasonIsReservedForCommerce(): void
    {
        try {
            $this->inventory()->adjust($this->context, $this->variant, 1, 'transfer_in');
            self::fail('A system reason must be refused.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('reserved for Commerce', $e->firstErrors()['reason']);
        }
    }

    public function testReceiptCostOnAReceivedAdjustmentNeverTouchesCostPrice(): void
    {
        $this->inventory()->adjustAt($this->context, $this->variant, 5, 'received', null, null, null, 0);

        self::assertSame(0, (int) $this->latestMovement()['unit_cost'], 'a zero receipt cost is stored as 0');
        self::assertSame(self::VARIANT_COST, $this->costPrice());
    }

    public function testAReceivedAdjustmentWithoutReceiptCostUsesTheVariantsCost(): void
    {
        $this->inventory()->adjustAt($this->context, $this->variant, 5, 'received');

        self::assertSame(self::VARIANT_COST, (int) $this->latestMovement()['unit_cost']);
    }

    public function testTheContainersStockReasonsAreUsedWhenRegistered(): void
    {
        $this->bind(StockReasons::class, StockReasons::fromConfig(['recount' => ['direction' => 'either']]));

        $this->inventory()->adjust($this->context, $this->variant, -1, 'recount');
        self::assertSame('recount', $this->latestMovement()['reason']);

        $this->expectException(ValidationException::class);
        $this->inventory()->adjust($this->context, $this->variant, -1, 'sample');
    }

    private function inventory(): InventoryService
    {
        return new InventoryService(new StockRepository(), new SentinelTenantResolver());
    }

    private function movementCount(): int
    {
        return $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', $this->variant)
            ->count();
    }

    /** @return array<string,mixed> */
    private function latestMovement(): array
    {
        $row = $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', $this->variant)
            ->orderBy('id', 'DESC')
            ->first();
        self::assertIsArray($row);

        return $row;
    }

    private function quantity(): int
    {
        return (new StockRepository())->quantity($this->context, self::TENANT, $this->variant);
    }

    private function costPrice(): int
    {
        $row = $this->connection->table('commerce_variants')->where('uuid', '=', $this->variant)->first();
        self::assertIsArray($row);

        return (int) $row['cost_price'];
    }
}
