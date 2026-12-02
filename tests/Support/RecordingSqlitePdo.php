<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

/**
 * SQLite PDO that records every prepared statement, then removes the
 * pgsql/mysql locking suffixes SQLite cannot parse.
 */
final class RecordingSqlitePdo extends \PDO
{
    /** @var list<string> */
    public array $prepared = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->prepared[] = $query;

        return parent::prepare(
            str_replace([' LOCK IN SHARE MODE', ' FOR SHARE', ' FOR UPDATE'], '', $query),
            $options
        );
    }
}
