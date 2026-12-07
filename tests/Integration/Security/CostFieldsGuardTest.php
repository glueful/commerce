<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Security;

use Glueful\Extensions\Commerce\Support\CostFields;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;

/**
 * Fail-closed guard for {@see CostFields}: the admin cost-access middleware only hides and
 * locks the keys that list names, so a cost-like column or key that is NOT listed would leak
 * past a host's "View costs" / "Edit costs" permissions. Any snake_case identifier containing
 * `cost` or `margin` -- a schema column, a migration identifier, or a string key anywhere in
 * Commerce's source -- must either be in CostFields::KEYS or be consciously declared
 * non-cost in {@see self::NOT_COST} below.
 */
final class CostFieldsGuardTest extends CommerceTestCase
{
    private const PATTERN = '/^[a-z0-9_]*(cost|margin)[a-z0-9_]*$/';

    /**
     * Identifiers that match the pattern but are NOT cost-class (e.g. a sales figure). Adding
     * one here is a deliberate decision that it may be shown to and set by any admin.
     */
    private const NOT_COST = [
        // The cost-access middleware's own route alias -- not a data key.
        'commerce_cost_access',
    ];

    public function testEveryCostLikeSchemaColumnIsListed(): void
    {
        $pdo = $this->connection->getPDO();
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        self::assertNotEmpty($tables);

        $found = [];
        foreach ($tables as $table) {
            $columns = $pdo->query('PRAGMA table_info("' . str_replace('"', '""', (string) $table) . '")')
                ->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($columns as $column) {
                $name = strtolower((string) $column['name']);
                if (preg_match(self::PATTERN, $name) === 1) {
                    $found["{$table}.{$name}"] = $name;
                }
            }
        }

        // Sanity: the known cost columns exist, so an empty scan cannot pass vacuously.
        self::assertContains('cost_price', $found);
        self::assertContains('unit_cost', $found);
        $this->assertAllListed($found, 'schema column');
    }

    public function testEveryCostLikeIdentifierInMigrationsIsListed(): void
    {
        $found = [];
        foreach (glob(dirname(__DIR__, 3) . '/migrations/*.php') ?: [] as $file) {
            foreach ($this->quotedIdentifiers((string) file_get_contents($file)) as $identifier) {
                $found[basename($file) . ": {$identifier}"] = $identifier;
            }
        }

        self::assertContains('cost_price', $found);
        $this->assertAllListed($found, 'migration identifier');
    }

    public function testEveryCostLikeKeyInSourceIsListed(): void
    {
        $root = dirname(__DIR__, 3) . '/src';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        $found = [];
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            foreach ($this->quotedIdentifiers((string) file_get_contents($path)) as $identifier) {
                $found[substr($path, strlen($root) + 1) . ": {$identifier}"] = $identifier;
            }
        }

        // The products report's cost/margin keys are emitted from source: they must be seen.
        foreach (['cost_minor', 'gross_margin_minor', 'sold_quantity_without_cost'] as $key) {
            self::assertContains($key, $found);
        }
        $this->assertAllListed($found, 'source key');
    }

    public function testListIsWellFormed(): void
    {
        self::assertSame(CostFields::KEYS, array_values(array_unique(CostFields::KEYS)));
        foreach (CostFields::KEYS as $key) {
            self::assertMatchesRegularExpression(self::PATTERN, $key);
        }
        self::assertTrue(CostFields::isCostField('cost_price'));
        self::assertFalse(CostFields::isCostField('price'));
        // Sales figures are not cost: the products report's net sales keys stay visible.
        self::assertNotContains('net_sales_minor', CostFields::KEYS);
        self::assertNotContains('net_refunded_minor', CostFields::KEYS);
        self::assertNotContains('revenue_minor', CostFields::KEYS);
    }

    /**
     * Snake_case identifiers inside PHP string literals only -- array keys, column names, and
     * identifiers inside SQL fragments (e.g. "SUM(x) AS sold_cost_minor, ") -- never comments
     * or docblock prose, and never camelCase PHP symbols (the match is lowercase-only).
     *
     * @return list<string>
     */
    private function quotedIdentifiers(string $source): array
    {
        $identifiers = [];
        foreach (token_get_all($source) as $token) {
            $isString = is_array($token)
                && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true);
            if (!$isString) {
                continue;
            }
            // A literal that is exactly a bare key ('cost', 'margin') counts too.
            $literal = trim($token[1], '\'"');
            if (preg_match('/^(cost|margin)s?$/', $literal) === 1) {
                $identifiers[] = $literal;
            }
            preg_match_all('/[a-z0-9_]*(?:cost|margin)[a-z0-9_]*/', $token[1], $matches);
            foreach ($matches[0] as $candidate) {
                // Data keys are underscore-bearing; prose words ("cost", "costs") in messages are not.
                if (str_contains($candidate, '_')) {
                    $identifiers[] = $candidate;
                }
            }
        }

        return array_values(array_unique($identifiers));
    }

    /** @param array<string,string> $found location => identifier */
    private function assertAllListed(array $found, string $kind): void
    {
        $unlisted = [];
        foreach ($found as $where => $identifier) {
            if (!CostFields::isCostField($identifier) && !in_array($identifier, self::NOT_COST, true)) {
                $unlisted[] = $where;
            }
        }

        self::assertSame(
            [],
            $unlisted,
            "Cost-like {$kind}(s) missing from CostFields::KEYS (or NOT_COST): " . implode(', ', $unlisted),
        );
    }
}
