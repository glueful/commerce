<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Database\Migrations;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Database\Schema\Interfaces\TableBuilderInterface;

/**
 * Tax-inclusive prices (design §6): `commerce_orders.prices_include_tax`, the tax mode an
 * order's totals were computed in, frozen in the same write as `tax_total`. A business can
 * switch modes, so every later reader (projections, invoices, marketplace allocation) needs
 * to know which formula produced a given order.
 *
 * NOT NULL, default false: every existing order was priced tax-exclusive, which is exactly
 * what it reads as. Guarded, so a re-run converges.
 */
final class AddOrderPricesIncludeTax implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasColumn('commerce_orders', 'prices_include_tax')) {
            return;
        }

        $schema->alterTable('commerce_orders', static function (TableBuilderInterface $t): void {
            $t->boolean('prices_include_tax')->notNull()->default(false);
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('commerce_orders') && $schema->hasColumn('commerce_orders', 'prices_include_tax')) {
            $schema->alterTable('commerce_orders', static function (TableBuilderInterface $t): void {
                $t->dropColumn('prices_include_tax');
            });
        }
    }

    public function getDescription(): string
    {
        return 'Adds commerce_orders.prices_include_tax, the tax mode each order was priced in.';
    }
}
