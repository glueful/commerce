<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory\Locations;

/**
 * Thrown by {@see StockLocationService} for a stale revision or a refused
 * archive (default location, or one still holding stock). The HTTP layer maps
 * it to 409; an unknown or cross-tenant location is a 404 instead.
 */
final class StockLocationConflictException extends \DomainException
{
}
