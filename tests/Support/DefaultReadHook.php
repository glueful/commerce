<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;

/**
 * The location repository with a hook on the PLAIN default read
 * ({@see \Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver::defaultFor()}):
 * once armed, a plain read runs, then the hook (typically: another session
 * moves the default and commits), and the read's (now stale) answer is
 * returned. Every plain read after arming is recorded, so a replay is visible.
 */
final class DefaultReadHook extends StockLocationRepository
{
    /** @var list<string> */
    public array $plainReads = [];

    /** @var (\Closure(string): void)|null */
    private ?\Closure $hook = null;
    private bool $everyRead = false;
    private bool $recording = false;

    /** @param \Closure(string): void $hook receives the uuid the plain read returned */
    public function afterNextPlainRead(\Closure $hook): void
    {
        $this->arm($hook, false);
    }

    /** @param \Closure(string): void $hook receives the uuid the plain read returned */
    public function afterEveryPlainRead(\Closure $hook): void
    {
        $this->arm($hook, true);
    }

    public function findDefault(ApplicationContext $context, string $tenant, bool $forUpdate = false): ?array
    {
        $row = parent::findDefault($context, $tenant, $forUpdate);
        if ($forUpdate || !$this->recording) {
            return $row;
        }

        $uuid = (string) ($row['uuid'] ?? '');
        $this->plainReads[] = $uuid;
        $hook = $this->hook;
        if ($hook !== null) {
            if (!$this->everyRead) {
                $this->hook = null;
            }
            $hook($uuid);
        }

        return $row;
    }

    /** @param \Closure(string): void $hook */
    private function arm(\Closure $hook, bool $everyRead): void
    {
        $this->hook = $hook;
        $this->everyRead = $everyRead;
        $this->recording = true;
        $this->plainReads = [];
    }
}
