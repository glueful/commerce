<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Database\Migrations;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Database\Schema\Interfaces\TableBuilderInterface;

/**
 * Manual draft discounts (design §5): the operator's discount on one line
 * (`commerce_order_lines`) and on the whole order (`commerce_orders`), with who gave it, when
 * and why. Five nullable columns on each table: `manual_discount_type` (`amount` |
 * `percentage`), `manual_discount_value` (minor units, or basis points), `manual_discount_reason`,
 * `manual_discount_actor_uuid` and `manual_discount_at`. NULL means no manual discount, which is
 * what every existing row has. Guarded per column, so a re-run converges.
 */
final class AddManualDraftDiscounts implements MigrationInterface
{
    private const TABLES = ['commerce_orders', 'commerce_order_lines'];

    private const COLUMNS = [
        'manual_discount_type',
        'manual_discount_value',
        'manual_discount_reason',
        'manual_discount_actor_uuid',
        'manual_discount_at',
    ];

    public function up(SchemaBuilderInterface $schema): void
    {
        foreach (self::TABLES as $table) {
            foreach (self::COLUMNS as $column) {
                if ($schema->hasColumn($table, $column)) {
                    continue;
                }
                $schema->alterTable($table, static function (TableBuilderInterface $t) use ($column): void {
                    $definition = match ($column) {
                        'manual_discount_type' => $t->string($column, 16),
                        'manual_discount_value' => $t->bigInteger($column),
                        'manual_discount_reason' => $t->string($column, 255),
                        'manual_discount_actor_uuid' => $t->string($column, 12),
                        default => $t->timestamp($column),
                    };
                    $definition->nullable();
                });
            }
        }
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        foreach (self::TABLES as $table) {
            foreach (array_reverse(self::COLUMNS) as $column) {
                if ($schema->hasTable($table) && $schema->hasColumn($table, $column)) {
                    $schema->alterTable($table, static function (TableBuilderInterface $t) use ($column): void {
                        $t->dropColumn($column);
                    });
                }
            }
        }
    }

    public function getDescription(): string
    {
        return 'Adds manual-discount columns (type, value, reason, actor, time) to orders and order lines.';
    }

    /** @return list<string> every column this migration adds, per table */
    public static function columns(): array
    {
        return self::COLUMNS;
    }
}
