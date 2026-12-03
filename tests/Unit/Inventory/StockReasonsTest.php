<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Inventory;

use Glueful\Extensions\Commerce\Inventory\StockReasonConfigurationException;
use Glueful\Extensions\Commerce\Inventory\StockReasons;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Cost/barcode/write-off plan, Task 6 (design spec §5.4): one resolver owns the
 * system, manual and write-off reason sets, built-in plus configured.
 */
final class StockReasonsTest extends TestCase
{
    public function testBuiltInDirectionsMatchTheSpecTable(): void
    {
        $reasons = StockReasons::fromConfig([]);

        $expected = [
            'adjustment' => 'either',
            'manual' => 'either',
            'count_correction' => 'either',
            'received' => 'increase',
            'found' => 'increase',
            'returned_to_supplier' => 'decrease',
            'damaged' => 'decrease',
            'expired' => 'decrease',
            'spoiled' => 'decrease',
            'lost' => 'decrease',
            'theft' => 'decrease',
            'internal_use' => 'decrease',
        ];

        foreach ($expected as $reason => $direction) {
            self::assertTrue($reasons->isManual($reason), $reason);
            self::assertFalse($reasons->isSystem($reason), $reason);
            self::assertSame($direction, $reasons->direction($reason), $reason);
        }

        $writeOffs = ['damaged', 'expired', 'spoiled', 'lost', 'theft', 'internal_use'];
        self::assertSame($writeOffs, $reasons->writeOffReasons());
        foreach (array_keys($expected) as $reason) {
            self::assertSame(in_array($reason, $writeOffs, true), $reasons->isWriteOff($reason), $reason);
        }

        self::assertFalse($reasons->isManual('invented'));
        self::assertFalse($reasons->isWriteOff('invented'));
    }

    public function testSystemReasonsAreNotManual(): void
    {
        $reasons = StockReasons::fromConfig([]);

        foreach (['order', 'release', 'refund_restock', 'transfer_in', 'transfer_out'] as $reason) {
            self::assertTrue($reasons->isSystem($reason), $reason);
            self::assertFalse($reasons->isManual($reason), $reason);
            self::assertFalse($reasons->isWriteOff($reason), $reason);
        }
    }

    public function testConfiguredReasonIsManualWithItsDirection(): void
    {
        $reasons = StockReasons::fromConfig([
            'recount' => ['direction' => 'either'],
            'gift_in' => ['direction' => 'increase'],
        ]);

        self::assertTrue($reasons->isManual('recount'));
        self::assertSame('either', $reasons->direction('recount'));
        self::assertFalse($reasons->isWriteOff('recount'));
        self::assertTrue($reasons->isManual('gift_in'));
        self::assertSame('increase', $reasons->direction('gift_in'));
        self::assertFalse($reasons->isSystem('recount'));
    }

    public function testConfiguredWriteOffJoinsTheWriteOffSet(): void
    {
        $reasons = StockReasons::fromConfig([
            'sample' => ['direction' => 'decrease', 'write_off' => true],
            'recount' => ['direction' => 'decrease', 'write_off' => false],
        ]);

        self::assertTrue($reasons->isWriteOff('sample'));
        self::assertFalse($reasons->isWriteOff('recount'));
        self::assertSame(
            ['damaged', 'expired', 'spoiled', 'lost', 'theft', 'internal_use', 'sample'],
            $reasons->writeOffReasons()
        );
    }

    /**
     * Review Focus 7.
     */
    #[DataProvider('nonDecreaseDirections')]
    public function testWriteOffOnAnIncreaseOrEitherReasonIsRejectedNamingTheKey(string $direction): void
    {
        $this->expectException(StockReasonConfigurationException::class);
        $this->expectExceptionMessage('commerce.stock.adjustment_reasons.sample');

        StockReasons::fromConfig(['sample' => ['direction' => $direction, 'write_off' => true]]);
    }

    /** @return iterable<string, array{string}> */
    public static function nonDecreaseDirections(): iterable
    {
        yield 'either' => ['either'];
        yield 'increase' => ['increase'];
    }

    #[DataProvider('reservedNames')]
    public function testReusingASystemOrBuiltInNameIsRejected(string $name): void
    {
        $this->expectException(StockReasonConfigurationException::class);
        $this->expectExceptionMessage('commerce.stock.adjustment_reasons.' . $name);

        StockReasons::fromConfig([$name => ['direction' => 'either']]);
    }

    /** @return iterable<string, array{string}> */
    public static function reservedNames(): iterable
    {
        yield 'system order' => ['order'];
        yield 'system transfer_in' => ['transfer_in'];
        yield 'built-in adjustment' => ['adjustment'];
        yield 'built-in spoiled' => ['spoiled'];
    }

    #[DataProvider('malformedNames')]
    public function testMalformedOrOverLongNameIsRejected(string|int $name): void
    {
        $this->expectException(StockReasonConfigurationException::class);
        $this->expectExceptionMessage('commerce.stock.adjustment_reasons.' . $name);

        StockReasons::fromConfig([$name => ['direction' => 'either']]);
    }

    /** @return iterable<string, array{string|int}> */
    public static function malformedNames(): iterable
    {
        yield 'uppercase' => ['Recount'];
        yield 'hyphen' => ['re-count'];
        yield 'space' => ['re count'];
        yield 'empty' => [''];
        yield '25 characters' => [str_repeat('a', 25)];
        yield 'list index' => [0];
    }

    public function testTwentyFourCharacterNameIsAccepted(): void
    {
        $name = str_repeat('a', 24);

        self::assertTrue(StockReasons::fromConfig([$name => ['direction' => 'either']])->isManual($name));
    }

    #[DataProvider('badDefinitions')]
    public function testUnknownDirectionIsRejected(mixed $definition): void
    {
        $this->expectException(StockReasonConfigurationException::class);
        $this->expectExceptionMessage('commerce.stock.adjustment_reasons.recount');

        StockReasons::fromConfig(['recount' => $definition]);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badDefinitions(): iterable
    {
        yield 'unknown direction' => [['direction' => 'up']];
        yield 'missing direction' => [[]];
        yield 'non-string direction' => [['direction' => 1]];
        yield 'non-array definition' => ['either'];
        yield 'non-bool write_off' => [['direction' => 'decrease', 'write_off' => 'yes']];
    }
}
