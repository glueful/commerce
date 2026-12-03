<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

/**
 * Thrown by {@see InventoryService::transfer()} when an idempotency key is
 * already bound to a different transfer request (different from, to or
 * lines). The remedy is a fresh key, never a retry. The HTTP layer maps it
 * to 409.
 */
final class StockTransferConflictException extends \DomainException
{
}
