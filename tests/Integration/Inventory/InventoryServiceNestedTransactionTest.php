<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferShortageException;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Validation\ValidationException;

/**
 * Spec §7.0 / global constraint "inner savepoints only through StockWriteScope":
 * {@see InventoryService::transfer()} and {@see InventoryService::adjustAt()}
 * called inside a caller's already open `db()->transaction()` must not open a
 * nested framework transaction. The TransactionManager depth stays where the
 * caller left it -- while the work runs and after a business failure has
 * propagated -- and the caller's transaction stays usable.
 */
final class InventoryServiceNestedTransactionTest extends CommerceTestCase
{
    private const A = 'nestvariantA';

    private StockRepository $stock;
    private StockLocationResolver $resolver;
    private StockLocationService $locations;
    private InventoryService $inventory;

    /** @var list<int> manager depth observed at each location lookup inside the work */
    private array $levelsInside = [];

    protected function setUp(): void
    {
        parent::setUp();

        $levels = &$this->levelsInside;
        $repository = new class ($levels) extends StockLocationRepository {
            /** @param list<int> $levels */
            public function __construct(private array &$levels)
            {
            }

            public function find(ApplicationContext $context, string $tenant, string $uuid): ?array
            {
                $this->levels[] = db($context)->getTransactionManager()->getLevel();

                return parent::find($context, $tenant, $uuid);
            }
        };

        $this->resolver = new StockLocationResolver($repository);
        $this->locations = new StockLocationService($repository, $this->resolver, new SentinelTenantResolver());
        $this->stock = new StockRepository(null, $this->resolver);
        $this->inventory = new InventoryService(
            $this->stock,
            new SentinelTenantResolver(),
            locations: $this->resolver,
            transfers: new StockTransferRepository(),
            locationRepository: $repository,
        );
    }

    public function testTransferInsideAnOpenTransactionKeepsTheCallersDepth(): void
    {
        $this->seedTracked(self::A, 3);
        $main = $this->resolver->defaultFor($this->context, '');
        $wh1 = $this->createLocation('WH1');
        $this->levelsInside = [];

        $this->connection->transaction(function () use ($main, $wh1): void {
            self::assertSame(1, $this->level());

            try {
                $this->inventory->transfer(
                    $this->context,
                    $main,
                    $wh1,
                    [['variant_uuid' => self::A, 'quantity' => 5]],
                    'nest-short'
                );
                self::fail('Expected a shortage.');
            } catch (StockTransferShortageException $e) {
                self::assertTrue($e->hasError('lines'));
            }

            // The failure propagated without moving the caller's depth ...
            self::assertSame(1, $this->level());
            self::assertSame([1], $this->depthsInside(), 'the work ran at the caller depth, not in a nested frame');

            // ... and the caller's transaction is still usable for further stock writes.
            $result = $this->inventory->transfer(
                $this->context,
                $main,
                $wh1,
                [['variant_uuid' => self::A, 'quantity' => 2]],
                'nest-ok'
            );
            self::assertFalse($result['replayed']);
            self::assertSame(1, $this->level());
        });

        self::assertSame(0, $this->level());
        self::assertSame([1], $this->depthsInside());
        // Only the successful transfer committed; the short one left no ledger row.
        self::assertSame(
            ['nest-ok'],
            array_column($this->connection->table('commerce_stock_transfers')->get(), 'idempotency_key')
        );
        self::assertSame(1, $this->stock->quantity($this->context, '', self::A, $main));
        self::assertSame(2, $this->stock->quantity($this->context, '', self::A, $wh1));
        self::assertSame(3, $this->stock->quantity($this->context, '', self::A));
    }

    public function testNestedTransferIsUndoneWhenTheCallerRollsBack(): void
    {
        $this->seedTracked(self::A, 3);
        $main = $this->resolver->defaultFor($this->context, '');
        $wh1 = $this->createLocation('WH1');

        try {
            $this->connection->transaction(function () use ($main, $wh1): void {
                $lines = [['variant_uuid' => self::A, 'quantity' => 2]];
                $this->inventory->transfer($this->context, $main, $wh1, $lines, 'nest-rb');
                throw new \DomainException('caller failure');
            });
            self::fail('Expected the caller failure.');
        } catch (\DomainException) {
            self::assertSame(0, $this->level());
        }

        self::assertSame(0, $this->connection->table('commerce_stock_transfers')->count());
        self::assertSame(3, $this->stock->quantity($this->context, '', self::A, $main));
        self::assertSame(0, $this->stock->quantity($this->context, '', self::A, $wh1));
    }

    public function testAdjustAtInsideAnOpenTransactionKeepsTheCallersDepth(): void
    {
        $this->seedTracked(self::A, 3);
        $wh1 = $this->createLocation('WH1');
        $this->levelsInside = [];

        $this->connection->transaction(function () use ($wh1): void {
            self::assertSame(1, $this->level());

            try {
                $this->inventory->adjustAt($this->context, self::A, -1, 'adjustment', null, $wh1);
                self::fail('Expected the location to be short.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('quantity', $e->errors());
            }

            self::assertSame(1, $this->level());
            self::assertSame([1], $this->depthsInside(), 'the work ran at the caller depth, not in a nested frame');

            $result = $this->inventory->adjustAt($this->context, self::A, 4, 'adjustment', null, $wh1);
            self::assertSame(['quantity' => 7, 'location_quantity' => 4, 'location_uuid' => $wh1], $result);
            self::assertSame(1, $this->level());
        });

        self::assertSame(0, $this->level());
        self::assertSame(7, $this->stock->quantity($this->context, '', self::A));
        self::assertSame(4, $this->stock->quantity($this->context, '', self::A, $wh1));
        // The refused adjustment recorded no movement; the accepted one did.
        self::assertSame(
            [4],
            array_map(
                'intval',
                array_column(
                    $this->connection->table('commerce_stock_movements')
                        ->where('location_uuid', '=', $wh1)
                        ->get(),
                    'delta'
                )
            )
        );
    }

    public function testStandaloneCallsStillOwnTheirTransaction(): void
    {
        $this->seedTracked(self::A, 3);
        $main = $this->resolver->defaultFor($this->context, '');
        $wh1 = $this->createLocation('WH1');
        $this->levelsInside = [];

        $this->inventory->transfer($this->context, $main, $wh1, [['variant_uuid' => self::A, 'quantity' => 1]], 'solo');
        $this->inventory->adjustAt($this->context, self::A, 1, 'adjustment', null, $wh1);

        self::assertSame([1], $this->depthsInside(), 'standalone work runs inside its own outermost transaction');
        self::assertSame(0, $this->level());
        self::assertSame(2, $this->stock->quantity($this->context, '', self::A, $wh1));
    }

    /** @return list<int> the distinct depths seen inside the work (fails when nothing was observed) */
    private function depthsInside(): array
    {
        self::assertNotEmpty($this->levelsInside, 'no location lookup observed inside the work');

        return array_values(array_unique($this->levelsInside));
    }

    private function level(): int
    {
        return $this->connection->getTransactionManager()->getLevel();
    }

    private function seedTracked(string $variant, int $quantity): void
    {
        $this->stock->ensureRow($this->context, '', $variant, true);
        $this->stock->increment($this->context, '', $variant, $quantity);
    }

    private function createLocation(string $code): string
    {
        return (string) $this->locations->create($this->context, ['name' => $code, 'code' => $code])['uuid'];
    }
}
