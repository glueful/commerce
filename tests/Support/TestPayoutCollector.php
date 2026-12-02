<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Contracts\Payments\DestinationStatus;
use Glueful\Extensions\Contracts\Payments\PayoutCollector;
use Glueful\Extensions\Contracts\Payments\PayoutDestination;
use Glueful\Extensions\Contracts\Payments\PayoutRequest;
use Glueful\Extensions\Contracts\Payments\PayoutResult;
use Glueful\Extensions\Contracts\Payments\PayoutStatusResult;

/** Minimal collector: only transfer() (PAID) is exercised (SellerWebhookOutboxTest's provider-payout test). */
final class TestPayoutCollector implements PayoutCollector
{
    /** @param list<PayoutResult> $queue */
    public function __construct(private array $queue)
    {
    }

    public function transfer(
        ApplicationContext $context,
        PayoutDestination $destination,
        PayoutRequest $request
    ): PayoutResult {
        if ($this->queue === []) {
            throw new \RuntimeException('TestPayoutCollector queue exhausted.');
        }

        return array_shift($this->queue);
    }

    public function status(
        ApplicationContext $context,
        PayoutDestination $destination,
        string $idempotencyKey
    ): PayoutStatusResult {
        throw new \LogicException('TestPayoutCollector::status() is not exercised by this suite.');
    }

    public function inspectDestination(ApplicationContext $context, PayoutDestination $destination): DestinationStatus
    {
        throw new \LogicException('TestPayoutCollector::inspectDestination() is not exercised by this suite.');
    }
}
