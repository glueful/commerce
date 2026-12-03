<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

/**
 * The outcome {@see StockWriteScope::refuse()} hands to its enclosing
 * `run()` through {@see StockWriteAborted}: the business exception that
 * `run()` throws, unchanged, once the work is undone and the transaction
 * boundary has been left.
 *
 * @internal
 */
final class StockWriteRefusal
{
    public function __construct(public readonly \Throwable $refusal)
    {
    }
}
