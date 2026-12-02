<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Orders;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Extensions\Commerce\Inventory\StockWriteScope;
use Glueful\Extensions\Commerce\Support\CommerceSettings;

final class OrderNumberGenerator
{
    public function next(ApplicationContext $context, string $tenant): string
    {
        $updated = $this->incrementExisting($context, $tenant);
        if ($updated === 0) {
            $this->createOrIncrement($context, $tenant);
        }

        $row = db($context)->table('commerce_sequences')
            ->where('tenant_uuid', '=', $tenant)
            ->where('name', '=', 'order')
            ->first();
        $value = (int) ($row['value'] ?? 1);
        $format = CommerceSettings::orderNumberFormat($context);

        return str_replace('{seq}', str_pad((string) $value, 6, '0', STR_PAD_LEFT), $format);
    }

    /**
     * The tenant has no sequence row yet: insert it at 1, or, when a concurrent
     * allocator inserted it first, increment theirs.
     *
     * The A13 nested-scope shape (L3: no nested `Connection::transaction()`): the
     * insert runs in an inner {@see StockWriteScope::run()}, so a duplicate is
     * undone at that raw savepoint (on PostgreSQL the enclosing transaction stays
     * usable instead of "current transaction is aborted") and is caught inside the
     * outer `run()`, where the fallback increment runs. Nothing is logged as
     * "Transaction failed", standalone or nested (A27), and a standalone call
     * still runs insert and fallback in one transaction. A violation that is not
     * that duplicate (the fallback then finds no row) is rethrown.
     */
    private function createOrIncrement(ApplicationContext $context, string $tenant): void
    {
        StockWriteScope::run($context, function () use ($context, $tenant): void {
            try {
                StockWriteScope::run($context, function () use ($context, $tenant): void {
                    db($context)->table('commerce_sequences')->insert([
                        'tenant_uuid' => $tenant,
                        'name' => 'order',
                        'value' => 1,
                    ]);
                });
            } catch (ConstraintViolationException $violation) {
                // Parent class on purpose: SQLite reports a duplicate as the bare
                // constraint code (see DraftAttemptRepository). The UPDATE is a current
                // read on every engine, so it finds the winner's committed row.
                if ($this->incrementExisting($context, $tenant) === 0) {
                    throw $violation;
                }
            }
        });
    }

    private function incrementExisting(ApplicationContext $context, string $tenant): int
    {
        return db($context)->table('commerce_sequences')->executeModification(
            <<<'SQL'
UPDATE commerce_sequences
SET value = value + 1
WHERE tenant_uuid = ? AND name = ?
SQL,
            [$tenant, 'order']
        );
    }
}
