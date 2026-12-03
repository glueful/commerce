<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Database\Migrations;

use Glueful\Database\Migrations\MigrationInterface;
use Glueful\Database\Schema\Interfaces\SchemaBuilderInterface;
use Glueful\Helpers\Utils;

/**
 * Multi-location stock (design spec §6.1-§6.4, §9): `commerce_stock_locations`,
 * `commerce_stock_levels` (per-location quantity under the `commerce_stock` total),
 * `commerce_stock_transfers` (idempotency ledger), plus three nullable
 * `location_uuid`/`stock_location_uuid` columns on movements, orders and order lines.
 *
 * `default_marker` is `1` on a tenant's default location and NULL otherwise; the unique
 * `(tenant_uuid, default_marker)` index enforces at most one default per tenant because NULLs
 * are distinct on SQLite/PostgreSQL/MySQL (the same technique migration 022 relies on for
 * `order_number`). The column is a `smallint`: the builder has no `smallInteger()` helper, but
 * `addColumn($name, 'smallInteger')` is supported by every driver's generator.
 *
 * BACKFILL: every tenant that has a `commerce_stock` row or a finalized order (the sentinel `''`
 * included) gets a default location (`MAIN`/`Main`/`store`), then tracked stock totals are copied
 * into default levels, and existing movements and finalized orders/their lines are stamped with
 * their tenant's default. Exact, not approximate: before this migration there was only one place.
 * An order is finalized when it has an `order_number`: that is allocated only by finalization or
 * storefront checkout. Draft orders (and drafts canceled before finalizing, which have no number)
 * and their lines are NOT stamped: an unstamped draft keeps meaning "claim from whatever is the
 * default at finalize" (ruling R13). Location uuids are minted in PHP per
 * tenant (the tenant count is small); everything else is set-based. Every step is guarded
 * (missing default / variant with no level row at ANY location / NULL stamp only) so a re-run
 * converges and never duplicates, overwrites or re-adds a balance a variant already holds
 * elsewhere.
 *
 * MySQL: the level backfill uses `RAND()` inside `INSERT ... SELECT`, which is unsafe for
 * statement-based replication; replicated setups need `binlog_format=ROW` (the MySQL 8 default).
 *
 * No foreign keys, matching the rest of the commerce schema.
 */
final class CreateStockLocations implements MigrationInterface
{
    public function up(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('commerce_stock_locations')) {
            $schema->createTable('commerce_stock_locations', function ($table): void {
                $table->bigInteger('id')->primary()->autoIncrement();
                $table->string('uuid', 12);
                $table->string('tenant_uuid', 12)->default('');
                $table->string('name', 120);
                $table->string('code', 32);
                // store|warehouse|other -- informational, no behavior in Commerce.
                $table->string('kind', 16);
                $table->json('address')->nullable();
                // active|archived
                $table->string('status', 16);
                // 1 on the tenant's default location, NULL otherwise (NULLs are distinct).
                $table->addColumn('default_marker', 'smallInteger')->nullable();
                $table->integer('revision')->default(0);
                $table->timestamp('created_at')->default('CURRENT_TIMESTAMP');
                $table->timestamp('updated_at')->nullable();

                $table->unique('uuid');
                $table->unique(['tenant_uuid', 'code']);
                $table->unique(['tenant_uuid', 'default_marker']);
            });
        }

        if (!$schema->hasTable('commerce_stock_levels')) {
            $schema->createTable('commerce_stock_levels', function ($table): void {
                $table->bigInteger('id')->primary()->autoIncrement();
                $table->string('uuid', 12);
                $table->string('tenant_uuid', 12)->default('');
                $table->string('variant_uuid', 12);
                $table->string('location_uuid', 12);
                $table->bigInteger('quantity')->notNull()->default(0);
                $table->timestamp('created_at')->default('CURRENT_TIMESTAMP');
                $table->timestamp('updated_at')->nullable();

                $table->unique('uuid');
                // Named explicitly: the generated name is 67 characters, over MySQL's 64.
                $table->unique(
                    ['tenant_uuid', 'variant_uuid', 'location_uuid'],
                    'commerce_stock_levels_tenant_variant_location_unique'
                );
                $table->index(['tenant_uuid', 'location_uuid']);
            });
        }

        if (!$schema->hasTable('commerce_stock_transfers')) {
            $schema->createTable('commerce_stock_transfers', function ($table): void {
                $table->bigInteger('id')->primary()->autoIncrement();
                $table->string('uuid', 12);
                $table->string('tenant_uuid', 12)->default('');
                $table->string('idempotency_key', 64);
                $table->string('request_hash', 64);
                $table->string('from_location_uuid', 12);
                $table->string('to_location_uuid', 12);
                $table->json('lines');
                $table->string('reference', 64)->nullable();
                $table->timestamp('created_at')->default('CURRENT_TIMESTAMP');

                $table->unique('uuid');
                $table->unique(['tenant_uuid', 'idempotency_key']);
            });
        }

