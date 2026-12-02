<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Events\EventDispatcher;
use Glueful\Events\EventService;
use Glueful\Events\ListenerProvider;
use Glueful\Extensions\Commerce\Catalog\StorefrontCatalogChangeDispatcher;
use Glueful\Extensions\Commerce\Events\StockTransferred;
use Glueful\Extensions\Commerce\Events\StorefrontCatalogChanged;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferConflictException;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferShortageException;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Validation\ValidationException;

/**
 * Idempotent stock transfers (stock locations spec §6.3, §7.0, §7.6): level-only moves
 * recorded in the `commerce_stock_transfers` ledger so a retry never moves stock twice.
 */
final class StockTransferTest extends CommerceTestCase
{
    private const A = 'trfvariantA01';
    private const B = 'trfvariantB01';

    private StockLocationResolver $resolver;
    private StockLocationService $locations;
    private StockRepository $stock;
    private InventoryService $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        $repository = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($repository);
        $this->locations = new StockLocationService($repository, $this->resolver, new SentinelTenantResolver());
        $this->stock = new StockRepository(new StorefrontCatalogChangeDispatcher(), $this->resolver);
        $this->inventory = new InventoryService(
            $this->stock,
            new SentinelTenantResolver(),
            locations: $this->resolver,
            transfers: new StockTransferRepository(),
        );
    }

    public function testTransferMovesBetweenLocationsAndKeepsTotal(): void
    {
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        $result = $this->inventory->transfer(
            $this->context,
            $main,
            $wh1,
            [['variant_uuid' => self::A, 'quantity' => 4]],
            'key-move-1',
            'REF-1'
        );

        self::assertFalse($result['replayed']);
        self::assertSame($main, $result['transfer']['from_location_uuid']);
        self::assertSame($wh1, $result['transfer']['to_location_uuid']);
        self::assertSame('REF-1', $result['transfer']['reference']);
        self::assertSame(6, $this->stock->quantity($this->context, '', self::A, $main));
        self::assertSame(4, $this->stock->quantity($this->context, '', self::A, $wh1));
        self::assertSame(10, $this->stock->quantity($this->context, '', self::A));

        $uuid = (string) $result['transfer']['uuid'];
        $movements = $this->connection->table('commerce_stock_movements')
            ->where('reference_uuid', '=', $uuid)
            ->orderBy('delta')
            ->get();
        self::assertCount(2, $movements);
        self::assertSame(['transfer_out', -4, $main], [
            $movements[0]['reason'], (int) $movements[0]['delta'], $movements[0]['location_uuid'],
        ]);
        self::assertSame(['transfer_in', 4, $wh1], [
            $movements[1]['reason'], (int) $movements[1]['delta'], $movements[1]['location_uuid'],
        ]);
    }

    public function testShortLineFailsWholeTransferAndWritesNoLedger(): void
    {
        $this->seedTracked(self::A, 10);
        $this->seedTracked(self::B, 2);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        try {
            $this->inventory->transfer($this->context, $main, $wh1, [
                ['variant_uuid' => self::A, 'quantity' => 3],
                ['variant_uuid' => self::B, 'quantity' => 5],
            ], 'key-short');
            self::fail('Expected a shortage.');
        } catch (StockTransferShortageException $e) {
            self::assertInstanceOf(ValidationException::class, $e);
            self::assertTrue($e->hasError('lines'));
            self::assertSame(
                [['variant_uuid' => self::B, 'requested' => 5, 'available' => 2]],
                $e->shortages
            );
        }

        self::assertSame(0, $this->connection->table('commerce_stock_transfers')->count());
        self::assertSame(10, $this->stock->quantity($this->context, '', self::A, $main));
        self::assertSame(0, $this->stock->quantity($this->context, '', self::A, $wh1));
        self::assertSame(0, $this->connection->table('commerce_stock_movements')
            ->whereIn('reason', ['transfer_out', 'transfer_in'])->count());
    }

    public function testShortLineReportsAdoptionAwareAvailableForLegacyVariantAtDefault(): void
    {
        // A pre-release row: total 7, no level rows. Default holds all of it.
        $this->insertRawStock(self::A, 7);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        try {
            $this->inventory->transfer(
                $this->context,
                $main,
                $wh1,
                [['variant_uuid' => self::A, 'quantity' => 9]],
                'key-legacy-short'
            );
            self::fail('Expected a shortage.');
        } catch (StockTransferShortageException $e) {
            self::assertSame(
                [['variant_uuid' => self::A, 'requested' => 9, 'available' => 7]],
                $e->shortages
            );
        }

        // From a non-default source an unadopted variant has nothing.
        try {
            $this->inventory->transfer(
                $this->context,
                $wh1,
                $main,
                [['variant_uuid' => self::A, 'quantity' => 1]],
                'key-legacy-short-2'
            );
            self::fail('Expected a shortage.');
        } catch (StockTransferShortageException $e) {
            self::assertSame(
                [['variant_uuid' => self::A, 'requested' => 1, 'available' => 0]],
                $e->shortages
            );
        }
        self::assertSame(0, $this->connection->table('commerce_stock_transfers')->count());
    }

    /**
     * A2: every short line is reported, each with what the source held when its
     * own move was refused (the locked read inside the move, adoption-aware),
     * and a line that fit is undone with them.
     */
    public function testEveryShortLineIsReportedWithTheLockedAvailable(): void
    {
        $c = 'trfvariantC01';
        $this->insertRawStock(self::A, 7);      // legacy: adopted at MAIN inside the move
        $this->seedTracked(self::B, 2);
        $this->seedTracked($c, 4);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        try {
            $this->inventory->transfer($this->context, $main, $wh1, [
                ['variant_uuid' => $c, 'quantity' => 4],
                ['variant_uuid' => self::B, 'quantity' => 5],
                ['variant_uuid' => self::A, 'quantity' => 9],
            ], 'key-two-short');
            self::fail('Expected a shortage.');
        } catch (StockTransferShortageException $e) {
            self::assertSame(
                [
                    ['variant_uuid' => self::A, 'requested' => 9, 'available' => 7],
                    ['variant_uuid' => self::B, 'requested' => 5, 'available' => 2],
                ],
                $e->shortages
            );
            self::assertTrue($e->hasError('lines'));
        }

        self::assertSame(0, $this->connection->table('commerce_stock_transfers')->count());
        self::assertSame(4, $this->stock->quantity($this->context, '', $c, $main), 'the line that fit was undone');
        self::assertSame(0, $this->stock->quantity($this->context, '', $c, $wh1));
        self::assertSame(2, $this->stock->quantity($this->context, '', self::B, $main));
        self::assertSame([], $this->stock->levels($this->context, '', self::A), 'the adoption was undone too');
    }

    public function testReplayWithSameKeyMovesNothing(): void
    {
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');
        $lines = [['variant_uuid' => self::A, 'quantity' => 4]];

        $first = $this->inventory->transfer($this->context, $main, $wh1, $lines, 'key-replay');
        $second = $this->inventory->transfer($this->context, $main, $wh1, $lines, 'key-replay');

        self::assertFalse($first['replayed']);
        self::assertTrue($second['replayed']);
        self::assertSame($first['transfer']['uuid'], $second['transfer']['uuid']);
        self::assertSame(6, $this->stock->quantity($this->context, '', self::A, $main));
        self::assertSame(4, $this->stock->quantity($this->context, '', self::A, $wh1));
        self::assertSame(2, $this->connection->table('commerce_stock_movements')
            ->where('reference_uuid', '=', $first['transfer']['uuid'])->count());
    }

    public function testSameKeyDifferentBodyIsConflict(): void
    {
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        $this->inventory->transfer(
            $this->context,
            $main,
            $wh1,
            [['variant_uuid' => self::A, 'quantity' => 4]],
            'key-c'
        );

        try {
            $this->inventory->transfer(
                $this->context,
                $main,
                $wh1,
                [['variant_uuid' => self::A, 'quantity' => 5]],
                'key-c'
            );
            self::fail('Expected a conflict.');
        } catch (StockTransferConflictException) {
            // expected
        }
        self::assertSame(6, $this->stock->quantity($this->context, '', self::A, $main));
    }

    public function testDuplicateVariantLinesAreMergedAndOrderInsensitive(): void
    {
        $this->seedTracked(self::A, 10);
        $this->seedTracked(self::B, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        $first = $this->inventory->transfer($this->context, $main, $wh1, [
            ['variant_uuid' => self::A, 'quantity' => 2],
            ['variant_uuid' => self::B, 'quantity' => 1],
            ['variant_uuid' => self::A, 'quantity' => 3],
        ], 'key-merge');

        self::assertSame(5, $this->stock->quantity($this->context, '', self::A, $wh1));
        self::assertSame(
            [['variant_uuid' => self::A, 'quantity' => 5], ['variant_uuid' => self::B, 'quantity' => 1]],
            $first['transfer']['lines']
        );

        $second = $this->inventory->transfer($this->context, $main, $wh1, [
            ['variant_uuid' => self::B, 'quantity' => 1],
            ['variant_uuid' => self::A, 'quantity' => 3],
            ['variant_uuid' => self::A, 'quantity' => 2],
        ], 'key-merge');

        self::assertTrue($second['replayed']);
        self::assertSame(5, $this->stock->quantity($this->context, '', self::A, $wh1));
    }

    /** A3: duplicate lines whose sum would pass PHP_INT_MAX are a 422 on `lines`, never a TypeError. */
    public function testDuplicateLinesSummingPastIntMaxAreAFieldError(): void
    {
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        try {
            $this->inventory->transfer($this->context, $main, $wh1, [
                ['variant_uuid' => self::A, 'quantity' => PHP_INT_MAX],
                ['variant_uuid' => self::A, 'quantity' => 1],
            ], 'key-overflow');
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertSame(['lines' => ['The total quantity of a variant is too large.']], $e->errors());
        }

        // Exactly PHP_INT_MAX is still a valid (here: short) request, not an overflow.
        try {
            $this->inventory->transfer($this->context, $main, $wh1, [
                ['variant_uuid' => self::A, 'quantity' => PHP_INT_MAX - 1],
                ['variant_uuid' => self::A, 'quantity' => 1],
            ], 'key-max');
            self::fail('Expected a shortage.');
        } catch (StockTransferShortageException $e) {
            self::assertSame(
                [['variant_uuid' => self::A, 'requested' => PHP_INT_MAX, 'available' => 10]],
                $e->shortages
            );
        }
        self::assertSame(0, $this->connection->table('commerce_stock_transfers')->count());
        self::assertSame(10, $this->stock->quantity($this->context, '', self::A, $main));
    }

    public function testNegativeDuplicateIsRejectedNotNetted(): void
    {
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        try {
            $this->inventory->transfer($this->context, $main, $wh1, [
                ['variant_uuid' => self::A, 'quantity' => 5],
                ['variant_uuid' => self::A, 'quantity' => -2],
            ], 'key-neg');
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertSame(422, $e->getStatusCode());
            self::assertTrue($e->hasError('lines'));
        }

        self::assertSame(10, $this->stock->quantity($this->context, '', self::A, $main));
        self::assertSame(0, $this->connection->table('commerce_stock_transfers')->count());
    }

    /** @return iterable<string, array{mixed}> */
    public static function badLines(): iterable
    {
        yield 'empty' => [[]];
        yield 'zero quantity' => [[['variant_uuid' => self::A, 'quantity' => 0]]];
        yield 'string quantity' => [[['variant_uuid' => self::A, 'quantity' => '3']]];
        yield 'missing variant' => [[['quantity' => 3]]];
        yield 'empty variant' => [[['variant_uuid' => '', 'quantity' => 3]]];
        yield 'not a list' => [['x' => ['variant_uuid' => self::A, 'quantity' => 3]]];
        yield 'line not array' => [['nope']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badLines')]
    public function testMalformedLinesAreRejected(array $lines): void
    {
        $this->seedTracked(self::A, 10);
        $wh1 = $this->createLocation('WH1');

        try {
            $this->inventory->transfer($this->context, $this->main(), $wh1, $lines, 'key-bad');
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertTrue($e->hasError('lines'));
        }
        self::assertSame(0, $this->connection->table('commerce_stock_transfers')->count());
    }

    public function testRejectsSameLocationAndUntrackedVariant(): void
    {
        $this->seedTracked(self::A, 10);
        $this->stock->ensureRow($this->context, '', self::B, false);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        try {
            $this->inventory->transfer(
                $this->context,
                $main,
                $main,
                [['variant_uuid' => self::A, 'quantity' => 1]],
                'k1'
            );
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertTrue($e->hasError('to'));
        }

        foreach ([self::B, 'trfnostock01'] as $i => $variant) {
            try {
                $this->inventory->transfer(
                    $this->context,
                    $main,
                    $wh1,
                    [['variant_uuid' => $variant, 'quantity' => 1]],
                    'k2' . $i
                );
                self::fail('Expected a validation error.');
            } catch (ValidationException $e) {
                self::assertTrue($e->hasError('lines'));
            }
        }
        self::assertSame(0, $this->connection->table('commerce_stock_transfers')->count());
    }

    /** Ruling R12: an unknown or another tenant's `from`/`to` is a 422 on that field. */
    public function testUnknownOrForeignSourceOrDestinationIsAFieldError(): void
    {
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');
        $foreign = $this->resolver->freshDefaultFor($this->context, 'tenantother1');
        $lines = [['variant_uuid' => self::A, 'quantity' => 1]];

        foreach (
            [
                ['nosuchlocat1', $wh1, 'from'],
                [$foreign, $wh1, 'from'],
                [$main, 'nosuchlocat1', 'to'],
                [$main, $foreign, 'to'],
            ] as $i => [$from, $to, $field]
        ) {
            try {
                $this->inventory->transfer($this->context, $from, $to, $lines, 'key-nf' . $i);
                self::fail('Expected a validation error on ' . $field);
            } catch (ValidationException $e) {
                self::assertSame([$field], array_keys($e->errors()), "case {$i}");
            }
        }
        self::assertSame(0, $this->connection->table('commerce_stock_transfers')->count());
        self::assertSame(
            [['location_uuid' => $main, 'quantity' => 10]],
            $this->stock->levels($this->context, '', self::A)
        );
    }

    public function testArchivedSourceCanBeDrainedButArchivedDestinationRefused(): void
    {
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');
        $this->inventory->transfer(
            $this->context,
            $main,
            $wh1,
            [['variant_uuid' => self::A, 'quantity' => 4]],
            'k-fill'
        );
        $this->archive($wh1);

        $drain = $this->inventory->transfer(
            $this->context,
            $wh1,
            $main,
            [['variant_uuid' => self::A, 'quantity' => 4]],
            'k-drain'
        );
        self::assertFalse($drain['replayed']);
        self::assertSame(0, $this->stock->quantity($this->context, '', self::A, $wh1));
        self::assertSame(10, $this->stock->quantity($this->context, '', self::A, $main));

        try {
            $this->inventory->transfer(
                $this->context,
                $main,
                $wh1,
                [['variant_uuid' => self::A, 'quantity' => 1]],
                'k-into'
            );
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertTrue($e->hasError('to'));
        }
        self::assertSame(2, $this->connection->table('commerce_stock_transfers')->count());
    }

    public function testStockTransferredDispatchedAfterCommitOnly(): void
    {
        $captured = $this->bindEventCapture();
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        try {
            $this->inventory->transfer(
                $this->context,
                $main,
                $wh1,
                [['variant_uuid' => self::A, 'quantity' => 99]],
                'k-ev-fail'
            );
            self::fail('Expected a shortage.');
        } catch (ValidationException) {
            // expected
        }
        self::assertCount(0, $captured->events);

        $result = $this->inventory->transfer(
            $this->context,
            $main,
            $wh1,
            [['variant_uuid' => self::A, 'quantity' => 2]],
            'k-ev-ok',
            'REF-EV'
        );
        self::assertCount(1, $captured->events);
        $payload = $captured->events[0]->payload;
        self::assertSame(
            ['transfer_uuid', 'tenant_uuid', 'from', 'to', 'lines', 'reference'],
            array_keys($payload)
        );
        self::assertSame($result['transfer']['uuid'], $payload['transfer_uuid']);
        self::assertSame('', $payload['tenant_uuid']);
        self::assertSame($main, $payload['from']);
        self::assertSame($wh1, $payload['to']);
        self::assertSame([['variant_uuid' => self::A, 'quantity' => 2]], $payload['lines']);
        self::assertSame('REF-EV', $payload['reference']);

        $this->inventory->transfer(
            $this->context,
            $main,
            $wh1,
            [['variant_uuid' => self::A, 'quantity' => 2]],
            'k-ev-ok',
            'REF-EV'
        );
        self::assertCount(1, $captured->events, 'a replay dispatches nothing');
    }

    public function testTransferDoesNotFireStorefrontStockChanged(): void
    {
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');

        $listeners = new ListenerProvider();
        $changed = new class {
            public int $count = 0;
        };
        $listeners->addListener(
            StorefrontCatalogChanged::class,
            static function (StorefrontCatalogChanged $event) use ($changed): void {
                if ($event->reason === StorefrontCatalogChanged::REASON_STOCK_CHANGED) {
                    $changed->count++;
                }
            }
        );
        $this->bind(EventService::class, new EventService(new EventDispatcher($listeners), $listeners));

        $this->inventory->transfer($this->context, $main, $wh1, [['variant_uuid' => self::A, 'quantity' => 2]], 'k-sc');

        self::assertSame(0, $changed->count);

        // Positive control: the same listener does see a quantity-changing write.
        $this->stock->increment($this->context, '', self::A, 1, $wh1);
        self::assertSame(1, $changed->count, 'the listener is wired: a receipt fires stock.changed');
    }

    /**
     * C3: inside a caller's transaction the transfer's StockTransferred waits for
     * the caller's commit, and a caller rollback (which undoes the transfer)
     * drops it: nothing is dispatched for a transfer that never committed.
     */
    public function testStockTransferredWaitsForTheCallersCommitAndIsDroppedOnRollback(): void
    {
        $captured = $this->bindEventCapture();
        $this->seedTracked(self::A, 10);
        $main = $this->main();
        $wh1 = $this->createLocation('WH1');
        $lines = [['variant_uuid' => self::A, 'quantity' => 2]];

        $this->connection->transaction(function () use ($captured, $main, $wh1, $lines): void {
            $this->inventory->transfer($this->context, $main, $wh1, $lines, 'k-ev-outer-ok');
            self::assertCount(0, $captured->events, 'nothing is dispatched while the caller is still open');
        });
        self::assertCount(1, $captured->events, 'dispatched once the caller committed');

        try {
            $this->connection->transaction(function () use ($main, $wh1, $lines): void {
                $this->inventory->transfer($this->context, $main, $wh1, $lines, 'k-ev-outer-rb');
                throw new \DomainException('caller failure');
            });
            self::fail('Expected the caller failure.');
        } catch (\DomainException) {
            // expected
        }

        self::assertCount(1, $captured->events, 'the rolled-back transfer dispatched nothing');
        self::assertSame(
            ['k-ev-outer-ok'],
            array_column($this->connection->table('commerce_stock_transfers')->get(), 'idempotency_key')
        );
        self::assertSame(2, $this->stock->quantity($this->context, '', self::A, $wh1));
    }

    public function testServerLaneRunsLockingReReadAndTransfer(): void
    {
        $connection = ServerLane::migratedConnection(retry: false);
        $context = ServerLane::context($connection);
        $tenant = 'trfpgtenant1';
        ServerLane::purgeStockTenant($connection, $tenant);

        try {
            $repository = new StockLocationRepository();
            $resolver = new StockLocationResolver($repository);
            $tenants = new class ($tenant) implements CurrentTenantResolver {
                public function __construct(private string $tenant)
                {
                }

                public function tenantUuid(ApplicationContext $context): string
                {
                    return $this->tenant;
                }
            };
            $service = new StockLocationService($repository, $resolver, $tenants);
            $stock = new StockRepository(null, $resolver);
            $transfers = new StockTransferRepository();
            $inventory = new InventoryService($stock, $tenants, locations: $resolver, transfers: $transfers);

            $stock->ensureRow($context, $tenant, 'trfpgvar0001', true);
            $stock->increment($context, $tenant, 'trfpgvar0001', 8);
            $main = $resolver->defaultFor($context, $tenant);
            $wh1 = (string) $service->create($context, ['name' => 'WH1', 'code' => 'WH1'])['uuid'];
            $lines = [['variant_uuid' => 'trfpgvar0001', 'quantity' => 3]];

            $first = $inventory->transfer($context, $main, $wh1, $lines, 'pg-key-1');
            $second = $inventory->transfer($context, $main, $wh1, $lines, 'pg-key-1');
            self::assertTrue($second['replayed']);
            self::assertSame($first['transfer']['uuid'], $second['transfer']['uuid']);
            self::assertSame(5, $stock->quantity($context, $tenant, 'trfpgvar0001', $main));
            self::assertSame(3, $stock->quantity($context, $tenant, 'trfpgvar0001', $wh1));

            // The race path cannot be provoked single-process (the unlocked fast path always
            // finds a committed winner), so run its locking re-read SQL (`FOR UPDATE`)
            // directly inside an open transaction, as the duplicate-key catch does.
            $locked = new \ReflectionMethod($transfers, 'findByKey');
            $connection->getTransactionManager()->begin();
            try {
                $winner = $locked->invoke($transfers, $context, $tenant, 'pg-key-1', true);
                $connection->getTransactionManager()->commit();
            } catch (\Throwable $e) {
                $connection->getTransactionManager()->rollback();
                throw $e;
            }
            self::assertSame($first['transfer']['uuid'], $winner['uuid'] ?? null);

            try {
                $inventory->transfer(
                    $context,
                    $main,
                    $wh1,
                    [['variant_uuid' => 'trfpgvar0001', 'quantity' => 1]],
                    'pg-key-1'
                );
                self::fail('Expected a conflict.');
            } catch (StockTransferConflictException) {
                // expected
            }
        } finally {
            ServerLane::purgeStockTenant($connection, $tenant);
        }
    }

    // --- fixtures ---------------------------------------------------------

    private function seedTracked(string $variant, int $quantity): void
    {
        $this->stock->ensureRow($this->context, '', $variant, true);
        $this->stock->increment($this->context, '', $variant, $quantity);
    }

    private function main(): string
    {
        return $this->resolver->defaultFor($this->context, '');
    }

    private function createLocation(string $code): string
    {
        return (string) $this->locations->create($this->context, ['name' => $code, 'code' => $code])['uuid'];
    }

    private function archive(string $uuid): void
    {
        $this->connection->table('commerce_stock_locations')
            ->where('uuid', '=', $uuid)
            ->update(['status' => 'archived']);
    }

    /** A stock row as written before levels existed. */
    private function insertRawStock(string $variantUuid, int $quantity): void
    {
        $this->connection->table('commerce_stock')->insert([
            'uuid' => 'raw' . substr($variantUuid, -9),
            'tenant_uuid' => '',
            'variant_uuid' => $variantUuid,
            'quantity' => $quantity,
            'tracked' => true,
        ]);
    }

    /** @return object{events: list<StockTransferred>} */
    private function bindEventCapture(): object
    {
        $capture = new class {
            /** @var list<StockTransferred> */
            public array $events = [];
        };
        $listeners = new ListenerProvider();
        $eventService = new EventService(new EventDispatcher($listeners), $listeners);
        $eventService->addListener(StockTransferred::class, function (StockTransferred $e) use ($capture): void {
            $capture->events[] = $e;
        });
        $this->bind(EventService::class, $eventService);

        return $capture;
    }
}
