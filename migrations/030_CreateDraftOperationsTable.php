<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Database\Migrations;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;

/**
 * Draft line operation IDs: `commerce_order_draft_operations`, one row per applied draft
 * add-line or update-line request that carried an `operation_id`
 * ({@see \Glueful\Extensions\Commerce\Orders\DraftOrderService}). Written in the same
 * transaction as the line change, so a refused change records nothing.
 *
 * The record is the operation, not the line: it stays when the line it created or changed is
 * later removed, so a late retry is still recognised. `UNIQUE (tenant_uuid, order_uuid,
 * operation_id)` is the guarantee; the service's row lock only makes the race clean.
 * Children of the draft: deleted with a draft artifact.
 */
final class CreateDraftOperationsTable implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        if ($schema->hasTable('commerce_order_draft_operations')) {
            return;
        }

        $schema->createTable('commerce_order_draft_operations', function ($table): void {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->string('tenant_uuid', 12)->default('');
            $table->string('order_uuid', 12);
            $table->string('operation_id', 64);
            $table->string('kind', 16);
            $table->string('line_uuid', 12)->nullable();
            $table->string('request_fingerprint', 64);
            $table->timestamp('created_at')->default('CURRENT_TIMESTAMP');

            $table->unique(['tenant_uuid', 'order_uuid', 'operation_id']);
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropTableIfExists('commerce_order_draft_operations');
    }

    public function getDescription(): string
    {
        return 'Creates commerce_order_draft_operations, the draft line operation ID ledger.';
    }
}
