<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Database\Migrations;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Database\Schema\Interfaces\TableBuilderInterface;

/**
 * Net sales per order line: `commerce_order_lines.net_amount` (the line's price less its
 * discounts and the tax it contains) and `charged_amount` (what the customer paid for the
 * line, shipping excluded). Written once when an order is placed or a draft is finalized
 * ({@see \Glueful\Extensions\Commerce\Pricing\LineNetAmounts}) and never rewritten.
 *
 * Nullable: a draft line has neither until it is finalized, and a line written before this
 * migration has no recorded split (the products report then falls back to its line total).
 * Guarded per column, so a re-run converges.
 */
final class AddOrderLineNetAmounts implements MigrationInterface
{
    private const COLUMNS = ['net_amount', 'charged_amount'];

    public function up(SchemaBuilderInterface $schema): void
    {
        foreach (self::COLUMNS as $column) {
            if ($schema->hasColumn('commerce_order_lines', $column)) {
                continue;
            }
            $schema->alterTable('commerce_order_lines', static function (TableBuilderInterface $t) use ($column): void {
                $t->bigInteger($column)->nullable();
            });
        }
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        foreach (array_reverse(self::COLUMNS) as $column) {
            if (!$schema->hasTable('commerce_order_lines') || !$schema->hasColumn('commerce_order_lines', $column)) {
                continue;
            }
            $schema->alterTable('commerce_order_lines', static function (TableBuilderInterface $t) use ($column): void {
                $t->dropColumn($column);
            });
        }
    }

    public function getDescription(): string
    {
        return 'Adds commerce_order_lines.net_amount and charged_amount, the per-line net sales split.';
    }

    /** @return list<string> the columns this migration adds */
    public static function columns(): array
    {
        return self::COLUMNS;
    }
}
