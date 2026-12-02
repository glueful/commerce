<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationConflictException;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferConflictException;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferShortageException;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\TransactionLogSpy;
use Glueful\Http\Exceptions\Client\NotFoundException;
use Glueful\Validation\ValidationException;

/**
 * A1 / A13: business refusals and handled duplicate keys in stock code are
 * not transaction failures. Called standalone (each call owns its outermost
 * framework transaction), none of them may make the TransactionManager log
 * "Transaction failed" (or anything else) at error level, and every refusal
 * still reaches the caller as the same exception, with nothing written.
 */
final class StockRefusalLoggingTest extends CommerceTestCase
{
    private const A = 'reflogvarA01';

    private StockLocationRepository $repository;
    private StockLocationResolver $resolver;
    private StockLocationService $locations;
    private StockRepository $stock;
    private InventoryService $inventory;
    private TransactionLogSpy $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($this->repository);
        $this->locations = new StockLocationService($this->repository, $this->resolver, new SentinelTenantResolver());
        $this->stock = new StockRepository(null, $this->resolver);
        $this->inventory = new InventoryService(
            $this->stock,
            new SentinelTenantResolver(),
            locations: $this->resolver,
            transfers: new StockTransferRepository(),
            locationRepository: $this->repository,
        );
        $this->log = TransactionLogSpy::attach($this->connection);
    }

    /**
     * A13: ensureRow() runs outside any transaction, so createLevel() is the
     * outermost scope. A level row already present at the default makes its
     * insert a duplicate; that is undone at the inner savepoint and the
     * standalone transaction commits normally.
     */
    public function testStandaloneDuplicateLevelInsertIsNotLogged(): void
    {
        $main = $this->main();
        $this->connection->table('commerce_stock_levels')->insert([
            'uuid' => 'reflogpre001',
            'tenant_uuid' => '',
            'variant_uuid' => self::A,
            'location_uuid' => $main,
            'quantity' => 0,
            'created_at' => '2026-12-01 00:00:00',
            'updated_at' => '2026-12-01 00:00:00',
        ]);
        $this->log->records = [];

        $this->stock->ensureRow($this->context, '', self::A, true);

        $this->assertNothingLogged();
        self::assertTrue($this->stock->isTracked($this->context, '', self::A), 'the stock row committed');
        self::assertSame([['location_uuid' => $main, 'quantity' => 0]], $this->stock->levels($this->context, '', self::A));
        self::assertSame(0, $this->connection->getTransactionManager()->getLevel());
    }

    /**
     * A13: a standalone lazy default creation that loses the insert race (its
     * plain read missed the winner) re-reads the winner inside its own outer
     * scope and commits normally.
     */
    public function testStandaloneDuplicateDefaultCreationIsNotLogged(): void
    {
        $winner = $this->main();
        $blind = new class extends StockLocationRepository {
            private bool $missed = false;

            public function findDefault(ApplicationContext $context, string $tenant, bool $forUpdate = false): ?array
            {
                if (!$forUpdate && !$this->missed) {
                    $this->missed = true;

                    return null;
                }

                return parent::findDefault($context, $tenant, $forUpdate);
            }
        };
        $this->log->records = [];

        self::assertSame($winner, (new StockLocationResolver($blind))->defaultFor($this->context, ''));

        $this->assertNothingLogged();
        self::assertSame(1, $this->connection->table('commerce_stock_locations')->count());
        self::assertSame(0, $this->connection->getTransactionManager()->getLevel());
    }

    private function assertNothingLogged(): void
    {
        self::assertSame([], $this->log->errors(), 'nothing is logged at error level');
        self::assertSame(
            [],
            array_values(array_filter(
                $this->log->records,
                static fn (array $record): bool => $record['message'] === 'Transaction failed'
            ))
        );
    }

    /** @param callable(): mixed $call */
    private function capture(callable $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    private function seed(int $quantity): void
    {
        $this->stock->ensureRow($this->context, '', self::A, true);
        $this->stock->increment($this->context, '', self::A, $quantity);
        $this->stock->recordMovement($this->context, '', self::A, $quantity, 'seed');
        $this->stock->ensureRow($this->context, '', 'reflognotrk1', false);
    }

    private function main(): string
    {
        return $this->resolver->defaultFor($this->context, '');
    }

    private function createLocation(string $code): string
    {
        return (string) $this->locations->create($this->context, ['name' => $code, 'code' => $code])['uuid'];
    }
}
