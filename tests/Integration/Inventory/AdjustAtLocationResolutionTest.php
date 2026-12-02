<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;

/**
 * A6: adjustAt() resolves its location once and passes it down; the
 * increment it delegates to does not look the location up again. Restock
 * likewise resolves its destination once.
 */
final class AdjustAtLocationResolutionTest extends CommerceTestCase
{
    private const VARIANT = 'adjresolve01';

    /** @var list<string> location lookups by uuid, in order */
    private array $lookups = [];

    private StockLocationResolver $resolver;
    private StockLocationService $locations;
    private StockRepository $stock;
    private InventoryService $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        $lookups = &$this->lookups;
        $repository = new class ($lookups) extends StockLocationRepository {
            /** @param list<string> $lookups */
            public function __construct(private array &$lookups)
            {
            }

            public function find(ApplicationContext $context, string $tenant, string $uuid): ?array
            {
                $this->lookups[] = $uuid;

                return parent::find($context, $tenant, $uuid);
            }

            public function findForShare(ApplicationContext $context, string $tenant, string $uuid): ?array
            {
                $this->lookups[] = $uuid;

                return parent::findForShare($context, $tenant, $uuid);
            }
        };
        $this->resolver = new StockLocationResolver($repository);
        $this->locations = new StockLocationService($repository, $this->resolver, new SentinelTenantResolver());
        $this->stock = new StockRepository(null, $this->resolver);
        $this->inventory = new InventoryService(
            $this->stock,
            new SentinelTenantResolver(),
            locations: $this->resolver,
            locationRepository: $repository,
        );
        $this->stock->ensureRow($this->context, '', self::VARIANT, true);
    }

    public function testPositiveAdjustResolvesItsLocationOnce(): void
    {
        $wh1 = $this->createLocation('WH1');
        $this->lookups = [];

        $result = $this->inventory->adjustAt($this->context, self::VARIANT, 3, 'adjustment', null, $wh1);

        self::assertSame(['quantity' => 3, 'location_quantity' => 3, 'location_uuid' => $wh1], $result);
        self::assertSame([$wh1], $this->lookups, 'one lookup of WH1');
    }

    public function testNegativeAdjustResolvesItsLocationOnce(): void
    {
        $wh1 = $this->createLocation('WH1');
        $this->inventory->adjustAt($this->context, self::VARIANT, 3, 'adjustment', null, $wh1);
        $this->lookups = [];

        $this->inventory->adjustAt($this->context, self::VARIANT, -1, 'adjustment', null, $wh1);

        self::assertSame([$wh1], $this->lookups);
    }

    public function testRestockResolvesItsDestinationOnce(): void
    {
        $wh1 = $this->createLocation('WH1');
        $this->lookups = [];

        self::assertTrue(
            $this->stock->restock($this->context, '', self::VARIANT, 2, $wh1, 'refund', 'adjref000001', true)
        );

        self::assertSame([$wh1], $this->lookups);
        self::assertSame(2, $this->stock->quantity($this->context, '', self::VARIANT, $wh1));
    }

    private function createLocation(string $code): string
    {
        return (string) $this->locations->create($this->context, ['name' => $code, 'code' => $code])['uuid'];
    }
}
