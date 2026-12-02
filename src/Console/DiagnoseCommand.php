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
        $this->line('<info>Stock locations</info>');
        $stock = $report['stock_locations'];
        $problems = [
            'level_drift' => 'Variants whose total differs from their per-location levels',
            'orphan_levels' => 'Level rows pointing at a missing location',
            'stock_on_archived_locations' => 'Stock held at archived locations',
            'tenants_without_default' => 'Tenants with tracked stock but no default location',
        ];
        $clean = true;
        foreach ($problems as $key => $label) {
            $count = count($stock[$key]);
            if ($count === 0) {
                continue;
            }
            $clean = false;
            $this->line("<comment>{$label}: {$count}</comment>");
            foreach (array_slice($stock[$key], 0, self::MAX_FINDINGS) as $finding) {
                $this->line('  ' . $this->describe($key, $finding));
            }
            if ($count > self::MAX_FINDINGS) {
                $this->line('  ... and ' . ($count - self::MAX_FINDINGS) . ' more');
            }
        }
        if ($clean) {
            $this->line('OK: no stock location integrity problems found.');
        }

        return ($input->getOption('strict') && !$clean) ? self::FAILURE : self::SUCCESS;
    }

    /** @param array<string,mixed>|string $finding */
    private function describe(string $key, array|string $finding): string
    {
        if (is_string($finding)) {
            return 'tenant=' . $this->tenant($finding);
        }

        $where = 'tenant=' . $this->tenant((string) $finding['tenant_uuid'])
            . ' variant=' . OutputFormatter::escape((string) $finding['variant_uuid']);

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
