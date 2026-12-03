<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use PDO;

/**
 * A hook on the PLAIN default read
 * ({@see \Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver::defaultFor()})
 * of one connection, at the statement level ({@see HookedStatement}), so the
 * code under test keeps the real, final StockLocationRepository (D2): once
 * armed, a plain read runs, then the hook (typically: another session moves
 * the default and commits), and the read's (now stale) answer is returned.
 * Every plain read after arming is recorded, so a replay is visible. Locking
 * default reads (` FOR UPDATE`, ` FOR SHARE`, ` LOCK IN SHARE MODE`) are
 * neither hooked nor recorded, so this is meaningful on the server lanes only
 * (SQLite adds no locking clause).
 */
final class DefaultReadHook
{
    /** @var list<string> */
    public array $plainReads = [];

    /** @var (\Closure(string): void)|null */
    private ?\Closure $hook = null;
    private bool $everyRead = false;
    private bool $recording = false;

    public function __construct(PDO $pdo)
    {
        HookedStatement::install($pdo);
        HookedStatement::afterFetchAll(
            LocationStatements::PLAIN_DEFAULT_READ,
            function (array $rows): array {
                $this->observe(isset($rows[0]['uuid']) ? (string) $rows[0]['uuid'] : '');

                return $rows;
            }
        );
    }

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

    private function observe(string $uuid): void
    {
        if (!$this->recording) {
            return;
        }

        $this->plainReads[] = $uuid;
        $hook = $this->hook;
        if ($hook !== null) {
            if (!$this->everyRead) {
                $this->hook = null;
            }
            $hook($uuid);
        }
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
