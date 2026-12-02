<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Exceptions\DeadlockException;
use Glueful\Extensions\Commerce\Inventory\StockWriteScope;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Spec §7.0: standalone stock writes own an outermost transaction; nested ones
 * use a raw savepoint that never changes the TransactionManager's depth, so a
 * retryable failure always replays the whole outer operation.
 */
final class StockWriteScopeTest extends TestCase
{
    private ApplicationContext $context;
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => ':memory:'],
            'pooling' => ['enabled' => false],
            'retry' => ['max_attempts' => 3, 'backoff_base_ms' => 0],
        ]);
        $this->connection->getPDO()->exec(
            'CREATE TABLE ws_probe (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT NOT NULL)'
        );

        $connection = $this->connection;
        $container = new class ($connection) implements ContainerInterface {
            public function __construct(private Connection $connection)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === 'database' || $id === Connection::class) {
                    return $this->connection;
                }

                throw new \RuntimeException("Unknown service: {$id}");
            }

            public function has(string $id): bool
            {
                return $id === 'database' || $id === Connection::class;
            }
        };

        $this->context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
        $this->context->setContainer($container);
    }

    public function testStandaloneRunCommitsInItsOwnTransaction(): void
    {
        $levelInside = null;

        $result = StockWriteScope::run($this->context, function () use (&$levelInside): string {
            $levelInside = $this->level();
            $this->insert('A');

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(1, $levelInside);
        self::assertSame(0, $this->level());
        self::assertSame(1, $this->rows('A'));
    }

    public function testStandaloneAbortRollsBackEverythingAndReturnsResult(): void
    {
        $rolledBack = false;

        $result = StockWriteScope::run($this->context, function () use (&$rolledBack): void {
            // An abort is a business outcome, not a transaction failure: the framework
            // transaction must commit (empty), never take its failure/rollback path.
            $this->connection->afterRollback(static function () use (&$rolledBack): void {
                $rolledBack = true;
            });
            $this->insert('A');
            StockWriteScope::abort(false);
        });

        self::assertFalse($result);
        self::assertSame(0, $this->rows('A'));
        self::assertSame(0, $this->level());
        self::assertFalse($rolledBack, 'standalone abort must not roll back the framework transaction');
    }

    public function testNestedAbortUndoesOnlyItsOwnWork(): void
    {
        $manager = $this->connection->getTransactionManager();
        $manager->begin();
        $this->insert('X');

        $result = StockWriteScope::run($this->context, function (): void {
            $this->insert('Y');
            StockWriteScope::abort('short');
        });

        self::assertSame('short', $result);
        self::assertSame(1, $this->level());

        $manager->commit();

        self::assertSame(0, $this->level());
        self::assertSame(1, $this->rows('X'));
        self::assertSame(0, $this->rows('Y'));
    }

    public function testNestedRunNeverChangesManagerDepth(): void
    {
        $manager = $this->connection->getTransactionManager();
        $manager->begin();
        $before = $this->level();
        $inside = null;

        StockWriteScope::run($this->context, function () use (&$inside): void {
            $inside = $this->level();
            $this->insert('Y');
        });
        $after = $this->level();
        $manager->commit();

        self::assertSame(1, $before);
        self::assertSame(1, $inside);
        self::assertSame(1, $after);
        self::assertSame(1, $this->rows('Y'));
    }

    public function testNestedRetryableFailureReplaysWholeOuterOperation(): void
    {
        $outerCalls = 0;
        $innerCalls = [];

        $this->connection->transaction(function () use (&$outerCalls, &$innerCalls): void {
            $outerCalls++;
            $attempt = $outerCalls;
            $this->insert('A');

            StockWriteScope::run($this->context, function () use (&$innerCalls, $attempt): void {
                $innerCalls[$attempt] = ($innerCalls[$attempt] ?? 0) + 1;
                if ($attempt === 1) {
                    throw new DeadlockException('simulated deadlock');
                }
            });
        });

        self::assertSame(2, $outerCalls);
        self::assertSame([1 => 1, 2 => 1], $innerCalls);
        self::assertSame(0, $this->level());
        self::assertSame(1, $this->rows('A'));
    }

    public function testVanishedSavepointStillAllowsCleanOuterReplay(): void
    {
        $outerCalls = 0;
        $deadlock = new DeadlockException('simulated whole-transaction abort');
        /** @var list<\Throwable> $seen */
        $seen = [];

        $this->connection->transaction(function () use (&$outerCalls, &$seen, $deadlock): void {
            $outerCalls++;
            $attempt = $outerCalls;
            $this->insert('A');

            try {
                StockWriteScope::run($this->context, function () use ($attempt, $deadlock): void {
                    $this->insert('B');
                    if ($attempt === 1) {
                        // MySQL drops every savepoint when it aborts the transaction on a
                        // deadlock; releasing ours makes the scope's ROLLBACK TO fail.
                        $this->connection->getPDO()->exec('RELEASE SAVEPOINT ' . $this->currentSavepointName());
                        throw $deadlock;
                    }
                });
            } catch (\Throwable $e) {
                $seen[] = $e;
                throw $e;
            }
        });

        self::assertCount(1, $seen);
        self::assertSame($deadlock, $seen[0]);
        self::assertSame(2, $outerCalls);
        self::assertSame(0, $this->level());
        self::assertSame(1, $this->rows('A'));
        self::assertSame(1, $this->rows('B'));
    }

    public function testFailedAttemptAfterCommitCallbacksNeverFire(): void
    {
        $outerCalls = 0;
        $fired = 0;

        $this->connection->transaction(function () use (&$outerCalls, &$fired): void {
            $outerCalls++;
            $attempt = $outerCalls;
            $this->connection->afterCommit(static function () use (&$fired): void {
                $fired++;
            });

            StockWriteScope::run($this->context, function () use ($attempt): void {
                $this->insert('A');
                if ($attempt === 1) {
                    throw new DeadlockException('simulated deadlock');
                }
            });
        });

        self::assertSame(2, $outerCalls);
        self::assertSame(1, $fired);
        self::assertSame(1, $this->rows('A'));
        self::assertSame(0, $this->level());
    }

    public function testRollbackFailureDoesNotMaskOriginalException(): void
    {
        $manager = $this->connection->getTransactionManager();
        $manager->begin();
        $this->insert('X');

        $caught = null;
        try {
            StockWriteScope::run($this->context, function (): void {
                $this->connection->getPDO()->exec('RELEASE SAVEPOINT ' . $this->currentSavepointName());
                throw new \RuntimeException('original');
            });
        } catch (\Throwable $e) {
            $caught = $e;
        }

        self::assertInstanceOf(\RuntimeException::class, $caught);
        self::assertSame('original', $caught->getMessage());
        self::assertSame(1, $this->level());

        $this->insert('Z');
        $manager->commit();

        self::assertSame(0, $this->level());
        self::assertSame(1, $this->rows('X'));
        self::assertSame(1, $this->rows('Z'));
    }

    public function testAbortWhoseUndoFailedIsNotReportedAsCleanOutcome(): void
    {
        $caught = null;
        try {
            StockWriteScope::run($this->context, function (): void {
                $this->insert('A');
                // Releasing our own savepoint makes the scope's ROLLBACK TO fail, so
                // the write above can no longer be undone at the savepoint.
                $this->connection->getPDO()->exec('RELEASE SAVEPOINT ' . $this->currentSavepointName());
                StockWriteScope::abort('x');
            });
        } catch (\Throwable $e) {
            $caught = $e;
        }

        self::assertInstanceOf(\LogicException::class, $caught);
        self::assertSame('Stock write abort could not be undone.', $caught->getMessage());
        self::assertInstanceOf(\PDOException::class, $caught->getPrevious());
        // The standalone transaction took its failure path: nothing was committed.
        self::assertSame(0, $this->rows('A'));
        self::assertSame(0, $this->level());
    }

    public function testInnerRunAbortReturnsResultAndOuterWriteCommits(): void
    {
        $inner = null;

        $outer = StockWriteScope::run($this->context, function () use (&$inner): string {
            $this->insert('O');
            $inner = StockWriteScope::run($this->context, function (): void {
                $this->insert('I');
                StockWriteScope::abort('x');
            });

            return 'outer-done';
        });

        self::assertSame('x', $inner);
        self::assertSame('outer-done', $outer);
        self::assertSame(1, $this->rows('O'));
        self::assertSame(0, $this->rows('I'));
        self::assertSame(0, $this->level());
    }

    public function testInnerRunFailureUnwindsBothScopes(): void
    {
        $original = new \RuntimeException('inner failure');
        $caught = null;

        try {
            StockWriteScope::run($this->context, function () use ($original): void {
                $this->insert('O');
                StockWriteScope::run($this->context, function () use ($original): void {
                    $this->insert('I');
                    throw $original;
                });
            });
        } catch (\Throwable $e) {
            $caught = $e;
        }

        self::assertSame($original, $caught);
        self::assertSame(0, $this->rows('O'));
        self::assertSame(0, $this->rows('I'));
        self::assertSame(0, $this->level());
    }

    private function insert(string $label): void
    {
        $this->connection->getPDO()
            ->prepare('INSERT INTO ws_probe (label) VALUES (?)')
            ->execute([$label]);
    }

    private function rows(string $label): int
    {
        $statement = $this->connection->getPDO()->prepare('SELECT COUNT(*) FROM ws_probe WHERE label = ?');
        $statement->execute([$label]);

        return (int) $statement->fetchColumn();
    }

    private function level(): int
    {
        return $this->connection->getTransactionManager()->getLevel();
    }

    /**
     * Test seam via reflection (keeps the public API closed): the innermost open
     * scope's savepoint is always the one named from the current counter value.
     */
    private function currentSavepointName(): string
    {
        $counter = (new \ReflectionProperty(StockWriteScope::class, 'savepointCounter'))->getValue();

        return 'stock_ws_' . $counter;
    }
}
