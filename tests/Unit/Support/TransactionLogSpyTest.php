<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Support;

use Glueful\Database\Connection;
use Glueful\Database\Exceptions\DeadlockException;
use Glueful\Extensions\Commerce\Tests\Support\TransactionLogSpy;
use PHPUnit\Framework\TestCase;

/**
 * C13: positive self-tests of {@see TransactionLogSpy}. The spy reaches the
 * TransactionManager's private logger by reflection and recognises a replay
 * by the manager's literal log message, so a framework change to either
 * would make it record nothing; every "nothing was replayed" / "nothing was
 * logged" assertion built on it (the race children's `attempts` and
 * `retries`, the spy-logger tests) would then pass vacuously. These fail
 * loudly instead. SQLite in memory, so they run on every lane.
 */
final class TransactionLogSpyTest extends TestCase
{
    public function testAReplayedRetryableFailureIsCountedWithItsMessage(): void
    {
        $connection = $this->connection();
        $spy = TransactionLogSpy::attach($connection);
        $runs = 0;

        $result = $connection->transaction(static function () use (&$runs): string {
            if (++$runs === 1) {
                throw new DeadlockException('SQLSTATE[40P01]: forced deadlock for the spy');
            }

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(2, $runs, 'the framework replayed the work once');
        self::assertSame(
            ['SQLSTATE[40P01]: forced deadlock for the spy'],
            $spy->retries(),
            'the spy counts the replay and keeps the failure behind it'
        );
        self::assertSame([], $spy->errors());
    }

    public function testAFailedTransactionIsRecordedAtErrorLevel(): void
    {
        $connection = $this->connection();
        $spy = TransactionLogSpy::attach($connection);

        try {
            $connection->transaction(static function (): void {
                throw new \RuntimeException('not retryable');
            });
            self::fail('Expected the failure to propagate.');
        } catch (\RuntimeException $e) {
            self::assertSame('not retryable', $e->getMessage());
        }

        self::assertSame(['Transaction failed'], $spy->errors());
        self::assertSame([], $spy->retries());
    }

    private function connection(): Connection
    {
        return new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => ':memory:'],
            'pooling' => ['enabled' => false],
            'retry' => ['max_attempts' => 3, 'backoff_base_ms' => 0],
        ]);
    }
}
