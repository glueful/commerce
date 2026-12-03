<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory\Locations;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Extensions\Commerce\Inventory\StockWriteScope;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Helpers\Utils;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Glueful\Validation\ValidationException;

/**
 * Location CRUD and lifecycle (stock locations spec §6.1). Every mutation is
 * revision-guarded; a stale revision or refused archive throws
 * {@see StockLocationConflictException} (409), an unknown or foreign location
 * a {@see NotFoundException} (404).
 */
final class StockLocationService
{
    private const KINDS = ['store', 'warehouse', 'other'];

    public function __construct(
        private StockLocationRepository $locations,
        private StockLocationResolver $resolver,
        private CurrentTenantResolver $tenants,
    ) {
    }

    /**
     * @param array<string,mixed> $input name, code, kind?, address?
     * @return array<string,mixed>
     */
    public function create(ApplicationContext $context, array $input): array
    {
        $tenant = $this->tenants->tenantUuid($context);
        $fields = $this->validated($input, requireAll: true);

        // A tenant's first location is always the default, never the one being created.
        $this->resolver->defaultFor($context, $tenant);

        $uuid = Utils::generateNanoID();
        $now = db($context)->getDriver()->formatDateTime();

        StockWriteScope::run($context, function () use ($context, $tenant, $uuid, $now, $fields): void {
            // Inner scope: a constraint failure is undone at its savepoint, so the
            // confirming re-read below runs in a usable transaction (PostgreSQL too).
            StockWriteScope::runCatchingDuplicate(
                $context,
                function () use ($context, $tenant, $uuid, $now, $fields): void {
                    $this->locations->insert($context, $fields + [
                        'uuid' => $uuid,
                        'tenant_uuid' => $tenant,
                        'status' => 'active',
                        'default_marker' => null,
                        'revision' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                },
                fn (ConstraintViolationException $violation) => $this->refuseIfCodeTaken(
                    $context,
                    $tenant,
                    $uuid,
                    (string) $fields['code'],
                    $violation
                )
            );
        });

        return $this->require($context, $tenant, $uuid);
    }

    /**
     * @param array<string,mixed> $input any of name, code, kind, address
     * @return array<string,mixed>
     */
    public function update(ApplicationContext $context, string $uuid, int $revision, array $input): array
    {
        $tenant = $this->tenants->tenantUuid($context);
        $this->require($context, $tenant, $uuid);
        $changes = $this->validated($input, requireAll: false);

        StockWriteScope::run($context, function () use ($context, $tenant, $uuid, $revision, $changes): void {
            /** @var bool $claimed */
            $claimed = StockWriteScope::runCatchingDuplicate(
                $context,
                fn (): bool => $this->locations->updateGuarded($context, $tenant, $uuid, $revision, $changes),
                function (ConstraintViolationException $violation) use ($context, $tenant, $uuid, $changes): never {
                    if (!isset($changes['code'])) {
                        throw $violation;
                    }
                    $this->refuseIfCodeTaken($context, $tenant, $uuid, (string) $changes['code'], $violation);
                }
            );
            if (!$claimed) {
                StockWriteScope::refuse(
                    new StockLocationConflictException('Stock location was modified by another request.')
                );
            }
        });

        return $this->require($context, $tenant, $uuid);
    }

    /**
     * Moves the default marker: clear the old, set the new, in one guarded unit.
     * It locks the target, then the current default, `FOR UPDATE`, so it waits
     * for any in-flight adoption holding the default with a shared lock
     * ({@see StockLocationResolver::freshDefaultFor()}) and for in-flight
     * receipts holding either row with one
     * ({@see StockLocationResolver::resolveReceipt()}). It locks location rows
     * only and never waits on a stock or level row; it does hold the target
     * while it waits for the current default (spec §7.6 lists the resulting
     * retryable deadlock window).
     *
     * @return array<string,mixed>
     */
    public function makeDefault(ApplicationContext $context, string $uuid): array
    {
        $tenant = $this->tenants->tenantUuid($context);
        $this->moveDefaultMarker($context, $tenant, $uuid);

        return $this->require($context, $tenant, $uuid);
    }

    private function moveDefaultMarker(ApplicationContext $context, string $tenant, string $uuid): void
    {
        StockWriteScope::run($context, function () use ($context, $tenant, $uuid): void {
            $target = $this->locations->findForUpdate($context, $tenant, $uuid)
                ?? StockWriteScope::refuse(new NotFoundException('Stock location not found.'));
            if (($target['status'] ?? '') !== 'active') {
                StockWriteScope::refuse(ValidationException::forField('location_uuid', 'Location is archived.'));
            }
            if ((int) ($target['default_marker'] ?? 0) === 1) {
                return;
            }

            $current = $this->locations->findDefault($context, $tenant, forUpdate: true);
            $currentUuid = $current === null ? null : (string) $current['uuid'];

            // Inner scope: a constraint failure is undone at its savepoint, so the
            // re-read below runs in a usable transaction (PostgreSQL included).
            StockWriteScope::runCatchingDuplicate(
                $context,
                function () use ($context, $tenant, $uuid, $target, $current): void {
                    if (
                        $current !== null
                        && !$this->locations->updateGuarded(
                            $context,
                            $tenant,
                            (string) $current['uuid'],
                            (int) $current['revision'],
                            ['default_marker' => null]
                        )
                    ) {
                        StockWriteScope::refuse(
                            new StockLocationConflictException('Stock location was modified by another request.')
                        );
                    }
                    if (
                        !$this->locations->updateGuarded(
                            $context,
                            $tenant,
                            $uuid,
                            (int) $target['revision'],
                            ['default_marker' => 1]
                        )
                    ) {
                        StockWriteScope::refuse(
                            new StockLocationConflictException('Stock location was modified by another request.')
                        );
                    }
                },
                function (ConstraintViolationException $violation) use ($context, $tenant, $currentUuid): never {
                    // Confirm the duplicate: only another default appearing since our locked
                    // read (e.g. a concurrent lazy creation when the tenant had none) collides
                    // on the default-marker index. Anything else propagates unchanged.
                    $winner = $this->locations->findDefault($context, $tenant, forUpdate: true);
                    if ($winner === null || (string) $winner['uuid'] === $currentUuid) {
                        throw $violation;
                    }

                    StockWriteScope::refuse(
                        new StockLocationConflictException('Stock location was modified by another request.')
                    );
                }
            );
        });
    }

    /**
     * Archives a location that is not the default and holds no stock. The row is
     * locked `FOR UPDATE` BEFORE the "holds no stock" check, so it waits for every
     * in-flight receipt at this location (each holds the row with a shared lock
     * until commit, {@see StockLocationResolver::resolveReceipt()}) and its SUM
     * then sees their stock; a receipt that starts while the archive holds the
     * row waits and then reads it archived. Stock never lands on an archived
     * location (spec §7.6). It locks this location row only and never waits on a
     * stock or level row (the SUM is a plain read).
     *
     * On MySQL REPEATABLE READ that plain SUM is answered from the snapshot taken
     * at the transaction's FIRST plain read. Run standalone (its own
     * transaction, as the admin endpoint does) the SUM is that first read, taken
     * after the lock wait, so it sees every receipt that committed before. Inside
     * a caller's transaction that already read plainly it would sum an older
     * snapshot and could archive a location holding stock, so archive refuses to
     * run inside an open transaction at all (a \LogicException, every engine; A17).
     * (PostgreSQL READ COMMITTED takes a snapshot per statement.) A locking SUM
     * was rejected: PostgreSQL refuses `FOR SHARE` with an aggregate, and on MySQL
     * it would make archive wait on every in-flight claim at the location while
     * holding the location row, a new deadlock cycle (a claim at L followed by a
     * receipt at L in one transaction), plus next-key locks over the index range.
     *
     * @return array<string,mixed>
     * @throws \LogicException when a transaction is already open
     */
    public function archive(ApplicationContext $context, string $uuid): array
    {
        if (db($context)->getTransactionManager()->isActive()) {
            throw new \LogicException(
                'Archiving a stock location must be its own transaction: its "holds no stock" check is a '
                    . 'plain read, which inside an open transaction may see an older snapshot.'
            );
        }

        $tenant = $this->tenants->tenantUuid($context);

        StockWriteScope::run($context, function () use ($context, $tenant, $uuid): void {
            $row = $this->locations->findForUpdate($context, $tenant, $uuid)
                ?? StockWriteScope::refuse(new NotFoundException('Stock location not found.'));
            if (($row['status'] ?? '') === 'archived') {
                return;
            }
            if ((int) ($row['default_marker'] ?? 0) === 1) {
                StockWriteScope::refuse(new StockLocationConflictException('The default location cannot be archived.'));
            }
            if ($this->locations->unitsHeld($context, $tenant, $uuid) !== 0) {
                StockWriteScope::refuse(
                    new StockLocationConflictException('A location holding stock cannot be archived.')
                );
            }
            if (
                !$this->locations->updateGuarded(
                    $context,
                    $tenant,
                    $uuid,
                    (int) $row['revision'],
                    ['status' => 'archived']
                )
            ) {
                StockWriteScope::refuse(
                    new StockLocationConflictException('Stock location was modified by another request.')
                );
            }
        });

        return $this->require($context, $tenant, $uuid);
    }

    /** @return array<string,mixed> */
    public function unarchive(ApplicationContext $context, string $uuid): array
    {
        $tenant = $this->tenants->tenantUuid($context);

        StockWriteScope::run($context, function () use ($context, $tenant, $uuid): void {
            $row = $this->locations->findForUpdate($context, $tenant, $uuid)
                ?? StockWriteScope::refuse(new NotFoundException('Stock location not found.'));
            if (($row['status'] ?? '') === 'active') {
                return;
            }
            if (
                !$this->locations->updateGuarded(
                    $context,
                    $tenant,
                    $uuid,
                    (int) $row['revision'],
                    ['status' => 'active']
                )
            ) {
                StockWriteScope::refuse(
                    new StockLocationConflictException('Stock location was modified by another request.')
                );
            }
        });

        return $this->require($context, $tenant, $uuid);
    }

    /**
     * A11-style confirmation for create/update (A20): a constraint violation is
     * "Code is already in use." (422) only when ANOTHER location of the tenant
     * now holds `$code` (a shared locking read, so it is current on MySQL
     * REPEATABLE READ too). Anything else (a NOT NULL failure, say: SQLite
     * reports every constraint failure as the parent class) propagates
     * unchanged. Runs inside the work's `run()`, after the failed write was
     * undone at its inner savepoint.
     *
     * Locks (R6): the shared read takes S(holder) on the location holding the
     * code. Nothing else is held at that point: create took no lock before its
     * insert, and update's X(L) from the failed UPDATE was taken after the inner
     * savepoint, which releases it on rollback (PostgreSQL by definition; InnoDB
     * measured on 5.7 and 8.0, see UntrackedDecrementLockTest). S(holder) only
     * waits for a writer of the holder row (update, archive, makeDefault of
     * it), none of which waits for this transaction, so it adds no cycle; it
     * holds S(holder) until the refusal's rollback. Were InnoDB to keep X(L), the
     * only cycle would be update(L = default) vs makeDefault(holder) holding
     * X(holder) and waiting for X(L): detected, retryable, and replayed by the
     * outermost frame (update and create run standalone).
     */
    private function refuseIfCodeTaken(
        ApplicationContext $context,
        string $tenant,
        string $uuid,
        string $code,
        ConstraintViolationException $violation,
    ): never {
        $holder = $this->locations->findByCodeForShare($context, $tenant, $code);
        if ($holder === null || (string) $holder['uuid'] === $uuid) {
            throw $violation;
        }

        StockWriteScope::refuse(ValidationException::forField('code', 'Code is already in use.'));
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function validated(array $input, bool $requireAll): array
    {
        $fields = [];

        if ($requireAll || array_key_exists('name', $input)) {
            $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
            if ($name === '' || mb_strlen($name) > 120) {
                throw ValidationException::forField('name', 'Name is required (max 120 characters).');
            }
            $fields['name'] = $name;
        }

        if ($requireAll || array_key_exists('code', $input)) {
            $code = is_string($input['code'] ?? null) ? strtoupper(trim($input['code'])) : '';
            if (preg_match('/^[A-Z0-9_-]{1,32}$/', $code) !== 1) {
                throw ValidationException::forField('code', 'Code must be 1-32 characters of A-Z, 0-9, _ or -.');
            }
            $fields['code'] = $code;
        }

        if (array_key_exists('kind', $input) || $requireAll) {
            $kind = $input['kind'] ?? 'store';
            if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
                throw ValidationException::forField('kind', 'Kind must be store, warehouse or other.');
            }
            $fields['kind'] = $kind;
        }

        if (array_key_exists('address', $input)) {
            if ($input['address'] !== null && !is_array($input['address'])) {
                throw ValidationException::forField('address', 'Address must be an object.');
            }
            $fields['address'] = $input['address'];
        }

        return $fields;
    }

    /** @return array<string,mixed> */
    private function require(ApplicationContext $context, string $tenant, string $uuid): array
    {
        return $this->locations->find($context, $tenant, $uuid)
            ?? throw new NotFoundException('Stock location not found.');
    }
}
