<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory\Locations;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Extensions\Commerce\Inventory\StockWriteScope;
use Glueful\Helpers\Utils;
use Glueful\Http\Exceptions\Client\NotFoundException;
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

    public function defaultFor(ApplicationContext $context, string $tenant): string
    {
        return $this->freshDefaultFor($context, $tenant);
    }

    /** Always reads the database; kept as a distinct name for adoption callers. */
    public function freshDefaultFor(ApplicationContext $context, string $tenant): string
    {
        $existing = $this->locations->findDefault($context, $tenant);
        if ($existing !== null) {
            return (string) $existing['uuid'];
        }

        $uuid = Utils::generateNanoID();
        $now = db($context)->getDriver()->formatDateTime();

        try {
            StockWriteScope::run($context, function () use ($context, $tenant, $uuid, $now): void {
                $this->locations->insert($context, [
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
                ]);
            });

            return $uuid;
        } catch (ConstraintViolationException $violation) {
            // Parent class on purpose: SQLite reports a duplicate as the bare
            // constraint code (see DraftAttemptRepository). The savepoint is
            // already rolled back; the concurrent winner is the default.
            $winner = $this->locations->findDefault($context, $tenant, forUpdate: true);
            if ($winner === null) {
                throw $violation;
            }

            return (string) $winner['uuid'];
        }
    }

    /**
     * `null` resolves to the default; an unknown or foreign uuid is a 404; an
     * archived location is a validation error on `$field`.
     */
    public function resolveActive(
        ApplicationContext $context,
        string $tenant,
        ?string $locationUuid,
        string $field = 'location_uuid',
    ): string {
        if ($locationUuid === null) {
            return $this->defaultFor($context, $tenant);
        }

        $row = $this->locations->find($context, $tenant, $locationUuid);
        if ($row === null) {
            throw new NotFoundException('Stock location not found.');
        }
        if (($row['status'] ?? '') !== 'active') {
            throw ValidationException::forField($field, 'Location is archived.');
        }

        return (string) $row['uuid'];
    }

    /** Restock target: a null, unknown or archived line location falls back to the default. */
    public function restockDestination(ApplicationContext $context, string $tenant, ?string $lineLocationUuid): string
    {
        if ($lineLocationUuid !== null) {
            $row = $this->locations->find($context, $tenant, $lineLocationUuid);
            if ($row !== null && ($row['status'] ?? '') === 'active') {
                return (string) $row['uuid'];
            }
        }

        return $this->defaultFor($context, $tenant);
    }
}
