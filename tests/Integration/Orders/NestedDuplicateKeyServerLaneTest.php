<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Orders;

use Glueful\Database\Connection;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Extensions\Commerce\Orders\DraftAttemptRepository;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Commerce\Tests\Support\TransactionLogSpy;
use PHPUnit\Framework\TestCase;

/**
 * A27 on the server lanes (PostgreSQL, MySQL 5.7 / 8.0): the duplicate-key
 * paths of {@see OrderNumberGenerator::next()} and
 * {@see DraftAttemptRepository::claimOrReplay()} run NESTED in the caller's
 * open transaction (finalize, checkout) without a nested
 * `Connection::transaction()`, so a handled duplicate is not logged as
 * "Transaction failed" and the caller's transaction stays usable and commits.
 *
 * The competing writer is a second session that inserts and commits the
 * conflicting row just before the caller's own insert runs (a query
 * interceptor). SQLite cannot run this nested: the caller's open transaction
 * holds a lock that blocks the second session's write; its standalone case is
 * covered in OrderNumberGeneratorTest / DraftAttemptRepositoryTest.
 */
final class NestedDuplicateKeyServerLaneTest extends TestCase
{
    private const TENANT = 'a27nestdup01';

    private Connection $caller;
    private Connection $competitor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->caller = ServerLane::migratedConnection();
        $this->competitor = ServerLane::connection();
        $this->purge();
    }

    protected function tearDown(): void
    {
        QueryExecutor::clearQueryInterceptors();
        $this->purge();
        parent::tearDown();
    }

    /**
     * PostgreSQL only: on MySQL REPEATABLE READ the caller's failed increment (an
     * UPDATE matching no row) takes a gap lock on the tenant's sequence range, so
     * the competitor's insert waits for the caller instead of committing first;
     * two first allocations there meet as a gap-lock deadlock, which is
     * retryable and replayed, not as this duplicate.
     */
    public function testANestedFirstAllocationThatLosesTheInsertRaceIsNotLogged(): void
    {
        if (ServerLane::driver() === 'mysql') {
            self::markTestSkipped('MySQL gap locks make the competitor wait; no duplicate to handle.');
        }

        $this->competeBeforeInsertInto(
            'commerce_sequences',
            'INSERT INTO commerce_sequences (tenant_uuid, name, value) VALUES (?, ?, ?)',
            [self::TENANT, 'order', 1]
        );

        $number = $this->inCallersTransaction(
            fn () => (new OrderNumberGenerator())->next(ServerLane::context($this->caller), self::TENANT)
        );

        self::assertSame('ORD-000002', $number, 'fell back to incrementing the winner\'s row');
    }

    public function testANestedDraftAttemptClaimThatLosesTheInsertRaceIsNotLogged(): void
    {
        $this->competeBeforeInsertInto(
            'commerce_order_draft_attempts',
            'INSERT INTO commerce_order_draft_attempts '
                . '(tenant_uuid, idempotency_key, request_fingerprint, order_uuid, status) VALUES (?, ?, ?, ?, ?)',
            [self::TENANT, 'a27-key', 'fp-winner', 'a27winner001', 'pending']
        );

        $claim = $this->inCallersTransaction(
            fn () => (new DraftAttemptRepository())->claimOrReplay(
                ServerLane::context($this->caller),
                self::TENANT,
                'a27-key',
                'fp-loser',
                'a27loser0001'
            )
        );

        self::assertSame('fingerprint_mismatch', $claim['state']);
        self::assertSame('a27winner001', $claim['attempt']['order_uuid']);
    }

    /**
     * Runs `$call` inside an open transaction of the caller's connection, then a
     * further write, and commits: asserts nothing was logged at error level and
     * the transaction was still usable.
     */
    private function inCallersTransaction(callable $call): mixed
    {
        $log = TransactionLogSpy::attach($this->caller);
        $manager = $this->caller->getTransactionManager();
        $manager->begin();
        try {
            $result = $call();
            $this->caller->table('commerce_sequences')->insert([
                'tenant_uuid' => self::TENANT,
                'name' => 'a27-after',
                'value' => 1,
            ]);
            $manager->commit();
        } catch (\Throwable $e) {
            $manager->rollback();
            throw $e;
        }

        self::assertSame([], $log->errors());
        self::assertSame(
            1,
            $this->caller->table('commerce_sequences')
                ->where('tenant_uuid', '=', self::TENANT)
                ->where('name', '=', 'a27-after')
                ->count(),
            'the caller\'s transaction stayed usable and committed'
        );

        return $result;
    }

    /** @param list<mixed> $bindings */
    private function competeBeforeInsertInto(string $table, string $insert, array $bindings): void
    {
        $competitor = $this->competitor;
        $fired = false;
        QueryExecutor::addQueryInterceptorCallback(
            static function (string $sql) use ($competitor, $table, $insert, $bindings, &$fired): void {
                if ($fired || stripos($sql, 'insert into') === false || stripos($sql, $table) === false) {
                    return;
                }
                $fired = true;
                // Raw PDO: bypasses the interceptor and autocommits.
                $competitor->getPDO()->prepare($insert)->execute($bindings);
            }
        );
    }

    private function purge(): void
    {
        $this->caller->table('commerce_sequences')->where('tenant_uuid', '=', self::TENANT)->delete();
        $this->caller->table('commerce_order_draft_attempts')->where('tenant_uuid', '=', self::TENANT)->delete();
    }
}
