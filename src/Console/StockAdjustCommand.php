<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Console;

use Glueful\Console\BaseCommand;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\StockReasonConfigurationException;
use Glueful\Validation\ValidationException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Manual stock adjustment. Runs the same reason, direction, receipt-cost and note rules
 * as the admin and seller endpoints ({@see InventoryService::adjustAt()}, cost/barcode/
 * write-off spec §5.4): a refusal prints `field: message` and exits with FAILURE, and
 * nothing is written. `manual` stays the default reason so existing scripts keep working.
 */
#[AsCommand(name: 'commerce:stock:adjust', description: 'Adjust commerce stock for a variant')]
final class StockAdjustCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->addArgument('variant-uuid', InputArgument::REQUIRED, 'Variant uuid');
        $this->addArgument('delta', InputArgument::REQUIRED, 'Positive or negative stock delta');
        $this->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Movement reason', 'manual');
        $this->addOption('note', null, InputOption::VALUE_REQUIRED, 'Free-text note (at most 255 characters)');
        $this->addOption(
            'unit-cost',
            null,
            InputOption::VALUE_REQUIRED,
            'Receipt cost per unit in minor units (only with --reason=received)'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $variantUuid = (string) $input->getArgument('variant-uuid');
        $delta = filter_var($input->getArgument('delta'), FILTER_VALIDATE_INT);
        if ($delta === false) {
            $this->error('delta: The delta must be a whole number (use -- before a negative value).');

            return self::FAILURE;
        }
        $reason = (string) $input->getOption('reason');
        $note = $input->getOption('note');
        $note = is_string($note) ? $note : null;

        $rawUnitCost = $input->getOption('unit-cost');
        $unitCost = null;
        if ($rawUnitCost !== null) {
            $parsed = filter_var($rawUnitCost, FILTER_VALIDATE_INT);
            if ($parsed === false) {
                $this->error('unit_cost: The unit cost must be a whole number of minor units.');

                return self::FAILURE;
            }
            $unitCost = $parsed;
        }

        try {
            $quantity = app($this->getContext(), InventoryService::class)
                ->adjust($this->getContext(), $variantUuid, $delta, $reason, null, null, $note, $unitCost);
        } catch (ValidationException $e) {
            foreach ($e->firstErrors() as $field => $message) {
                $this->error("{$field}: {$message}");
            }

            return self::FAILURE;
        } catch (StockReasonConfigurationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Stock for {$variantUuid} is now {$quantity}.");

        return self::SUCCESS;
    }
}
