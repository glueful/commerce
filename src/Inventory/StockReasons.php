<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Bootstrap\ApplicationContext;

/**
 * The one resolver for stock-movement reasons (design spec §5.4).
 *
 * - System reasons are written only by Commerce's own code paths and are never
 *   accepted from a caller.
 * - Manual reasons are the built-in table below plus any app-defined reasons from
 *   `commerce.stock.adjustment_reasons`, each bound to a direction.
 * - Write-off reasons are the built-in write-offs plus configured reasons marked
 *   `write_off: true` (only allowed with `direction: decrease`).
 *
 * Adjustment validation, the movements `write_off` filter and any report read the
 * sets from here, so they always agree.
 */
final class StockReasons
{
    public const CONFIG_KEY = 'commerce.stock.adjustment_reasons';

    public const DIRECTION_INCREASE = 'increase';
    public const DIRECTION_DECREASE = 'decrease';
    public const DIRECTION_EITHER = 'either';

    /** @var list<string> */
    public const SYSTEM = ['order', 'release', 'refund_restock', 'transfer_in', 'transfer_out'];

    /** @var array<string, string> built-in manual reason => direction (spec §5.4 table) */
    public const BUILTIN = [
        'adjustment' => self::DIRECTION_EITHER,
        'manual' => self::DIRECTION_EITHER,
        'count_correction' => self::DIRECTION_EITHER,
        'received' => self::DIRECTION_INCREASE,
        'found' => self::DIRECTION_INCREASE,
        'returned_to_supplier' => self::DIRECTION_DECREASE,
        'damaged' => self::DIRECTION_DECREASE,
        'expired' => self::DIRECTION_DECREASE,
        'spoiled' => self::DIRECTION_DECREASE,
        'lost' => self::DIRECTION_DECREASE,
        'theft' => self::DIRECTION_DECREASE,
        'internal_use' => self::DIRECTION_DECREASE,
    ];

    /** @var list<string> */
    public const BUILTIN_WRITE_OFF = ['damaged', 'expired', 'spoiled', 'lost', 'theft', 'internal_use'];

    private const DIRECTIONS = [self::DIRECTION_INCREASE, self::DIRECTION_DECREASE, self::DIRECTION_EITHER];

    /** `[a-z0-9_]`, at most 24 characters: the `reason` column width. */
    private const NAME_PATTERN = '/^[a-z0-9_]{1,24}$/';

    /**
     * @param array<string, string> $manual manual reason => direction
     * @param list<string> $writeOff
     */
    private function __construct(
        private readonly array $manual,
        private readonly array $writeOff,
    ) {
    }

    /**
     * Build the resolver from the context's `commerce.stock.adjustment_reasons`: the one
     * builder behind the container factory, the boot-time check and
     * {@see InventoryService::adjustAt()}'s fallback, so all three validate alike.
     *
     * @throws StockReasonConfigurationException on an invalid config, naming its key
     */
    public static function fromContext(ApplicationContext $context): self
    {
        $configured = config($context, self::CONFIG_KEY, []);
        if (!is_array($configured)) {
            throw new StockReasonConfigurationException(
                'Invalid ' . self::CONFIG_KEY . ': expected an array of reason definitions.'
            );
        }

        return self::fromConfig($configured);
    }

    /**
     * Build the resolver from `commerce.stock.adjustment_reasons`.
     *
     * @param array<mixed> $configured name => ['direction' => ..., 'write_off' => bool]
     * @throws StockReasonConfigurationException on any invalid entry, naming its key
     */
    public static function fromConfig(array $configured): self
    {
        $manual = self::BUILTIN;
        $writeOff = self::BUILTIN_WRITE_OFF;

        foreach ($configured as $name => $definition) {
            $key = self::CONFIG_KEY . '.' . $name;

            if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw new StockReasonConfigurationException(
                    "Invalid {$key}: a reason name must match [a-z0-9_] and be at most 24 characters."
                );
            }
            if (in_array($name, self::SYSTEM, true) || array_key_exists($name, self::BUILTIN)) {
                throw new StockReasonConfigurationException(
                    "Invalid {$key}: '{$name}' is a system or built-in reason and cannot be redefined."
                );
            }
            if (!is_array($definition)) {
                throw new StockReasonConfigurationException(
                    "Invalid {$key}: expected an array with a 'direction'."
                );
            }

            $direction = $definition['direction'] ?? null;
            if (!is_string($direction) || !in_array($direction, self::DIRECTIONS, true)) {
                throw new StockReasonConfigurationException(
                    "Invalid {$key}.direction: must be 'increase', 'decrease' or 'either'."
                );
            }

            $isWriteOff = $definition['write_off'] ?? false;
            if (!is_bool($isWriteOff)) {
                throw new StockReasonConfigurationException(
                    "Invalid {$key}.write_off: must be a boolean."
                );
            }
            if ($isWriteOff && $direction !== self::DIRECTION_DECREASE) {
                throw new StockReasonConfigurationException(
                    "Invalid {$key}.write_off: a write-off reason must have direction 'decrease'."
                );
            }

            $manual[$name] = $direction;
            if ($isWriteOff) {
                $writeOff[] = $name;
            }
        }

        return new self($manual, $writeOff);
    }

    public function isManual(string $reason): bool
    {
        return array_key_exists($reason, $this->manual);
    }

    public function isSystem(string $reason): bool
    {
        return in_array($reason, self::SYSTEM, true);
    }

    /**
     * The direction a manual reason is bound to: 'increase', 'decrease' or 'either'.
     *
     * @throws \InvalidArgumentException when the reason is not a manual reason
     */
    public function direction(string $reason): string
    {
        if (!$this->isManual($reason)) {
            throw new \InvalidArgumentException("'{$reason}' is not a manual stock adjustment reason.");
        }

        return $this->manual[$reason];
    }

    public function isWriteOff(string $reason): bool
    {
        return in_array($reason, $this->writeOff, true);
    }

    /**
     * The effective write-off set: built-in first, then configured, in config order.
     *
     * @return list<string>
     */
    public function writeOffReasons(): array
    {
        return $this->writeOff;
    }
}
