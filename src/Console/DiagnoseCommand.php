<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Console;

use Glueful\Console\BaseCommand;
use Glueful\Extensions\Commerce\Support\DiagnosticsReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'commerce:diagnose', description: 'Diagnose Commerce extension bindings and database state')]
final class DiagnoseCommand extends BaseCommand
{
    private const MAX_FINDINGS = 50;

    protected function configure(): void
    {
        $this->addOption(
            'strict',
            null,
            InputOption::VALUE_NONE,
            'Exit with status 1 when any finding is reported'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = DiagnosticsReport::build($this->getContext());
        $this->line('<info>Commerce contracts</info>');
        $rows = [];
        foreach ($report['contracts'] as $name => $binding) {
            $rows[] = [$name, $binding['source'], $binding['class'] ?? 'none'];
        }
        $this->table(['Contract', 'Source', 'Class'], $rows);
        $this->line('');
        $this->line('Tenancy enabled: ' . ($report['tenancy']['enabled'] ? 'yes' : 'no'));

        $this->line('');
        $this->line('<info>Catalog integrity</info>');
        $catalogClean = $this->listFindings(
            'variants_missing_stock',
            'Variants with no stock row (reading their product fails)',
            $report['database']['variants_missing_stock']
        );
        if ($catalogClean) {
            $this->line('OK: every variant has a stock row.');
        }

        $this->line('');
        $this->line('<info>Stock locations</info>');
        $stock = $report['stock_locations'];
        $problems = [
            'level_drift' => 'Variants whose total differs from their per-location levels',
            'orphan_levels' => 'Level rows pointing at a missing location',
            'stock_on_archived_locations' => 'Stock held at archived locations',
            'tenants_without_default' => 'Tenants with tracked stock but no default location',
        ];
        $stockClean = true;
        foreach ($problems as $key => $label) {
            $stockClean = $this->listFindings($key, $label, $stock[$key]) && $stockClean;
        }
        if ($stockClean) {
            $this->line('OK: no stock location integrity problems found.');
        }

        $this->line('');
        $this->line('<info>Tax</info>');
        $tax = $report['tax'];
        $taxClean = $tax['status'] !== 'misconfigured';
        if ($taxClean) {
            $this->line(sprintf(
                'OK: prices %s tax; the tax calculator %s extract tax from tax-inclusive prices.',
                $tax['prices_include_tax'] ? 'include' : 'exclude',
                $tax['inclusive_supported'] ? 'can' : 'cannot'
            ));
        } else {
            $this->line(
                '<comment>Prices include tax, but the bound tax calculator cannot extract it: every '
                . 'checkout and draft finalization fails until it implements InclusiveTaxCalculator '
                . 'or the setting is turned off.</comment>'
            );
        }

        // B1: with --strict, any finding in any section fails.
        $clean = $catalogClean && $stockClean && $taxClean;

        return ($input->getOption('strict') && !$clean) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Prints one finding list (capped at MAX_FINDINGS lines); true when it is empty.
     *
     * @param list<array<string,mixed>|string> $findings
     */
    private function listFindings(string $key, string $label, array $findings): bool
    {
        $count = count($findings);
        if ($count === 0) {
            return true;
        }
        $this->line("<comment>{$label}: {$count}</comment>");
        foreach (array_slice($findings, 0, self::MAX_FINDINGS) as $finding) {
            $this->line('  ' . $this->describe($key, $finding));
        }
        if ($count > self::MAX_FINDINGS) {
            $this->line('  ... and ' . ($count - self::MAX_FINDINGS) . ' more');
        }

        return false;
    }

    /** @param array<string,mixed>|string $finding */
    private function describe(string $key, array|string $finding): string
    {
        if (is_string($finding)) {
            return 'tenant=' . $this->tenant($finding);
        }

        $where = 'tenant=' . $this->tenant((string) $finding['tenant_uuid'])
            . ' variant=' . OutputFormatter::escape((string) $finding['variant_uuid']);

        if ($key === 'variants_missing_stock') {
            return 'tenant=' . $this->tenant((string) $finding['tenant_uuid'])
                . ' product=' . OutputFormatter::escape((string) $finding['product_uuid'])
                . ' variant=' . OutputFormatter::escape((string) $finding['variant_uuid']);
        }

        if ($key === 'level_drift') {
            return "{$where} total={$finding['total']} levels_sum={$finding['levels_sum']}";
        }

        return "{$where} location=" . OutputFormatter::escape((string) $finding['location_uuid'])
            . " quantity={$finding['quantity']}";
    }

    private function tenant(string $uuid): string
    {
        return $uuid === '' ? '(sentinel)' : OutputFormatter::escape($uuid);
    }
}
