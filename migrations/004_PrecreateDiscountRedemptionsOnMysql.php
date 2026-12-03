<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Database\Migrations;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;

/**
 * MySQL only: creates `commerce_discount_redemptions` ahead of migration 005, with its buyer
 * unique index named explicitly (`commerce_discount_redemptions_buyer_unique`).
 *
 * 005 lets the builder generate that index's name, which is 72 characters, over MySQL's
 * 64-character identifier limit, so 005 failed on MySQL. 005 is released and must stay byte for
 * byte as shipped (the framework's schema readiness compares every receipt's checksum with the
 * shipped file), so the fix lives here instead: this file sorts after
 * `004_CreateCommerceOrderTables.php` and before `005_...`, and 005's `hasTable` guard then skips
 * the table on MySQL. On PostgreSQL and SQLite it does nothing, so those engines keep the
 * generated name (PostgreSQL truncates it to 63 characters) that every existing install has; on
 * an existing install it runs once as a no-op and gets its own receipt.
 *
 * The columns are exactly 005's.
 */
final class PrecreateDiscountRedemptionsOnMysql implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        if ($schema->getConnection()->getDriverName() !== 'mysql') {
            return;
        }
        if ($schema->hasTable('commerce_discount_redemptions')) {
            return;
        }

        $schema->createTable('commerce_discount_redemptions', function ($table): void {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->string('uuid', 12);
            $table->string('tenant_uuid', 12)->default('');
            $table->string('discount_uuid', 12);
            $table->string('order_uuid', 12);
            $table->string('buyer_identity', 255);
            $table->string('buyer_key', 255);
            $table->timestamp('created_at')->default('CURRENT_TIMESTAMP');

            $table->unique('uuid');
            $table->unique(
                ['tenant_uuid', 'discount_uuid', 'buyer_key'],
                'commerce_discount_redemptions_buyer_unique'
            );
        });
    }

    /**
     * Nothing: the table belongs to 005, whose `down()` drops it (rollback runs 005's first).
     * Dropping it here could destroy redemptions 005 still owns.
     */
    public function down(SchemaBuilderInterface $schema): void
    {
    }

    public function getDescription(): string
    {
        return 'Creates commerce_discount_redemptions on MySQL with a buyer unique index name within its limit.';
    }
}
