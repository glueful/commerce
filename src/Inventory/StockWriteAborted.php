<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

/**
 * Carries a business outcome out of a {@see StockWriteScope::run()} work
 * callable after the scope has undone that work. Thrown only by
 * {@see StockWriteScope::abort()} and always caught by the innermost
 * enclosing `run()`, which returns {@see $result}.
 *
 * Extends \Exception rather than \RuntimeException so a `catch (\RuntimeException)`
 * inside stock code does not swallow it by accident.
 *
 * @internal
 */
final class StockWriteAborted extends \Exception
{
    public function __construct(public readonly mixed $result)
    {
        parent::__construct('Stock write aborted.');
    }
}
