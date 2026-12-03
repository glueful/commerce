<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Shipping;

/**
 * The priced lines as handed to a {@see \Glueful\Extensions\Commerce\Contracts\ShippingRateProvider}.
 * A provider may be third-party code, so the line's private `unit_cost` snapshot (design spec
 * §5.2: operator and owning seller only) is removed before any quote call.
 */
final class ShippingQuoteLines
{
    private const PRIVATE_KEYS = ['unit_cost'];

    /**
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    public static function forProvider(array $lines): array
    {
        return array_map(
            static fn (array $line): array => array_diff_key($line, array_flip(self::PRIVATE_KEYS)),
            $lines
        );
    }
}
