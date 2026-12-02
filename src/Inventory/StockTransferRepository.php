<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Exceptions\ConstraintViolationException;

/**
 * Owns ALL access to `commerce_stock_transfers`, the transfer idempotency
 * ledger (stock locations spec §6.3). UNIQUE `(tenant_uuid, idempotency_key)`
 * is the sole key authority.
 *
 * `claimOrReplay()` follows {@see \Glueful\Extensions\Commerce\Orders\DraftAttemptRepository}'s
 * return contract and catch rules, but the insert is savepoint-guarded through
 * {@see StockWriteScope} (never a nested `db()->transaction()`, spec §7.0), and
 * the winner re-read is a LOCKING read (`FOR UPDATE` on pgsql/mysql only; SQLite
 * serializes writers).
 *
 * Catch target: the PARENT {@see ConstraintViolationException}, because SQLite
 * reports a duplicate key as the bare constraint code (see
 * DraftAttemptRepository's docblock). The real discriminator is the winner
 * re-read: no row under this key means an unrelated constraint failure, so the
 * original exception is rethrown rather than misreported as a replay.
 */
final class StockTransferRepository
{
    private const TABLE = 'commerce_stock_transfers';

    /**
     * @param array{
     *     uuid: string,
     *     from_location_uuid: string,
     *     to_location_uuid: string,
     *     lines: list<array{variant_uuid: string, quantity: int}>,
     *     reference: string|null
     * } $row
     * @return array{state: 'fresh'|'replay'|'mismatch', transfer: array<string,mixed>}
     */
    public function claimOrReplay(
        ApplicationContext $context,
        string $tenant,
        string $idempotencyKey,
        string $requestHash,
        array $row
    ): array {
        $existing = $this->findByKey($context, $tenant, $idempotencyKey, false);
        if ($existing !== null) {
            return $this->resolve($existing, $requestHash);
        }

        // Outer scope around an inner, savepoint-guarded insert (the A13 shape): a
        // duplicate is undone at the inner savepoint and the locking re-read runs inside
        // the outer scope, so a standalone call commits normally (no "Transaction
        // failed" log, the re-read inside a transaction) and a nested one leaves the
        // caller's transaction usable.
        /** @var array{state: 'fresh'|'replay'|'mismatch', transfer: array<string,mixed>}|null $raced */
        $raced = StockWriteScope::run($context, function () use (
            $context,
            $tenant,
            $idempotencyKey,
            $requestHash,
            $row
        ): ?array {
            try {
                StockWriteScope::run($context, function () use (
                    $context,
                    $tenant,
                    $idempotencyKey,
                    $requestHash,
                    $row
                ): void {
                    db($context)->table(self::TABLE)->insert([
                        'uuid' => $row['uuid'],
                        'tenant_uuid' => $tenant,
                        'idempotency_key' => $idempotencyKey,
                        'request_hash' => $requestHash,
                        'from_location_uuid' => $row['from_location_uuid'],
                        'to_location_uuid' => $row['to_location_uuid'],
                        'lines' => json_encode($row['lines'], JSON_THROW_ON_ERROR),
                        'reference' => $row['reference'],
                    ]);
                });
            } catch (ConstraintViolationException $e) {
                // A concurrent claim for this (tenant, key) won the race. The inner
                // savepoint is already rolled back; re-read the winner with a locking read.
                $winner = $this->findByKey($context, $tenant, $idempotencyKey, true);
                if ($winner === null) {
                    throw $e;
                }

                return $this->resolve($winner, $requestHash);
            }

            return null;
        });
        if ($raced !== null) {
            return $raced;
        }

        $fresh = $this->findByKey($context, $tenant, $idempotencyKey, false);
        if ($fresh === null) {
            throw new \RuntimeException(self::TABLE . ' insert reported success but the row cannot be found.');
        }

        return ['state' => 'fresh', 'transfer' => $fresh];
    }

    /** @return array<string,mixed>|null */
    public function find(ApplicationContext $context, string $tenant, string $uuid): ?array
    {
        $row = db($context)->table(self::TABLE)
            ->where('tenant_uuid', '=', $tenant)
            ->where('uuid', '=', $uuid)
            ->first();

        return $row === null ? null : $this->decode($row);
    }

    /** @return array<string,mixed>|null */
    private function findByKey(
        ApplicationContext $context,
        string $tenant,
        string $idempotencyKey,
        bool $forUpdate
    ): ?array {
        $lock = $forUpdate && in_array(db($context)->getDriverName(), ['pgsql', 'mysql'], true)
            ? ' FOR UPDATE'
            : '';

        $row = db($context)->table(self::TABLE)->executeRawFirst(
            'SELECT * FROM ' . self::TABLE . " WHERE tenant_uuid = ? AND idempotency_key = ?{$lock}",
            [$tenant, $idempotencyKey]
        );

        return $row === null ? null : $this->decode($row);
    }

    /**
     * @param array<string,mixed> $existing
     * @return array{state: 'replay'|'mismatch', transfer: array<string,mixed>}
     */
    private function resolve(array $existing, string $requestHash): array
    {
        $matches = hash_equals((string) $existing['request_hash'], $requestHash);

        return ['state' => $matches ? 'replay' : 'mismatch', 'transfer' => $existing];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function decode(array $row): array
    {
        if (is_string($row['lines'] ?? null)) {
            $decoded = json_decode($row['lines'], true);
            $row['lines'] = is_array($decoded) ? $decoded : [];
        }

        return $row;
    }
}
