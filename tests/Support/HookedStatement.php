<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use PDO;
use PDOStatement;

/**
 * A PDO statement class with AFTER-execution test hooks (D2): installed on one
 * connection's PDO by {@see self::install()} (`PDO::ATTR_STATEMENT_CLASS`), so
 * only statements that connection prepares are hooked, and other sessions are
 * untouched. Stands in for subclassing the (final) StockLocationRepository
 * where a hook must run after a statement rather than before it (the
 * framework's query interceptors, see {@see LocationStatements}, run before):
 * - {@see self::afterFetchAll()} sees, and may replace, the rows a matching
 *   SELECT returned (e.g. record the default a plain read saw, then let
 *   another session move it; or answer one read as if a concurrent row were
 *   not committed yet);
 * - {@see self::afterExecute()} runs after a matching statement executed
 *   (e.g. hold the transaction open right after a write).
 * The framework prepares every statement afresh (no statement cache), so a
 * hook applies to every matching statement prepared after it is added.
 * Hooks are process-wide: {@see self::reset()} clears them (CommerceTestCase
 * does after every test).
 */
final class HookedStatement extends PDOStatement
{
    /** @var list<array{string, \Closure(list<array<string,mixed>>, array<mixed>): list<array<string,mixed>>}> */
    private static array $afterFetchAll = [];

    /** @var list<array{string, \Closure(PDOStatement, array<mixed>): void}> */
    private static array $afterExecute = [];

    /** @var array<mixed> */
    private array $params = [];

    protected function __construct()
    {
    }

    public static function install(PDO $pdo): void
    {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [self::class, []]);
    }

    /**
     * @param string $pattern regex matched against the trimmed statement text
     * @param \Closure(list<array<string,mixed>>, array<mixed>): list<array<string,mixed>> $hook
     *        receives the fetched rows and the bound params; returns the rows to answer with
     */
    public static function afterFetchAll(string $pattern, \Closure $hook): void
    {
        self::$afterFetchAll[] = [$pattern, $hook];
    }

    /**
     * @param string $pattern regex matched against the trimmed statement text
     * @param \Closure(PDOStatement, array<mixed>): void $hook receives the statement and the bound params
     */
    public static function afterExecute(string $pattern, \Closure $hook): void
    {
        self::$afterExecute[] = [$pattern, $hook];
    }

    public static function reset(): void
    {
        self::$afterFetchAll = [];
        self::$afterExecute = [];
    }

    public function execute(?array $params = null): bool
    {
        $this->params = $params ?? [];
        $executed = parent::execute($params);
        foreach (self::$afterExecute as [$pattern, $hook]) {
            if ($this->matches($pattern)) {
                $hook($this, $this->params);
            }
        }

        return $executed;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        foreach (self::$afterFetchAll as [$pattern, $hook]) {
            if ($this->matches($pattern)) {
                $rows = $hook($rows, $this->params);
            }
        }

        return $rows;
    }

    private function matches(string $pattern): bool
    {
        return preg_match($pattern, trim($this->queryString)) === 1;
    }
}
