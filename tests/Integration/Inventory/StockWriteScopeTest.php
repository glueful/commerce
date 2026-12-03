<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Database\Exceptions\DeadlockException;
use Glueful\Extensions\Commerce\Inventory\StockWriteScope;
use Glueful\Extensions\Commerce\Tests\Support\TransactionLogSpy;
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
    /** @var \PDO&object{executed: list<string>} */
    private \PDO $recording;

    protected function setUp(): void
    {
        parent::setUp();

        // The connection's PDO records every statement sent through exec(), which is
        // how StockWriteScope opens and ends its savepoints; tests that must destroy
        // the scope's savepoint read its name from there (no reflection).
        $pdo = new class ('sqlite::memory:') extends \PDO {
            /** @var list<string> */
            public array $executed = [];

            public function exec(string $statement): int|false
            {
                $this->executed[] = $statement;

                return parent::exec($statement);
            }
        };
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->recording = $pdo;
        $this->connection = new class ($pdo) extends Connection {
            public function __construct(private \PDO $recording)
            {
                parent::__construct([
                    'engine' => 'sqlite',
                    'sqlite' => ['primary' => ':memory:'],
                    'pooling' => ['enabled' => false],
                    'retry' => ['max_attempts' => 3, 'backoff_base_ms' => 0],
                ]);
            }

            public function getPDO(): \PDO
            {
                return $this->recording;
            }
        };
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

    /**
     * A1: a business refusal undoes the work like abort(), and the exception is
     * thrown only after the standalone framework transaction committed (empty),
     * so the manager never logs it as "Transaction failed".
     */
    public function testStandaloneRefusalIsThrownUnchangedAfterTheTransaction(): void
    {
        $spy = TransactionLogSpy::attach($this->connection);
        $refusal = new \DomainException('refused');
        $rolledBack = false;
        $caught = null;

        try {
            StockWriteScope::run($this->context, function () use ($refusal, &$rolledBack): void {
                $this->connection->afterRollback(static function () use (&$rolledBack): void {
                    $rolledBack = true;
                });
                $this->insert('A');
                StockWriteScope::refuse($refusal);
            });
        } catch (\Throwable $e) {
            $caught = $e;
        }

        self::assertSame($refusal, $caught);
        self::assertSame(0, $this->rows('A'));
        self::assertSame(0, $this->level());
        self::assertFalse($rolledBack, 'the framework transaction committed instead of rolling back');
        self::assertSame([], $spy->errors());
    }

    /** A1: a refusal from a nested run() is a refusal for every enclosing run() too. */
    public function testRefusalFromANestedRunUnwindsTheOuterRunWithoutAFailureLog(): void
    {
        $spy = TransactionLogSpy::attach($this->connection);
        $refusal = new \DomainException('inner refused');
        $caught = null;

        try {
            StockWriteScope::run($this->context, function () use ($refusal): void {
                $this->insert('O');
                StockWriteScope::run($this->context, function () use ($refusal): void {
                    $this->insert('I');
                    StockWriteScope::refuse($refusal);
                });
            });
        } catch (\Throwable $e) {
            $caught = $e;
        }

        self::assertSame($refusal, $caught);
        self::assertSame(0, $this->rows('O'));
        self::assertSame(0, $this->rows('I'));
        self::assertSame(0, $this->level());
        self::assertSame([], $spy->errors());
    }

    /** A1: nested in a caller's transaction, only the scope's own work is undone. */
    public function testNestedRefusalLeavesTheCallersTransactionUsable(): void
    {
        $manager = $this->connection->getTransactionManager();
        $manager->begin();
        $this->insert('X');
        $refusal = new \DomainException('refused');

        try {
            StockWriteScope::run($this->context, function () use ($refusal): void {
                $this->insert('Y');
                StockWriteScope::refuse($refusal);
            });
            self::fail('Expected the refusal.');
        } catch (\DomainException $e) {
            self::assertSame($refusal, $e);
        }

        self::assertSame(1, $this->level());
        $manager->commit();
        self::assertSame(1, $this->rows('X'));
        self::assertSame(0, $this->rows('Y'));
    }

    /**
     * A standalone run owns its transaction, so a callback its aborted work
     * registered is discarded with that transaction: no guard failure, the
     * abort's result is returned, the callback never fires and nothing is
     * logged at error level.
     */
    public function testStandaloneAbortDiscardsTheCallbackItsWorkRegistered(): void
    {
        $log = TransactionLogSpy::attach($this->connection);
        $fired = 0;

        $result = StockWriteScope::run($this->context, function () use (&$fired): void {
            $this->insert('A');
            $this->connection->afterCommit(static function () use (&$fired): void {
                $fired++;
            });
            StockWriteScope::abort('short');
        });

        self::assertSame('short', $result);
        self::assertSame(0, $fired, 'the aborted work\'s callback was discarded');
        self::assertSame(0, $this->rows('A'));
        self::assertSame(0, $this->level());
        self::assertSame(0, $this->connection->getTransactionManager()->getPendingCommitCallbackCount());
        self::assertSame([], $log->errors());
    }

    /**
     * The checkout / finalize / refund shape (A21): nested stock writes commit
     * their savepoints and register callbacks, then the standalone boundary
     * refuses. The refusal reaches the caller unchanged, nothing is kept, no
     * callback fires and nothing is logged at error level.
     */
    public function testStandaloneRefusalAfterNestedCallbacksDiscardsThem(): void
    {
        $log = TransactionLogSpy::attach($this->connection);
        $fired = 0;
        $refusal = new \DomainException('short on line 2');

        try {
            StockWriteScope::run($this->context, function () use (&$fired, $refusal): void {
                StockWriteScope::run($this->context, function () use (&$fired): void {
                    $this->insert('L1');
                    $this->connection->afterCommit(static function () use (&$fired): void {
                        $fired++;
                    });
                });
                StockWriteScope::refuse($refusal);
            });
            self::fail('Expected the refusal.');
        } catch (\DomainException $e) {
            self::assertSame($refusal, $e);
        }

        self::assertSame(0, $fired);
        self::assertSame(0, $this->rows('L1'));
        self::assertSame(0, $this->level());
        self::assertSame([], $log->errors());

        // The manager is usable afterwards and a later commit fires nothing stale.
        StockWriteScope::run($this->context, fn () => $this->insert('later'));
        self::assertSame(0, $fired);
        self::assertSame(1, $this->rows('later'));
    }

    /**
     * Nested, a callback registered DIRECTLY with the manager sits at the
     * caller's level and cannot be discarded: an abort after the work
     * registered one is a programming error, caught by the guard. A15/R3: the
     * guard is unconditional, so it fires with zend.assertions off, which these
     * tests switch to (a guard reverted to assert() would fail them).
     */
    public function testNestedAbortAfterRegisteringAnAfterCommitCallbackFailsTheGuard(): void
    {
        $manager = $this->connection->getTransactionManager();
        $manager->begin();
        $caught = null;

        try {
            $this->withAssertionsOff(function (): void {
                StockWriteScope::run($this->context, function (): void {
                    $this->insert('A');
                    $this->connection->afterCommit(static function (): void {
                    });
                    StockWriteScope::abort(false);
                });
            });
        } catch (\Throwable $e) {
            $caught = $e;
        } finally {
            $manager->rollback();
        }

        self::assertInstanceOf(\LogicException::class, $caught);
        self::assertStringContainsString('afterCommit', $caught->getMessage());
        self::assertSame(0, $this->rows('A'));
        self::assertSame(0, $this->level());
    }

    public function testNestedRefusalAfterRegisteringAnAfterCommitCallbackFailsTheGuard(): void
    {
        $manager = $this->connection->getTransactionManager();
        $manager->begin();

        try {
            $this->withAssertionsOff(function (): void {
                StockWriteScope::run($this->context, function (): void {
                    $this->connection->afterCommit(static function (): void {
                    });
                    StockWriteScope::refuse(new \DomainException('refused'));
                });
            });
            self::fail('Expected the guard to fire.');
        } catch (\LogicException $e) {
            self::assertNotInstanceOf(\DomainException::class, $e);
            self::assertStringContainsString('afterCommit', $e->getMessage());
        } finally {
            $manager->rollback();
        }
    }

    /**
     * A26: nested, a scope-held callback (StockWriteScope::afterCommit) of work
     * that completed is dropped when an enclosing scope refuses or aborts, just
     * as standalone: the refusal (not the guard) reaches the caller, nothing
     * stays pending, and the caller's later commit fires nothing.
     */
    public function testNestedRefusalAfterScopeHeldCallbacksDiscardsThem(): void
    {
        $manager = $this->connection->getTransactionManager();
        $fired = 0;
        $refusal = new \DomainException('short on line 2');
        $manager->begin();

        try {
            StockWriteScope::run($this->context, function () use (&$fired, $refusal): void {
                StockWriteScope::run($this->context, function () use (&$fired): void {
                    $this->insert('L1');
                    StockWriteScope::afterCommit($this->context, static function () use (&$fired): void {
                        $fired++;
                    });
                });
                StockWriteScope::refuse($refusal);
            });
            self::fail('Expected the refusal.');
        } catch (\DomainException $e) {
            self::assertSame($refusal, $e);
        }

        try {
            $outcome = StockWriteScope::run($this->context, function () use (&$fired): void {
                StockWriteScope::afterCommit($this->context, static function () use (&$fired): void {
                    $fired++;
                });
                StockWriteScope::abort('short');
            });
            self::assertSame('short', $outcome);
            self::assertSame(1, $manager->getLevel(), 'the caller\'s transaction is still open');
            self::assertSame(0, $manager->getPendingCommitCallbackCount());
        } finally {
            $manager->commit();
        }

        self::assertSame(0, $fired);
        self::assertSame(0, $this->rows('L1'));
    }

    /** A26: standalone, a scope-held callback of aborted work is dropped too; nothing is logged. */
    public function testStandaloneAbortDropsAScopeHeldCallback(): void
    {
        $log = TransactionLogSpy::attach($this->connection);
        $fired = 0;

        $result = StockWriteScope::run($this->context, function () use (&$fired): void {
            $this->insert('A');
            StockWriteScope::afterCommit($this->context, static function () use (&$fired): void {
                $fired++;
            });
            StockWriteScope::abort('short');
        });

        self::assertSame('short', $result);
        self::assertSame(0, $fired);
        self::assertSame(0, $this->rows('A'));
        self::assertSame([], $log->errors());
    }

    /**
     * A26: a scope-held callback of completed work fires once, at the real
     * commit, never earlier; if the caller's transaction rolls back it never
     * fires. Outside any scope it behaves like db()->afterCommit().
     */
    public function testScopeHeldCallbackFiresOnlyAtTheRealCommit(): void
    {
        $manager = $this->connection->getTransactionManager();
        $fired = [];
        $register = function (string $label) use (&$fired): void {
            StockWriteScope::run($this->context, function () use (&$fired, $label): void {
                StockWriteScope::run($this->context, function () use (&$fired, $label): void {
                    StockWriteScope::afterCommit($this->context, static function () use (&$fired, $label): void {
                        $fired[] = $label;
                    });
                });
            });
        };

        $manager->begin();
        $register('committed');
        self::assertSame([], $fired, 'not before the commit');
        self::assertSame(1, $manager->getPendingCommitCallbackCount(), 'handed to the manager');
        $manager->commit();

        $manager->begin();
        $register('rolled back');
        $manager->rollback();

        $register('standalone');

        StockWriteScope::afterCommit($this->context, static function () use (&$fired): void {
            $fired[] = 'no transaction';
        });

        self::assertSame(['committed', 'standalone', 'no transaction'], $fired);
    }

    /**
     * A26: a transaction frame opened INSIDE a scope owns what is registered in
     * it: a scope-held callback registered there goes to the manager at that
     * frame's level, so the frame's rollback drops it.
     */
    public function testACallbackRegisteredInAFrameOpenedInsideTheScopeFollowsThatFrame(): void
    {
        $manager = $this->connection->getTransactionManager();
        $fired = 0;

        StockWriteScope::run($this->context, function () use ($manager, &$fired): void {
            $manager->begin();
            StockWriteScope::afterCommit($this->context, static function () use (&$fired): void {
                $fired++;
            });
            $manager->rollback();
        });

        self::assertSame(0, $fired);
    }

    /**
     * R2: the standalone discard (rollback + begin) is only correct at manager
     * level 1. Work that leaked a transaction frame of its own and then aborted
     * after a direct manager callback is the guard's case, never a silent
     * partial discard.
     */
    public function testStandaloneDiscardRefusesWhenTheWorkLeakedATransactionFrame(): void
    {
        $manager = $this->connection->getTransactionManager();
        $caught = null;

        try {
            StockWriteScope::run($this->context, function () use ($manager): void {
                $this->connection->afterCommit(static function (): void {
                });
                $manager->begin();
                StockWriteScope::abort(false);
            });
        } catch (\Throwable $e) {
            $caught = $e;
        }

        while ($manager->getLevel() > 0) {
            try {
                $manager->rollback();
            } catch (\Throwable) {
                $this->connection->getPDO()->rollBack();
                break;
            }
        }

        self::assertInstanceOf(\LogicException::class, $caught);
        self::assertStringContainsString('afterCommit', $caught->getMessage());
    }

    /** A12: callbacks registered before the run, or after a clean inner abort, are not the aborted work's. */
    public function testGuardIgnoresCallbacksTheAbortedWorkDidNotRegister(): void
    {
        $fired = 0;

        $result = StockWriteScope::run($this->context, function () use (&$fired): string {
            $this->connection->afterCommit(static function () use (&$fired): void {
                $fired++;
            });
            $inner = StockWriteScope::run($this->context, function (): void {
                $this->insert('I');
                StockWriteScope::abort('short');
            });
            $this->insert('O');

            return (string) $inner;
        });

        self::assertSame('short', $result);
        self::assertSame(1, $fired);
        self::assertSame(1, $this->rows('O'));
        self::assertSame(0, $this->rows('I'));
    }

    /**
     * Runs `$body` with zend.assertions switched off (R3), so a guard written as
     * assert() would not fire. Restored afterwards. When assertions are compiled
     * out (-1) they cannot be switched and are already off.
     */
    private function withAssertionsOff(callable $body): void
    {
        $previous = ini_get('zend.assertions');
        if ($previous === '-1' || $previous === false) {
            $body();

            return;
        }

        ini_set('zend.assertions', '0');
        try {
            $body();
        } finally {
            ini_set('zend.assertions', $previous);
        }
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

    /**
     * F8: the shared duplicate-key shape. The duplicate is undone at the inner savepoint
     * (with the inner work's other writes), handed to the handler, whose result is
     * returned; the outer scope's own work commits and nothing is logged as a failure.
     */
    public function testRunCatchingDuplicateUndoesTheInnerWorkAndHandsTheViolationOver(): void
    {
        $this->createUniqueProbe();
        $log = TransactionLogSpy::attach($this->connection);
        $seen = null;

        $result = StockWriteScope::run($this->context, function () use (&$seen): string {
            $this->insertUnique('A');

            return StockWriteScope::runCatchingDuplicate(
                $this->context,
                function (): string {
                    $this->insert('inner');
                    $this->insertUnique('A');

                    return 'inserted';
                },
                static function (ConstraintViolationException $violation) use (&$seen): string {
                    $seen = $violation;

                    return 'duplicate';
                }
            );
        });

        self::assertSame('duplicate', $result);
        self::assertInstanceOf(ConstraintViolationException::class, $seen);
        self::assertSame(1, $this->uniqueRows('A'));
        self::assertSame(0, $this->rows('inner'), 'the inner work is undone with the duplicate');
        self::assertSame(0, $this->level());
        self::assertSame([], $log->errors());
    }

    public function testRunCatchingDuplicateReturnsTheWritesResultWhenThereIsNoDuplicate(): void
    {
        $this->createUniqueProbe();

        $result = StockWriteScope::run($this->context, fn (): string => StockWriteScope::runCatchingDuplicate(
            $this->context,
            function (): string {
                $this->insertUnique('A');

                return 'inserted';
            },
            static fn (): string => 'duplicate'
        ));

        self::assertSame('inserted', $result);
        self::assertSame(1, $this->uniqueRows('A'));
    }

    public function testInsertOrFindWinnerReturnsNullTheWinnerOrRethrows(): void
    {
        $this->createUniqueProbe();
        $winner = ['label' => 'A'];

        $fresh = StockWriteScope::run($this->context, fn (): ?array => StockWriteScope::insertOrFindWinner(
            $this->context,
            fn () => $this->insertUnique('A'),
            static fn (): ?array => $winner
        ));
        self::assertNull($fresh, 'inserted');

        $raced = StockWriteScope::run($this->context, fn (): ?array => StockWriteScope::insertOrFindWinner(
            $this->context,
            fn () => $this->insertUnique('A'),
            static fn (): ?array => $winner
        ));
        self::assertSame($winner, $raced, 'the duplicate resolves to the winner');

        $this->expectException(ConstraintViolationException::class);
        StockWriteScope::run($this->context, fn (): ?array => StockWriteScope::insertOrFindWinner(
            $this->context,
            fn () => $this->insertUnique('A'),
            static fn (): ?array => null
        ));
    }

    private function createUniqueProbe(): void
    {
        $this->connection->getPDO()->exec('CREATE TABLE ws_unique (label TEXT NOT NULL UNIQUE)');
    }

    private function insertUnique(string $label): void
    {
        $this->connection->table('ws_unique')->insert(['label' => $label]);
    }

    private function uniqueRows(string $label): int
    {
        $statement = $this->connection->getPDO()->prepare('SELECT COUNT(*) FROM ws_unique WHERE label = ?');
        $statement->execute([$label]);

        return (int) $statement->fetchColumn();
    }

    private function level(): int
    {
        return $this->connection->getTransactionManager()->getLevel();
    }

    /**
     * The innermost scope savepoint still open, from the statements the scope
     * sent: `SAVEPOINT stock_ws_N` opens one, `RELEASE SAVEPOINT stock_ws_N`
     * ends it (after a `ROLLBACK TO` too). Public behaviour only: no reflection.
     */
    private function currentSavepointName(): string
    {
        $open = [];
        foreach ($this->recording->executed as $statement) {
            if (preg_match('/^SAVEPOINT (stock_ws_\d+)$/', $statement, $match) === 1) {
                $open[] = $match[1];
            } elseif (preg_match('/^RELEASE SAVEPOINT (stock_ws_\d+)$/', $statement, $match) === 1) {
                $open = array_values(array_diff($open, [$match[1]]));
            }
        }
        self::assertNotSame([], $open, 'a stock scope savepoint is open');

        return $open[array_key_last($open)];
    }
}