        $needsColumn = [
            ['commerce_stock_movements', 'location_uuid'],
            ['commerce_orders', 'stock_location_uuid'],
            ['commerce_order_lines', 'stock_location_uuid'],
        ];
        foreach ($needsColumn as [$table, $column]) {
            if (!$schema->hasColumn($table, $column)) {
                $schema->alterTable($table, function ($t) use ($column): void {
                    $t->string($column, 12)->nullable();
                });
            }
        }

        $this->backfill($schema);
    }

    /**
     * Rollback destroys every location, level and transfer record. `commerce_stock.quantity`
     * stays the authoritative total, so single-location behavior is preserved; per-location
     * split and transfer history are the honest loss.
     */
    public function down(SchemaBuilderInterface $schema): void
    {
        foreach (
            [
                ['commerce_order_lines', 'stock_location_uuid'],
                ['commerce_orders', 'stock_location_uuid'],
                ['commerce_stock_movements', 'location_uuid'],
            ] as [$table, $column]
        ) {
            if ($schema->hasTable($table) && $schema->hasColumn($table, $column)) {
                $schema->alterTable($table, function ($t) use ($column): void {
                    $t->dropColumn($column);
                });
            }
        }

        $schema->dropTableIfExists('commerce_stock_transfers');
        $schema->dropTableIfExists('commerce_stock_levels');
        $schema->dropTableIfExists('commerce_stock_locations');
    }

    public function getDescription(): string
    {
        return 'Creates stock locations, per-location stock levels and the transfer idempotency ledger, '
            . 'adds location stamps to movements/orders/order lines, and backfills a default MAIN location per tenant.';
    }

    private function backfill(SchemaBuilderInterface $schema): void
    {
        $pdo = $schema->getConnection()->getPDO();
        $driver = $schema->getConnection()->getDriverName();

        // Finalized orders (numbered, not drafts) count too: a tenant with orders but no stock
        // rows still needs a default to stamp them with. The predicate is inlined on purpose: a
        // migration must not depend on src/ code that can change later. Drafts are excluded
        // (ruling R13; see Glueful\Extensions\Commerce\Orders\OrderScope::excludeDraftsSql()),
        // and so are drafts canceled before finalizing, which never got an order number.
        $finalized = "status <> 'draft' AND order_number IS NOT NULL";

        $tenants = $pdo->query(
            'SELECT tenant_uuid FROM commerce_stock UNION '
            . "SELECT tenant_uuid FROM commerce_orders WHERE {$finalized}"
        )->fetchAll(\PDO::FETCH_COLUMN);

        $find = $pdo->prepare(
            'SELECT uuid FROM commerce_stock_locations WHERE tenant_uuid = ? AND default_marker = ?'
        );
        $insert = $pdo->prepare(
            'INSERT INTO commerce_stock_locations '
            . '(uuid, tenant_uuid, name, code, kind, status, default_marker, revision) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );

        // Distinct per-row level uuids, minted by the database (12 chars, matching generateNanoID()).
        $levelUuid = match ($driver) {
            'pgsql' => "substr(md5(random()::text || s.id::text), 1, 12)",
            'mysql' => "substr(md5(concat(rand(), s.id)), 1, 12)",
            default => "lower(hex(randomblob(6)))",
        };
        $levels = $pdo->prepare(
            "INSERT INTO commerce_stock_levels (uuid, tenant_uuid, variant_uuid, location_uuid, quantity) "
            . "SELECT {$levelUuid}, s.tenant_uuid, s.variant_uuid, ?, s.quantity FROM commerce_stock s "
            . "WHERE s.tenant_uuid = ? AND s.tracked = ? AND NOT EXISTS ("
            . "SELECT 1 FROM commerce_stock_levels l WHERE l.tenant_uuid = s.tenant_uuid "
            . "AND l.variant_uuid = s.variant_uuid)"
        );
        $movements = $pdo->prepare(
            'UPDATE commerce_stock_movements SET location_uuid = ? WHERE tenant_uuid = ? AND location_uuid IS NULL'
        );
        $orders = $pdo->prepare(
            'UPDATE commerce_orders SET stock_location_uuid = ? WHERE tenant_uuid = ? AND stock_location_uuid IS NULL '
            . "AND {$finalized}"
        );
        $lines = $pdo->prepare(
            'UPDATE commerce_order_lines SET stock_location_uuid = ? WHERE stock_location_uuid IS NULL '
            . "AND order_uuid IN (SELECT uuid FROM commerce_orders WHERE tenant_uuid = ? AND {$finalized})"
        );

        foreach ($tenants as $tenant) {
            $tenant = (string) $tenant;

            $find->execute([$tenant, 1]);
            $location = $find->fetchColumn();
            if ($location === false) {
                $location = Utils::generateNanoID();
                $insert->execute([$location, $tenant, 'Main', 'MAIN', 'store', 'active', 1, 0]);
            }
            $location = (string) $location;

            $levels->bindValue(1, $location);
            $levels->bindValue(2, $tenant);
            $levels->bindValue(3, true, \PDO::PARAM_BOOL);
            $levels->execute();

            $movements->execute([$location, $tenant]);
            $orders->execute([$location, $tenant]);
            $lines->execute([$location, $tenant]);
        }
    }
}
