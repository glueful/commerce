<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Database\Migrations;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Database\Schema\Interfaces\TableBuilderInterface;

/**
 * Per-line restock: `commerce_refund_lines.restock`, whether completing the refund puts that
 * line's quantity back into stock. Before this migration restock was refund-wide
 * (`commerce_refunds.restocked`), so every existing line is backfilled to its parent refund's
 * flag; from here on `commerce_refunds.restocked` means "this refund restocked at least one
 * line".
 *
 * NOT NULL, default false. Guarded per column, and the backfill only runs in the same up()
 * that adds the column, so a re-run never overwrites per-line values written after it.
 */
final class AddRefundLineRestock implements MigrationInterface
{
    private const COLUMNS = ['restock'];

    public function up(SchemaBuilderInterface $schema): void
    {
        foreach (self::COLUMNS as $column) {
            if ($schema->hasColumn('commerce_refund_lines', $column)) {
                continue;
            }
            $add = static function (TableBuilderInterface $t) use ($column): void {
                $t->boolean($column)->notNull()->default(false);
            };
            $schema->alterTable('commerce_refund_lines', $add);

            $this->backfill($schema);
        }
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        foreach (array_reverse(self::COLUMNS) as $column) {
            if (!$schema->hasTable('commerce_refund_lines') || !$schema->hasColumn('commerce_refund_lines', $column)) {
                continue;
            }
            $drop = static function (TableBuilderInterface $t) use ($column): void {
                $t->dropColumn($column);
            };
            $schema->alterTable('commerce_refund_lines', $drop);
        }
    }

    public function getDescription(): string
    {
        return 'Adds commerce_refund_lines.restock (per-line restock), backfilled from commerce_refunds.restocked.';
    }

    /** @return list<string> the columns this migration adds */
    public static function columns(): array
    {
        return self::COLUMNS;
    }

    /** Copies each restocked refund's flag onto its lines; booleans are bound, never literals. */
    private function backfill(SchemaBuilderInterface $schema): void
    {
        $statement = $schema->getConnection()->getPDO()->prepare(
            'UPDATE commerce_refund_lines SET restock = ? '
            . 'WHERE refund_uuid IN (SELECT uuid FROM commerce_refunds WHERE restocked = ?)'
        );
        $statement->bindValue(1, true, \PDO::PARAM_BOOL);
        $statement->bindValue(2, true, \PDO::PARAM_BOOL);
        $statement->execute();
    }
}
