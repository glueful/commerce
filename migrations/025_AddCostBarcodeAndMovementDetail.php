<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Database\Migrations;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Database\Schema\Interfaces\TableBuilderInterface;

/**
 * Cost price, barcode and movement detail (design spec §6):
 * - `commerce_variants.cost_price` (minor units; operator/seller-private) and
 *   `commerce_variants.barcode` (normalised GTIN/UPC/EAN or a free code), with a
 *   `(tenant_uuid, barcode)` index for the admin scan lookup. Not unique: two sellers may
 *   stock the same GTIN.
 * - `commerce_order_lines.unit_cost` and `commerce_stock_movements.unit_cost`: immutable
 *   cost snapshots written at checkout / finalize and on each movement.
 * - `commerce_stock_movements.note`: the operator's free-text note on a manual adjustment.
 *
 * Every column is nullable and there is NO backfill: an unknown cost is NULL, never 0, so
 * reports can tell "free" from "not recorded". Every step is guarded, so a re-run converges.
 * The index has no portable existence check, so up() drops any index of that name before
 * creating it. No foreign keys, matching the rest of the commerce schema.
 */
final class AddCostBarcodeAndMovementDetail implements MigrationInterface
{
    private const INDEX = 'idx_commerce_variants_tenant_barcode';

    public function up(SchemaBuilderInterface $schema): void
    {
        $columns = [
            ['commerce_variants', 'cost_price', static fn (TableBuilderInterface $t) => $t->bigInteger('cost_price')],
            ['commerce_variants', 'barcode', static fn (TableBuilderInterface $t) => $t->string('barcode', 64)],
            ['commerce_order_lines', 'unit_cost', static fn (TableBuilderInterface $t) => $t->bigInteger('unit_cost')],
            [
                'commerce_stock_movements',
                'unit_cost',
                static fn (TableBuilderInterface $t) => $t->bigInteger('unit_cost'),
            ],
            ['commerce_stock_movements', 'note', static fn (TableBuilderInterface $t) => $t->string('note', 255)],
        ];
        foreach ($columns as [$table, $column, $define]) {
            if (!$schema->hasColumn($table, $column)) {
                $schema->alterTable($table, static function (TableBuilderInterface $t) use ($define): void {
                    $define($t)->nullable();
                });
            }
        }

        $schema->dropIndex('commerce_variants', self::INDEX);
        $schema->alterTable('commerce_variants', static function (TableBuilderInterface $t): void {
            $t->index(['tenant_uuid', 'barcode'], self::INDEX);
        });
    }

    /** Drops the index first (it covers `barcode`), then the five columns. */
    public function down(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('commerce_variants')) {
            $schema->dropIndex('commerce_variants', self::INDEX);
        }

        foreach (
            [
                ['commerce_stock_movements', 'note'],
                ['commerce_stock_movements', 'unit_cost'],
                ['commerce_order_lines', 'unit_cost'],
                ['commerce_variants', 'barcode'],
                ['commerce_variants', 'cost_price'],
            ] as [$table, $column]
        ) {
            if ($schema->hasTable($table) && $schema->hasColumn($table, $column)) {
                $schema->alterTable($table, static function (TableBuilderInterface $t) use ($column): void {
                    $t->dropColumn($column);
                });
            }
        }
    }

    public function getDescription(): string
    {
        return 'Adds variant cost_price and barcode (with a tenant/barcode lookup index), order-line and '
            . 'stock-movement unit_cost snapshots, and a stock-movement note.';
    }
}
