<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Console;

use Glueful\Console\BaseCommand;
use Glueful\Extensions\Commerce\Support\DiagnosticsReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'commerce:diagnose', description: 'Diagnose Commerce extension bindings and database state')]
final class DiagnoseCommand extends BaseCommand
{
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
            if ($count > 0) {
                $clean = false;
                $this->line("<comment>{$label}: {$count}</comment>");
            }
        }
        if ($clean) {
            $this->line('OK: no stock location integrity problems found.');
        }

        return self::SUCCESS;
    }
}
