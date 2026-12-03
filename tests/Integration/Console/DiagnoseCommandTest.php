<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Console;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Console\DiagnoseCommand;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class DiagnoseCommandTest extends CommerceTestCase
{
    public function testCleanInstallPrintsNoFindingRows(): void
    {
        $tester = new CommandTester($this->command());
        $exit = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exit);
        $out = $tester->getDisplay();
        self::assertStringContainsString('OK: no stock location integrity problems found.', $out);
        self::assertStringContainsString('OK: every variant has a stock row.', $out);
        self::assertStringContainsString('OK: prices exclude tax; the tax calculator can extract', $out);
        self::assertStringNotContainsString('variant=', $out);
        self::assertStringNotContainsString('tenant=', $out);
    }

    public function testFindingsAreListedWithTheirNumbers(): void
    {
        $this->connection->table('commerce_stock')->insert([
            'uuid' => 'diagstock001', 'tenant_uuid' => '', 'variant_uuid' => 'diagvariant1',
            'quantity' => 13, 'tracked' => true,
        ]);
        $this->connection->table('commerce_stock_locations')->insert([
            'uuid' => 'diagloc00001', 'tenant_uuid' => '', 'name' => 'Main', 'code' => 'MAIN',
            'kind' => 'store', 'status' => 'archived', 'default_marker' => 1, 'revision' => 0,
        ]);
        $this->connection->table('commerce_stock_levels')->insert([
            'uuid' => 'diaglev00001', 'tenant_uuid' => '', 'variant_uuid' => 'diagvariant1',
            'location_uuid' => 'diagloc00001', 'quantity' => 10,
        ]);
        $this->connection->table('commerce_stock_levels')->insert([
            'uuid' => 'diaglev00002', 'tenant_uuid' => '', 'variant_uuid' => 'diagvariant2',
            'location_uuid' => 'diagghost001', 'quantity' => 2,
        ]);
        $this->connection->table('commerce_stock')->insert([
            'uuid' => 'diagstock002', 'tenant_uuid' => 'tenantNoDef01', 'variant_uuid' => 'diagvariant3',
            'quantity' => 1, 'tracked' => true,
        ]);

        $tester = new CommandTester($this->command());
        $exit = $tester->execute([]);
        $out = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString(
            'tenant=(sentinel) variant=diagvariant1 total=13 levels_sum=10',
            $out
        );
        self::assertStringContainsString(
            'tenant=(sentinel) variant=diagvariant2 location=diagghost001 quantity=2',
            $out
        );
        self::assertStringContainsString(
            'tenant=(sentinel) variant=diagvariant1 location=diagloc00001 quantity=10',
            $out
        );
        self::assertStringContainsString('tenant=tenantNoDef01', $out);
        self::assertStringNotContainsString('OK: no stock location', $out);
    }

    public function testLongListsAreCapped(): void
    {
        for ($i = 0; $i < 52; $i++) {
            $this->connection->table('commerce_stock_levels')->insert([
                'uuid' => sprintf('diagcap%05d', $i), 'tenant_uuid' => '', 'variant_uuid' => sprintf('capvar%06d', $i),
                'location_uuid' => 'diagghost001', 'quantity' => 1,
            ]);
        }

        $tester = new CommandTester($this->command());
        $tester->execute([]);

        $lines = explode("\n", $tester->getDisplay());
        $listed = array_filter($lines, static fn (string $l): bool => str_contains($l, 'location=diagghost001'));
        self::assertCount(50, $listed);
        $markers = array_values(array_filter($lines, static fn (string $l): bool => str_contains($l, 'more')));
        self::assertSame(['  ... and 2 more'], array_map('rtrim', $markers));
    }

    public function testFindingValuesAreEscapedForTheConsoleFormatter(): void
    {
        $this->connection->table('commerce_stock_levels')->insert([
            'uuid' => 'diagesc00001', 'tenant_uuid' => '', 'variant_uuid' => 'escvariant01',
            'location_uuid' => 'bad<info>loc', 'quantity' => 4,
        ]);

        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $input = new ArrayInput([]);
        $command = $this->command();
        $command->run($input, $output);

        $raw = $output->fetch();
        // Decorated output: an unescaped tag would be consumed as a style; escaped it prints literally.
        self::assertStringContainsString('location=bad<info>loc quantity=4', $raw);
    }

    public function testStrictExitsFailureWhenThereAreFindings(): void
    {
        $this->connection->table('commerce_stock_levels')->insert([
            'uuid' => 'diagstrict001', 'tenant_uuid' => '', 'variant_uuid' => 'strictvar001',
            'location_uuid' => 'diagghost001', 'quantity' => 1,
        ]);

        $tester = new CommandTester($this->command());

        self::assertSame(Command::FAILURE, $tester->execute(['--strict' => true]));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    /**
     * F4 (B1 ruling: any finding in any section): a variant with no stock row is printed
     * with its identity and fails --strict on its own, with no stock-location finding.
     */
    public function testVariantsMissingStockArePrintedAndFailStrict(): void
    {
        $this->connection->table('commerce_products')->insert([
            'uuid' => 'diagprod0001', 'tenant_uuid' => 'tenantdiag01', 'slug' => 'diagprod0001',
            'name' => 'Diag Product', 'type' => 'physical', 'status' => 'active',
        ]);
        $this->connection->table('commerce_variants')->insert([
            'uuid' => 'diagvar00001', 'tenant_uuid' => 'tenantdiag01', 'product_uuid' => 'diagprod0001',
            'sku' => 'diagvar00001', 'option_values' => '[]', 'price' => 500, 'currency' => 'USD',
            'status' => 'active',
        ]);

        $tester = new CommandTester($this->command());

        self::assertSame(Command::FAILURE, $tester->execute(['--strict' => true]));
        $out = $tester->getDisplay();
        self::assertStringContainsString('Variants with no stock row (reading their product fails): 1', $out);
        self::assertStringContainsString('tenant=tenantdiag01 product=diagprod0001 variant=diagvar00001', $out);
        self::assertStringContainsString('OK: no stock location integrity problems found.', $out);
        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    /** Tax-inclusive prices (design §9 D4): the mismatch is printed and fails --strict. */
    public function testAnInclusiveStoreWithACalculatorThatCannotExtractFailsStrict(): void
    {
        $this->context->mergeConfigDefaults('commerce', ['tax' => ['prices_include_tax' => true]]);
        $this->bind(TaxCalculator::class, new class implements TaxCalculator {
            public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
            {
                return new TaxQuote(0);
            }
        });

        $tester = new CommandTester($this->command());

        self::assertSame(Command::FAILURE, $tester->execute(['--strict' => true]));
        self::assertStringContainsString('the bound tax calculator cannot extract it', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testStrictExitsSuccessWhenClean(): void
    {
        $tester = new CommandTester($this->command());

        self::assertSame(Command::SUCCESS, $tester->execute(['--strict' => true]));
    }

    private function command(): DiagnoseCommand
    {
        return new DiagnoseCommand($this->context->getContainer(), $this->context);
    }
}
