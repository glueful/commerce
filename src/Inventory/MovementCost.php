<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

/**
 * Where a stock movement's immutable `unit_cost` comes from (design spec §5.3), handed to
 * {@see StockRepository::recordMovement()} / {@see StockRepository::restock()}:
 * - {@see self::fromVariant()}: the variant's `cost_price` at write time (manual adjustments);
 * - {@see self::of()}: an explicit value resolved by the caller -- an order line's `unit_cost`
 *   snapshot (order, release, refund_restock), a transfer's once-per-variant snapshot, or a
 *   receipt cost. `null` means unknown and is written as NULL, never 0, and never falls back
 *   to the variant's current cost.
 */
final readonly class MovementCost
{
    private function __construct(
        public bool $fromVariant,
        public ?int $unitCost,
    ) {
    }

    public static function fromVariant(): self
    {
        return new self(true, null);
    }

    public static function of(?int $unitCost): self
    {
        return new self(false, $unitCost);
    }

    /**
     * An order line's `unit_cost` snapshot, as read from `commerce_order_lines` (driver
     * types vary) or carried on a priced line. A missing or NULL snapshot stays unknown.
     *
     * @param array<string,mixed> $line
     */
    public static function ofLine(array $line): self
    {
        $cost = $line['unit_cost'] ?? null;

        return new self(false, $cost === null ? null : (int) $cost);
    }
}
