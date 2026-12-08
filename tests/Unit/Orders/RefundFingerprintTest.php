<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Orders;

use Glueful\Extensions\Commerce\Orders\Refunds\RefundInput;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundService;
use PHPUnit\Framework\TestCase;

final class RefundFingerprintTest extends TestCase
{
    public function testSameInputProducesSameHash(): void
    {
        $input = new RefundInput(500, 'damaged', [
            ['order_line_uuid' => 'line0000001', 'quantity' => 1, 'amount' => 500],
        ], true);

        $first = RefundService::fingerprint('order00001', $input);
        $second = RefundService::fingerprint('order00001', $input);

        self::assertSame($first, $second);
    }

    public function testLineOrderIsIrrelevant(): void
    {
        $ordered = new RefundInput(500, 'damaged', [
            ['order_line_uuid' => 'line0000001', 'quantity' => 1, 'amount' => 200],
            ['order_line_uuid' => 'line0000002', 'quantity' => 1, 'amount' => 300],
        ], true);
        $reversed = new RefundInput(500, 'damaged', [
            ['order_line_uuid' => 'line0000002', 'quantity' => 1, 'amount' => 300],
            ['order_line_uuid' => 'line0000001', 'quantity' => 1, 'amount' => 200],
        ], true);

        self::assertSame(
            RefundService::fingerprint('order00001', $ordered),
            RefundService::fingerprint('order00001', $reversed)
        );
    }

    public function testDifferentAmountProducesDifferentHash(): void
    {
        $five = new RefundInput(500, 'damaged', [], false);
        $six = new RefundInput(600, 'damaged', [], false);

        self::assertNotSame(
            RefundService::fingerprint('order00001', $five),
            RefundService::fingerprint('order00001', $six)
        );
    }

    /**
     * A request without per-line `restock` must hash exactly as it did before per-line restock
     * existed, so idempotency keys stored before the upgrade still replay. The expected value
     * is the pre-1.21 algorithm, spelled out.
     */
    public function testLegacyShapedRequestKeepsThePreUpgradeFingerprint(): void
    {
        $lines = [
            ['order_line_uuid' => 'line0000002', 'quantity' => 1, 'amount' => 300],
            ['order_line_uuid' => 'line0000001', 'quantity' => 0, 'amount' => 200],
        ];
        $legacy = hash('sha256', json_encode([
            'order' => 'order00001',
            'amount' => 500,
            'reason' => 'damaged',
            'restock' => true,
            'lines' => [$lines[1], $lines[0]],
        ], JSON_THROW_ON_ERROR));

        $current = RefundService::fingerprint('order00001', new RefundInput(500, 'damaged', $lines, true));
        self::assertSame($legacy, $current);

        // A null per-line restock counts as unset.
        $nulls = array_map(static fn (array $line): array => $line + ['restock' => null], $lines);
        $withNulls = RefundService::fingerprint('order00001', new RefundInput(500, 'damaged', $nulls, true));
        self::assertSame($legacy, $withNulls);
    }

    public function testPerLineRestockIsPartOfTheFingerprintWhenSet(): void
    {
        $plain = new RefundInput(500, 'damaged', [
            ['order_line_uuid' => 'line0000001', 'quantity' => 1, 'amount' => 500],
        ], false);
        $restocking = new RefundInput(500, 'damaged', [
            ['order_line_uuid' => 'line0000001', 'quantity' => 1, 'amount' => 500, 'restock' => true],
        ], false);
        $notRestocking = new RefundInput(500, 'damaged', [
            ['order_line_uuid' => 'line0000001', 'quantity' => 1, 'amount' => 500, 'restock' => false],
        ], false);

        $hashes = array_map(
            static fn (RefundInput $input): string => RefundService::fingerprint('order00001', $input),
            [$plain, $restocking, $notRestocking]
        );
        self::assertCount(3, array_unique($hashes));
    }

    public function testDifferentOrderProducesDifferentHash(): void
    {
        $input = new RefundInput(null, null, [], false);

        self::assertNotSame(
            RefundService::fingerprint('order00001', $input),
            RefundService::fingerprint('order00002', $input)
        );
    }
}
