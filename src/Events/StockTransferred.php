<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Events;

use Glueful\Events\Contracts\BaseEvent;

/**
 * Dispatched after commit when a stock transfer between locations is first
 * applied (never on an idempotent replay). Payload keys: `transfer_uuid`,
 * `tenant_uuid`, `from`, `to`, `lines` (list of `{variant_uuid, quantity}`),
 * `reference`.
 */
final class StockTransferred extends BaseEvent
{
    /** @param array<string,mixed> $payload */
    public function __construct(public readonly array $payload)
    {
        parent::__construct();
    }
}
