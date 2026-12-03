<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

/**
 * Cost/barcode/write-off plan, Task 8 (design spec §5.4/§5.5): the manual-adjustment
 * cases every entry point (service, admin endpoint, seller endpoint, CLI) runs.
 *
 * Each case: [delta, reason, note, unit_cost, rejected field or null when accepted].
 * The fixture holds stock (so decreases can be covered), a variant `cost_price` of
 * {@see self::VARIANT_COST}, and the configured reason `sample` (decrease, write-off).
 */
trait StockAdjustmentCases
{
    protected const VARIANT_COST = 100;

    /** A valid configured reason, so the "configured reason" case is accepted. */
    protected const CONFIGURED_REASONS = ['sample' => ['direction' => 'decrease', 'write_off' => true]];

    /**
     * @return array<string, array{int, string, ?string, ?int, ?string}>
     */
    public static function adjustmentCases(): array
    {
        return [
            // Rejected: 422 / FAILURE naming the field, nothing written.
            'unknown reason' => [1, 'bogus', null, null, 'reason'],
            'system reason transfer_in' => [1, 'transfer_in', null, null, 'reason'],
            'system reason order' => [-1, 'order', null, null, 'reason'],
            'damaged with a positive delta' => [1, 'damaged', null, null, 'delta'],
            'spoiled with a positive delta' => [1, 'spoiled', null, null, 'delta'],
            'received with a negative delta' => [-1, 'received', null, null, 'delta'],
            '25-character reason' => [1, str_repeat('a', 25), null, null, 'reason'],
            'unit_cost with damaged' => [-1, 'damaged', null, 250, 'unit_cost'],
            'negative unit_cost' => [1, 'received', null, -1, 'unit_cost'],
            '256-character note' => [-1, 'damaged', str_repeat('n', 256), null, 'note'],
            // Accepted.
            'adjustment increase' => [3, 'adjustment', null, null, null],
            'adjustment decrease' => [-3, 'adjustment', null, null, null],
            'legacy manual increase' => [2, 'manual', null, null, null],
            'legacy manual decrease' => [-2, 'manual', null, null, null],
            'spoiled with a note' => [-2, 'spoiled', '  fridge failure  ', null, null],
            'blank note becomes null' => [-1, 'lost', '   ', null, null],
            // The 255 limit applies to the trimmed note.
            'padded 255-character note' => [-1, 'lost', '  ' . str_repeat('n', 255) . '  ', null, null],
            'received with a receipt cost' => [10, 'received', null, 250, null],
            'configured reason in its direction' => [-1, 'sample', null, null, null],
        ];
    }

    /**
     * The movement an accepted case must have written.
     *
     * @param array<string,mixed> $movement
     */
    protected function assertAcceptedMovement(
        array $movement,
        int $delta,
        string $reason,
        ?string $note,
        ?int $unitCost
    ): void {
        self::assertSame($delta, (int) $movement['delta']);
        self::assertSame($reason, $movement['reason']);

        $expectedNote = $note === null || trim($note) === '' ? null : trim($note);
        self::assertSame($expectedNote, $movement['note']);

        $expectedCost = $unitCost ?? self::VARIANT_COST;
        self::assertSame($expectedCost, (int) $movement['unit_cost']);
    }
}
