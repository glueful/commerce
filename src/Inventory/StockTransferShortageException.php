<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

use Glueful\Validation\ValidationException;

/**
 * A 422 on `lines` that also carries the per-line shortage the operator needs
 * to act on: `{variant_uuid, requested, available}` per short line.
 */
final class StockTransferShortageException extends ValidationException
{
    /** @param list<array{variant_uuid: string, requested: int, available: int}> $shortages */
    public function __construct(public readonly array $shortages)
    {
        parent::__construct(['lines' => ['The source location does not hold enough stock for every line.']]);
    }
}
