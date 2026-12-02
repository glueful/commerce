<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory\Locations;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockWriteScope;
use Glueful\Helpers\Utils;
use Glueful\Validation\ValidationException;

/**
 * Default-location resolution (stock locations spec §7.2). The default is
 * created lazily (name "Main", code `MAIN`, kind `store`) with a
 * savepoint-guarded insert relying on the `(tenant_uuid, default_marker)`
 * unique; on a duplicate the winner is re-read with a locking read. Nothing is
 * memoised: the resolver is a shared singleton and the default can change
 * (makeDefault) while a long-lived process keeps running.
 */
final class StockLocationResolver
{
    public function __construct(private StockLocationRepository $locations)
    {
    }

    /**
     * The tenant default, by a plain (non-locking) read; created lazily when the
     * tenant has none. No memo (ruling R5): every call reads the database.
     */
    public function defaultFor(ApplicationContext $context, string $tenant): string
    {
        return (string) $this->resolveDefault($context, $tenant, false)['uuid'];
    }

    /**
     * The default as a write that adopts or receives at it must see it (spec
     * §7.3 step 4, §7.6; ruling R20): adoption, a `null`-location receipt
     * ({@see self::resolveReceipt()}), a restock that falls back to the default,
     * and a `null`-location adjustment. Unlike {@see self::defaultFor()} it reads
     * the default row with a SHARED lock (` FOR SHARE` on pgsql,
     * ` LOCK IN SHARE MODE` on mysql; see StockLocationRepository::LOCK_SHARE):
     * - a current read: on MySQL REPEATABLE READ a plain read would return the
     *   transaction's first snapshot, i.e. possibly a default a committed
     *   makeDefault already replaced; on PostgreSQL READ COMMITTED a plain read
     *   is fresh but protects nothing after it;
     * - held to commit, so a concurrent makeDefault (which takes the default row
     *   `FOR UPDATE`) waits for the writer and the default cannot move, nor be
     *   archived, while the writer is in flight: a second share-locked read in
     *   the same transaction returns the same row;
     * - shared, so writers at the default do not block one another (adopters of
     *   the same variant already serialize on its total row).
     * Falls back to the same lazy creation. Still no memo.
     */
    public function freshDefaultFor(ApplicationContext $context, string $tenant): string
    {
        return (string) $this->resolveDefault($context, $tenant, true)['uuid'];
    }

