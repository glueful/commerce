<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use Glueful\Queue\QueueManager;

/** A QueueManager whose push() always fails -- proves a lost enqueue hint never threatens the durable row. */
final class ThrowingQueueManager extends QueueManager
{
    public function __construct()
    {
        // Deliberately never calls parent::__construct() -- this fake only ever needs push()
        // to throw; every other QueueManager internal (driver registry, plugin manager, config)
        // stays uninitialized and is never touched.
    }

    public function push(string $job, array $data = [], ?string $queue = null, ?string $connection = null): string
    {
        throw new \RuntimeException('queue unavailable');
    }
}
