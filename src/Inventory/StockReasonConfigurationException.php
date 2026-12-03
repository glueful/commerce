<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Inventory;

/**
 * An invalid `commerce.stock.adjustment_reasons` entry (design spec §5.4). The
 * message always names the offending key (`commerce.stock.adjustment_reasons.<name>`).
 *
 * This is an operator configuration error, not a client mistake, so it is a plain
 * \RuntimeException: it fails boot outside production, and in production (where
 * Commerce's boot steps only log) it surfaces from every manual adjustment, which
 * refuses until the config is fixed.
 */
final class StockReasonConfigurationException extends \RuntimeException
{
}
