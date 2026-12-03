<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Console;

use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Console\StockAdjustCommand;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\StockAdjustmentCases;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Cost/barcode/write-off plan, Task 8 (design spec §5.4): `commerce:stock:adjust`
 * gains `--note` and `--unit-cost`, and runs the same reason/direction/receipt-cost/
 * note rules as the HTTP endpoints. A refusal prints the field's message and exits
 * with FAILURE, writing nothing. `manual` stays the default reason.
 */
final class StockAdjustCommandTest extends CommerceTestCase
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
        $this->bind(InventoryService::class, new InventoryService(new StockRepository(), new SentinelTenantResolver()));

        $product = (new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new StockRepository()
        ))->createProduct($this->context, [
            'slug' => 'adjust-cli',
            'name' => 'Adjust CLI',
            'type' => 'physical',
            'status' => 'active',
            'variants' => [[
                'sku' => 'ADJCLI',
                'option_values' => [],
                'price' => 1000,
                'currency' => 'USD',
            ]],
        ]);
        $this->variant = (string) $product['variants'][0]['uuid'];
        $this->connection->table('commerce_variants')
            ->where('uuid', '=', $this->variant)
            ->update(['cost_price' => self::VARIANT_COST]);
        (new CommandTester($this->command()))->execute(['variant-uuid' => $this->variant, 'delta' => '20']);
    }

    #[DataProvider('adjustmentCases')]
    public function testAdjustmentRules(
        int $delta,
        string $reason,
        ?string $note,
        ?int $unitCost,
        ?string $rejectedField
    ): void {
        $movementsBefore = $this->movementCount();
        $quantityBefore = $this->quantity();

        $input = ['variant-uuid' => $this->variant, 'delta' => (string) $delta, '--reason' => $reason];
        if ($note !== null) {
            $input['--note'] = $note;
        }
        if ($unitCost !== null) {
            $input['--unit-cost'] = (string) $unitCost;
        }
        $tester = new CommandTester($this->command());
        $exit = $tester->execute($input);

        if ($rejectedField !== null) {
            self::assertSame(Command::FAILURE, $exit, $tester->getDisplay());
            self::assertStringContainsString($rejectedField . ':', $this->display($tester));
            self::assertSame($movementsBefore, $this->movementCount(), 'no movement is written');
            self::assertSame($quantityBefore, $this->quantity(), 'the level is unchanged');

            return;
        }

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        self::assertSame($movementsBefore + 1, $this->movementCount());
        self::assertSame($quantityBefore + $delta, $this->quantity());
        $this->assertAcceptedMovement($this->latestMovement(), $delta, $reason, $note, $unitCost);
        self::assertSame(self::VARIANT_COST, $this->costPrice(), 'cost_price is never written');
    }

    public function testManualIsStillTheDefaultReason(): void
    {
        $tester = new CommandTester($this->command());

        self::assertSame(Command::SUCCESS, $tester->execute(['variant-uuid' => $this->variant, 'delta' => '-1']));
        self::assertSame('manual', $this->latestMovement()['reason']);
    }

    public function testNonIntegerUnitCostIsRefusedOnUnitCost(): void
    {
        $movementsBefore = $this->movementCount();
        $tester = new CommandTester($this->command());

        $exit = $tester->execute([
            'variant-uuid' => $this->variant,
            'delta' => '5',
            '--reason' => 'received',
            '--unit-cost' => '2.50',
        ]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('unit_cost:', $this->display($tester));
        self::assertSame($movementsBefore, $this->movementCount());
    }

    /** @return iterable<string,array{string}> */
    public static function nonIntegerDeltas(): iterable
    {
        yield 'letters' => ['abc'];
        yield 'decimal' => ['2.7'];
        yield 'empty' => [''];
    }

    #[DataProvider('nonIntegerDeltas')]
    public function testNonIntegerDeltaIsRefusedOnDelta(string $delta): void
    {
        $movementsBefore = $this->movementCount();
        $tester = new CommandTester($this->command());

        $exit = $tester->execute(['variant-uuid' => $this->variant, 'delta' => $delta]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('delta:', $this->display($tester));
        self::assertSame($movementsBefore, $this->movementCount());
    }

    private function command(): StockAdjustCommand
    {
        return new StockAdjustCommand($this->context->getContainer(), $this->context);
    }

    /** SymfonyStyle wraps long messages; compare on collapsed whitespace. */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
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