    /**
     * The default location row (lazily created when the tenant has none).
     *
     * @return array<string,mixed>
     */
    private function resolveDefault(ApplicationContext $context, string $tenant, bool $shared): array
    {
        $existing = $shared
            ? $this->locations->findDefaultForShare($context, $tenant)
            : $this->locations->findDefault($context, $tenant);
        if ($existing !== null) {
            return $existing;
        }

        $uuid = Utils::generateNanoID();
        $now = db($context)->getDriver()->formatDateTime();

        // Outer scope around an inner, savepoint-guarded insert: a duplicate is undone
        // at the inner savepoint and the re-read runs inside the outer scope, so a
        // standalone call commits normally (no "Transaction failed" log) and a nested
        // one leaves the caller's transaction usable.
        $row = [
            'uuid' => $uuid,
            'tenant_uuid' => $tenant,
            'name' => 'Main',
            'code' => 'MAIN',
            'kind' => 'store',
            'status' => 'active',
            'default_marker' => 1,
            'revision' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        /** @var array<string,mixed> */
        return StockWriteScope::run($context, function () use ($context, $tenant, $row, $shared): array {
            try {
                StockWriteScope::run($context, function () use ($context, $row): void {
                    $this->locations->insert($context, $row);
                });

                return $row;
            } catch (ConstraintViolationException $violation) {
                // Parent class on purpose: SQLite reports a duplicate as the bare
                // constraint code (see DraftAttemptRepository). The inner savepoint is
                // already rolled back; the concurrent winner is the default. Adoption
                // keeps its shared lock here too, so concurrent adopters still do not block.
                $winner = $shared
                    ? $this->locations->findDefaultForShare($context, $tenant)
                    : $this->locations->findDefault($context, $tenant, forUpdate: true);
                if ($winner === null) {
                    throw $violation;
                }

                return $winner;
            }
        });
    }

    /**
     * Resolves a location reference taken from a REQUEST BODY field: `null`
     * resolves to the default; an unknown or foreign uuid, and an archived
     * location, are validation errors on `$field` (422).
     *
     * Unknown/foreign is deliberately a field-level 422, not the
     * NotFoundException the implementation plan named: ruling R12 follows the
     * house precedent for body references (`user_uuid` is a field 422) before
     * the API contract freezes at 1.15.0. Path-parameter lookups
     * (`/locations/{uuid}`, `/stock/transfers/{uuid}`) do not come through here
     * and stay 404.
     */
    public function resolveActive(
        ApplicationContext $context,
        string $tenant,
        ?string $locationUuid,
        string $field = 'location_uuid',
    ): string {
        return $this->resolve($context, $tenant, $locationUuid, $field, false);
    }

    /**
     * {@see self::resolveActive()} for a RECEIPT (stock arriving at the
     * location: increment, adjust up, transfer-in), with the same errors. An
     * explicit location is read with a SHARED lock
     * ({@see StockLocationRepository::findForShare()}), held to commit (spec
     * §7.6, A9):
     * - a concurrent archive takes the row `FOR UPDATE` before its "holds no
     *   stock" check, so it waits for this receipt to commit and then sees the
     *   stock (and refuses);
     * - a receipt that waited on an archive's lock reads the archived row (a
     *   current read) and is refused;
     * - shared, so receipts at one location never block one another.
     * So stock never lands on an archived location. A `null` location resolves
     * to the default with the same shared lock ({@see self::freshDefaultFor()},
     * ruling R20) and is checked active under it: a concurrent makeDefault
     * waits for this receipt, so the default can neither move away from it nor
     * then be archived (archive refuses the default) while the receipt is in
     * flight, and on MySQL REPEATABLE READ the read is current, never an older
     * snapshot's default.
     *
     * Call it inside the receipt's transaction (a {@see StockWriteScope::run()}),
     * so the lock lasts until the stock is written and committed.
     */
    public function resolveReceipt(
        ApplicationContext $context,
        string $tenant,
        ?string $locationUuid,
        string $field = 'location_uuid',
    ): string {
        return $this->resolve($context, $tenant, $locationUuid, $field, true);
    }

    /**
     * Restock target: a null, unknown or archived line location falls back to
     * the default. A restock is a receipt: an explicit line location is read
     * with the shared lock {@see self::resolveReceipt()} takes, so it cannot be
     * archived under the restock; if it already is, the stock goes to the
     * default, which is read with that shared lock too and checked active under
     * it, exactly as a `null`-location receipt (R20, R4).
     *
     * @throws ValidationException on `location_uuid` if the default is archived
     *         (unreachable while archive refuses the default)
     */
    public function restockDestination(ApplicationContext $context, string $tenant, ?string $lineLocationUuid): string
    {
        if ($lineLocationUuid !== null) {
            $row = $this->locations->findForShare($context, $tenant, $lineLocationUuid);
            if ($row !== null && ($row['status'] ?? '') === 'active') {
                return (string) $row['uuid'];
            }
        }

        return $this->activeDefaultForReceipt($context, $tenant, 'location_uuid');
    }

    /**
     * A location STORED on a record (a draft's `stock_location_uuid`), resolved
     * for a claim with ONE plain read: `null` resolves to the default; an
     * archived location is a 422 on `$field`, as in {@see self::resolveActive()}.
     * A stored location that no longer exists at all returns null: the caller
     * decides what that means (it is not an error in a field the request sent).
     */
    public function resolveStored(
        ApplicationContext $context,
        string $tenant,
        ?string $storedUuid,
        string $field,
    ): ?string {
        if ($storedUuid === null) {
            return $this->defaultFor($context, $tenant);
        }

        $row = $this->locations->find($context, $tenant, $storedUuid);
        if ($row === null) {
            return null;
        }
        if (($row['status'] ?? '') !== 'active') {
            throw ValidationException::forField($field, 'Location is archived.');
        }

        return (string) $row['uuid'];
    }

    /**
     * The default for a receipt: read with the shared lock
     * ({@see self::freshDefaultFor()}) and checked active under it (R20).
     */
    private function activeDefaultForReceipt(ApplicationContext $context, string $tenant, string $field): string
    {
        $row = $this->resolveDefault($context, $tenant, true);
        if (($row['status'] ?? '') !== 'active') {
            // Unreachable while archive refuses the default; checked under the lock anyway.
            throw ValidationException::forField($field, 'Location is archived.');
        }

        return (string) $row['uuid'];
    }

    private function resolve(
        ApplicationContext $context,
        string $tenant,
        ?string $locationUuid,
        string $field,
        bool $receipt,
    ): string {
        if ($locationUuid === null) {
            return $receipt
                ? $this->activeDefaultForReceipt($context, $tenant, $field)
                : $this->defaultFor($context, $tenant);
        }

        $row = $receipt
            ? $this->locations->findForShare($context, $tenant, $locationUuid)
            : $this->locations->find($context, $tenant, $locationUuid);
        if ($row === null) {
            throw ValidationException::forField($field, 'Unknown stock location.');
        }
        if (($row['status'] ?? '') !== 'active') {
            throw ValidationException::forField($field, 'Location is archived.');
        }

        return (string) $row['uuid'];
    }
}
