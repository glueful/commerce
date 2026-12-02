<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Database\Exceptions\NotNullConstraintViolationException;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationConflictException;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Glueful\Validation\ValidationException;

final class StockLocationServiceTest extends CommerceTestCase
{
    private StockLocationRepository $locations;
    private StockLocationResolver $resolver;
    private StockLocationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->locations = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($this->locations);
        $this->service = new StockLocationService($this->locations, $this->resolver, new SentinelTenantResolver());
    }

    public function testDefaultIsCreatedLazilyOnce(): void
    {
        $first = $this->resolver->defaultFor($this->context, '');
        $second = $this->resolver->defaultFor($this->context, '');

        self::assertSame($first, $second);
        $rows = $this->connection->table('commerce_stock_locations')->get();
        self::assertCount(1, $rows);
        self::assertSame('MAIN', $rows[0]['code']);
        self::assertSame('Main', $rows[0]['name']);
        self::assertSame('store', $rows[0]['kind']);
        self::assertSame(1, (int) $rows[0]['default_marker']);
    }

    public function testDefaultRecoversWhenAnotherWriterWonTheInsert(): void
    {
        $winner = $this->resolver->freshDefaultFor($this->context, '');

        // The first (unlocked) read misses the winner, so the insert hits the unique
        // index and the catch branch re-reads with a lock.
        $blind = new class extends StockLocationRepository {
            public int $lockedReads = 0;
            private bool $missed = false;

            public function findDefault(
                \Glueful\Bootstrap\ApplicationContext $context,
                string $tenant,
                bool $forUpdate = false
            ): ?array {
                if (!$forUpdate && !$this->missed) {
                    $this->missed = true;

                    return null;
                }
                $this->lockedReads += $forUpdate ? 1 : 0;

                return parent::findDefault($context, $tenant, $forUpdate);
            }
        };

        $resolved = (new StockLocationResolver($blind))->defaultFor($this->context, '');

        self::assertSame($winner, $resolved);
        self::assertSame(1, $blind->lockedReads);
        self::assertCount(1, $this->connection->table('commerce_stock_locations')->get());
    }

    public function testMakeDefaultConflictsWhenARacingWriterHoldsTheDefault(): void
    {
        $this->resolver->defaultFor($this->context, '');
        $target = $this->service->create($this->context, ['name' => 'Hub', 'code' => 'HUB']);

        // Its locked read of the default misses it (as if the racing default committed
        // just after that read), so it skips the clear and the marker write hits the
        // unique; the confirming re-read then sees the racing default.
        $blind = new class extends StockLocationRepository {
            private bool $missed = false;

            public function findDefault(
                \Glueful\Bootstrap\ApplicationContext $context,
                string $tenant,
                bool $forUpdate = false
            ): ?array {
                if (!$this->missed) {
                    $this->missed = true;

                    return null;
                }

                return parent::findDefault($context, $tenant, $forUpdate);
            }
        };
        $service = new StockLocationService($blind, $this->resolver, new SentinelTenantResolver());

        try {
            $service->makeDefault($this->context, $target['uuid']);
            self::fail('Expected conflict.');
        } catch (StockLocationConflictException) {
            self::assertNull($this->locations->find($this->context, '', $target['uuid'])['default_marker']);
        }
    }

    /**
     * A11: only a collision on the default-marker index, confirmed by re-reading
     * another default, is a 409. Any other constraint failure during the marker
     * write propagates unchanged, and the marker move is undone.
     */
    public function testMakeDefaultLetsANonDefaultConstraintFailurePropagate(): void
    {
        $main = $this->resolver->defaultFor($this->context, '');
        $target = $this->service->create($this->context, ['name' => 'Hub', 'code' => 'HUB']);

        $failing = new class extends StockLocationRepository {
            public function updateGuarded(
                \Glueful\Bootstrap\ApplicationContext $context,
                string $tenant,
                string $uuid,
                int $revision,
                array $changes,
            ): bool {
                if (($changes['default_marker'] ?? null) === 1) {
                    throw new NotNullConstraintViolationException(
                        'NOT NULL constraint failed: commerce_stock_locations.updated_at'
                    );
                }

                return parent::updateGuarded($context, $tenant, $uuid, $revision, $changes);
            }
        };
        $service = new StockLocationService($failing, $this->resolver, new SentinelTenantResolver());

        try {
            $service->makeDefault($this->context, $target['uuid']);
            self::fail('Expected the constraint failure.');
        } catch (StockLocationConflictException) {
            self::fail('A non-default constraint failure must not be reported as a 409 conflict.');
        } catch (NotNullConstraintViolationException $e) {
            self::assertStringContainsString('NOT NULL', $e->getMessage());
        }

        // The clear of MAIN's marker was undone with the failed write.
        self::assertSame(1, (int) $this->locations->find($this->context, '', $main)['default_marker']);
        self::assertNull($this->locations->find($this->context, '', $target['uuid'])['default_marker']);
    }

    /**
     * A17: archive's "holds no stock" SUM is a plain read; inside an open
     * transaction MySQL REPEATABLE READ may answer it from an older snapshot
     * and archive a location that holds stock. So archive refuses to run inside
     * an open transaction at all, on every engine, before reading anything.
     */
    public function testArchiveRefusesToRunInsideAnOpenTransaction(): void
    {
        $this->resolver->defaultFor($this->context, '');
        $empty = $this->service->create($this->context, ['name' => 'Empty', 'code' => 'EMPTY']);
        $manager = $this->connection->getTransactionManager();

        $manager->begin();
        try {
            $this->service->archive($this->context, $empty['uuid']);
            self::fail('Expected archive to refuse the open transaction.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('own transaction', $e->getMessage());
        } finally {
            $manager->rollback();
        }

        self::assertSame('active', $this->locations->find($this->context, '', $empty['uuid'])['status']);
        self::assertSame('archived', $this->service->archive($this->context, $empty['uuid'])['status']);
    }

    /**
     * A20: create/update map a constraint violation to "Code is already in
     * use." only when a re-read finds ANOTHER location holding the code. A
     * different failure (here NOT NULL, which SQLite reports as the same parent
     * class) propagates unchanged; a real collision is still the 422.
     */
    public function testCreateAndUpdateReportOnlyAConfirmedCodeCollision(): void
    {
        $this->resolver->defaultFor($this->context, '');
        $hub = $this->service->create($this->context, ['name' => 'Hub', 'code' => 'HUB']);

        $failing = new class extends StockLocationRepository {
            public function insert(\Glueful\Bootstrap\ApplicationContext $context, array $row): void
            {
                throw new NotNullConstraintViolationException(
                    'NOT NULL constraint failed: commerce_stock_locations.name'
                );
            }

            public function updateGuarded(
                \Glueful\Bootstrap\ApplicationContext $context,
                string $tenant,
                string $uuid,
                int $revision,
                array $changes,
            ): bool {
                throw new NotNullConstraintViolationException(
                    'NOT NULL constraint failed: commerce_stock_locations.name'
                );
            }
        };
        $service = new StockLocationService($failing, $this->resolver, new SentinelTenantResolver());

        foreach (
            [
                'create' => fn () => $service->create($this->context, ['name' => 'New', 'code' => 'NEWC']),
                'update' => fn () => $service->update($this->context, $hub['uuid'], 0, ['code' => 'NEWC']),
            ] as $call => $attempt
        ) {
            try {
                $attempt();
                self::fail("{$call}: expected the constraint failure.");
            } catch (ValidationException) {
                self::fail("{$call}: a non-code constraint failure must not be reported as a code collision.");
            } catch (NotNullConstraintViolationException $e) {
                self::assertStringContainsString('NOT NULL', $e->getMessage());
            }
        }

        // A real collision is still the field error, on create and on update.
        $depot = $this->service->create($this->context, ['name' => 'Depot', 'code' => 'DEPOT']);
        foreach (
            [
                fn () => $this->service->create($this->context, ['name' => 'Again', 'code' => 'HUB']),
                fn () => $this->service->update($this->context, $depot['uuid'], 0, ['code' => 'HUB']),
            ] as $collide
        ) {
            try {
                $collide();
                self::fail('Expected the code collision.');
            } catch (ValidationException $e) {
                self::assertSame(['code' => ['Code is already in use.']], $e->errors());
            }
        }
        self::assertSame('DEPOT', $this->locations->find($this->context, '', $depot['uuid'])['code']);
    }

    public function testCreateRejectsBadKindAndNonStringFields(): void
    {
        foreach (
            [
                ['name' => 'X', 'code' => 'OKK', 'kind' => 'depot'],
                ['name' => 'X', 'code' => 'OKK', 'kind' => ['store']],
                ['name' => ['x'], 'code' => 'OKK'],
                ['name' => 'X', 'code' => ['OKK']],
            ] as $input
        ) {
            try {
                $this->service->create($this->context, $input);
                self::fail('Invalid input accepted.');
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
    }

    public function testMakeDefaultRejectsArchivedAndUnknownTargets(): void
    {
        $archived = $this->service->create($this->context, ['name' => 'Old', 'code' => 'OLD']);
        $this->service->archive($this->context, $archived['uuid']);

        try {
            $this->service->makeDefault($this->context, $archived['uuid']);
            self::fail('Archived made default.');
        } catch (ValidationException) {
            self::assertNull($this->locations->find($this->context, '', $archived['uuid'])['default_marker']);
        }

        $this->expectException(NotFoundException::class);
        $this->service->makeDefault($this->context, 'unknown00000');
    }

    public function testServiceTreatsAnotherTenantsLocationAsNotFound(): void
    {
        $foreign = $this->resolver->freshDefaultFor($this->context, 'tenantother1');

        foreach (
            [
                fn () => $this->service->update($this->context, $foreign, 0, ['name' => 'X']),
                fn () => $this->service->archive($this->context, $foreign),
                fn () => $this->service->unarchive($this->context, $foreign),
                fn () => $this->service->makeDefault($this->context, $foreign),
            ] as $call
        ) {
            try {
                $call();
                self::fail('Foreign location reachable.');
            } catch (NotFoundException) {
                self::assertTrue(true);
            }
        }
    }

    public function testCreateNormalisesCodeAndRejectsCaseDuplicate(): void
    {
        $created = $this->service->create($this->context, ['name' => 'Warehouse 1', 'code' => ' wh1 ']);

        self::assertSame('WH1', $created['code']);
        self::assertNull($created['default_marker']);
        self::assertSame('active', $created['status']);

        try {
            $this->service->create($this->context, ['name' => 'Again', 'code' => 'WH1']);
            self::fail('Duplicate code accepted.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('code', $e->errors());
        }

        // The failed insert must not have left the connection unusable.
        self::assertSame('WH1', $this->locations->find($this->context, '', $created['uuid'])['code']);
    }

    public function testCreateRejectsBadCodeAndKind(): void
    {
        $this->expectException(ValidationException::class);
        $this->service->create($this->context, ['name' => 'X', 'code' => 'no spaces']);
    }

    public function testFirstCreatedLocationIsNotTheDefault(): void
    {
        $created = $this->service->create($this->context, ['name' => 'Shop', 'code' => 'SHOP']);

        self::assertNull($created['default_marker']);
        self::assertNotSame($created['uuid'], $this->resolver->defaultFor($this->context, ''));
    }

    public function testUpdateIsRevisionGuarded(): void
    {
        $created = $this->service->create($this->context, ['name' => 'Old', 'code' => 'UPD']);

        $updated = $this->service->update($this->context, $created['uuid'], 0, [
            'name' => 'New',
            'address' => ['city' => 'Accra'],
        ]);
        self::assertSame('New', $updated['name']);
        self::assertSame(1, (int) $updated['revision']);
        self::assertSame(['city' => 'Accra'], $updated['address']);

        $this->expectException(StockLocationConflictException::class);
        $this->service->update($this->context, $created['uuid'], 0, ['name' => 'Stale']);
    }

    public function testUpdateUnknownLocationIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->service->update($this->context, 'nope00000000', 0, ['name' => 'X']);
    }

    public function testMakeDefaultMovesTheMarker(): void
    {
        $old = $this->resolver->defaultFor($this->context, '');
        $new = $this->service->create($this->context, ['name' => 'Hub', 'code' => 'HUB']);
        self::assertSame($old, $this->resolver->defaultFor($this->context, ''));

        $result = $this->service->makeDefault($this->context, $new['uuid']);

        self::assertSame(1, (int) $result['default_marker']);
        self::assertNull($this->locations->find($this->context, '', $old)['default_marker']);
        self::assertSame($new['uuid'], $this->resolver->defaultFor($this->context, ''));
    }

    public function testArchiveRefusesDefaultAndStockedLocations(): void
    {
        $default = $this->resolver->defaultFor($this->context, '');
        try {
            $this->service->archive($this->context, $default);
            self::fail('Default archived.');
        } catch (StockLocationConflictException) {
            self::assertSame('active', $this->locations->find($this->context, '', $default)['status']);
        }

        $stocked = $this->service->create($this->context, ['name' => 'Stocked', 'code' => 'STK']);
        $this->seedLevel($stocked['uuid'], 3);
        try {
            $this->service->archive($this->context, $stocked['uuid']);
            self::fail('Stocked location archived.');
        } catch (StockLocationConflictException) {
            self::assertSame('active', $this->locations->find($this->context, '', $stocked['uuid'])['status']);
        }

        $empty = $this->service->create($this->context, ['name' => 'Empty', 'code' => 'EMP']);
        self::assertSame('archived', $this->service->archive($this->context, $empty['uuid'])['status']);
    }

    public function testUnarchiveRestoresActive(): void
    {
        $created = $this->service->create($this->context, ['name' => 'Temp', 'code' => 'TMP']);
        $this->service->archive($this->context, $created['uuid']);

        self::assertSame('active', $this->service->unarchive($this->context, $created['uuid'])['status']);
    }

    public function testUnitsHeldSumsLevelsAtTheLocation(): void
    {
        $a = $this->service->create($this->context, ['name' => 'A', 'code' => 'AAA']);
        $b = $this->service->create($this->context, ['name' => 'B', 'code' => 'BBB']);
        $this->seedLevel($a['uuid'], 3, 'var000000001');
        $this->seedLevel($a['uuid'], 4, 'var000000002');
        $this->seedLevel($b['uuid'], 9, 'var000000001');

        self::assertSame(7, $this->locations->unitsHeld($this->context, '', $a['uuid']));
        self::assertSame(9, $this->locations->unitsHeld($this->context, '', $b['uuid']));
        self::assertSame(0, $this->locations->unitsHeld($this->context, '', 'none00000000'));
    }

    public function testPaginateFiltersByStatus(): void
    {
        $this->resolver->defaultFor($this->context, '');
        $gone = $this->service->create($this->context, ['name' => 'Gone', 'code' => 'GON']);
        $this->service->archive($this->context, $gone['uuid']);

        self::assertSame(2, $this->locations->paginate($this->context, '', null, 1, 10)['total']);
        $active = $this->locations->paginate($this->context, '', 'active', 1, 10);
        self::assertSame(1, $active['total']);
        self::assertSame('MAIN', $active['items'][0]['code']);
    }

    public function testResolveActiveRejectsArchivedAndForeignLocations(): void
    {
        $default = $this->resolver->defaultFor($this->context, '');
        self::assertSame($default, $this->resolver->resolveActive($this->context, '', null));

        $archived = $this->service->create($this->context, ['name' => 'Old', 'code' => 'OLD']);
        $this->service->archive($this->context, $archived['uuid']);
        try {
            $this->resolver->resolveActive($this->context, '', $archived['uuid']);
            self::fail('Archived accepted.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('location_uuid', $e->errors());
        }

        // Ruling R12: unknown and foreign are body-field errors on the given field (422).
        $foreign = $this->resolver->freshDefaultFor($this->context, 'tenantother1');
        foreach ([$foreign, 'nosuchlocat1'] as $bad) {
            try {
                $this->resolver->resolveActive($this->context, '', $bad, 'to');
                self::fail('Unknown or foreign location accepted: ' . $bad);
            } catch (ValidationException $e) {
                self::assertSame(['to'], array_keys($e->errors()), $bad);
            }
        }
    }

    public function testRestockDestinationFallsBackToDefaultForArchived(): void
    {
        $default = $this->resolver->defaultFor($this->context, '');
        $live = $this->service->create($this->context, ['name' => 'Live', 'code' => 'LIV']);
        $dead = $this->service->create($this->context, ['name' => 'Dead', 'code' => 'DED']);
        $this->service->archive($this->context, $dead['uuid']);

        self::assertSame($live['uuid'], $this->resolver->restockDestination($this->context, '', $live['uuid']));
        self::assertSame($default, $this->resolver->restockDestination($this->context, '', $dead['uuid']));
        self::assertSame($default, $this->resolver->restockDestination($this->context, '', 'unknown00000'));
        self::assertSame($default, $this->resolver->restockDestination($this->context, '', null));
    }

    private function seedLevel(string $locationUuid, int $quantity, string $variant = 'var000000001'): void
    {
        $now = $this->connection->getDriver()->formatDateTime();
        $this->connection->table('commerce_stock_levels')->insert([
            'uuid' => substr(md5($locationUuid . $variant), 0, 12),
            'tenant_uuid' => '',
            'variant_uuid' => $variant,
            'location_uuid' => $locationUuid,
            'quantity' => $quantity,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
