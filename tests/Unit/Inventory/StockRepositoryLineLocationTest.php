<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Inventory;

use Glueful\Extensions\Commerce\Inventory\StockRepository;
use PHPUnit\Framework\TestCase;

/** D3: the one place an order line's stored location becomes restock()'s `?string`. */
final class StockRepositoryLineLocationTest extends TestCase
{
    public function testALineWithoutAStoredLocationRestocksAtTheDefault(): void
    {
        self::assertNull(StockRepository::lineLocation(['variant_uuid' => 'v1']));
        self::assertNull(StockRepository::lineLocation(['stock_location_uuid' => null]));
    }

    public function testAStoredLocationIsPassedAsAString(): void
    {
        self::assertSame('wh1location01', StockRepository::lineLocation(['stock_location_uuid' => 'wh1location01']));
        self::assertSame('42', StockRepository::lineLocation(['stock_location_uuid' => 42]));
    }
}
