<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Orders;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundInput;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundService;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Commerce\Tests\Support\TransactionLogSpy;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use PHPUnit\Framework\TestCase;

/**
 * A28 on the server lanes (PostgreSQL, MySQL 5.7 / 8.0): a refund whose
 * idempotency key is inserted by a concurrent request between this request's
 * re-probe and its own insert. The insert runs in a savepoint-guarded inner
 * scope, the duplicate is undone there, the winner is re-read with a locking
 * read and replayed: the same answer as before, but nothing is logged as
 * "Transaction failed" (the old \PDOException backstop only ran after the
 * framework transaction had failed and logged it), and nothing of this
 * request (its refund row, its order totals) is kept.
 *
 * The competitor is a second session that inserts and commits the winning row
 * just before this request's insert (a query interceptor). SQLite cannot run
 * it: the request's order claim already holds the write lock the second
 * session would need.
 */
final class RefundIdempotencyRaceServerLaneTest extends TestCase
{
    private const TENANT = 'a28refrace01';
    private const ORDER = 'a28order0001';
    private const KEY = 'a28-refund-key';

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
        if (isset($this->caller)) {
            $this->purge();
        }
        parent::tearDown();
    }

    public function testARefundThatLosesTheSameKeyInsertRaceReplaysTheWinnerWithoutLogging(): void
    {
        $this->seedPaidOrder();
        $input = new RefundInput(500, 'return', [], false);
        $fingerprint = RefundService::fingerprint(self::ORDER, $input);
        $competitor = $this->competitor;
        $fired = false;
        QueryExecutor::addQueryInterceptorCallback(
            static function (string $sql) use ($competitor, $fingerprint, &$fired): void {
                if ($fired || stripos($sql, 'insert into') === false || stripos($sql, 'commerce_refunds') === false) {
                    return;
                }
                $fired = true;
                $competitor->getPDO()->prepare(
                    'INSERT INTO commerce_refunds (uuid, tenant_uuid, order_uuid, idempotency_key, '
                        . 'request_fingerprint, amount, currency, method, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute(['a28winner001', self::TENANT, self::ORDER, self::KEY, $fingerprint, 500, 'USD',
                    'manual', 'completed']);
            }
        );
        $log = TransactionLogSpy::attach($this->caller);

        $refund = $this->refunds()->issue(ServerLane::context($this->caller), self::ORDER, $input, self::KEY);

        self::assertTrue($fired, 'the competitor must have inserted to prove this test raced');
        self::assertSame('a28winner001', $refund['uuid'], 'the winner is replayed');
        self::assertSame([], $log->errors());
        self::assertSame(
            1,
            $this->caller->table('commerce_refunds')->where('tenant_uuid', '=', self::TENANT)->count(),
            'this request kept no refund row of its own'
        );
        $order = $this->caller->table('commerce_orders')->where('uuid', '=', self::ORDER)->first();
        self::assertIsArray($order);
        self::assertSame('paid', (string) $order['status']);
        self::assertSame(0, $this->caller->getTransactionManager()->getLevel());
    }

    /**
     * R9 (batch A3 review, Minor 3): the replayed winner has lines. The winner's
     * row and line commit after this request's snapshot was taken (its re-probe
     * after the order claim is a plain read), so on MySQL REPEATABLE READ a
     * plain read of the lines answers from that snapshot and returns none,
     * although the locking re-read found the row. The lines are read with a
     * locking (current) read in that branch, so the replay carries them on
     * every engine.
     */
    public function testAReplayedInsertRaceWinnerCarriesItsLines(): void
    {
        $this->seedPaidOrder();
        $input = new RefundInput(500, 'return', [], false);
        $fingerprint = RefundService::fingerprint(self::ORDER, $input);
        $competitor = $this->competitor;
        $fired = false;
        QueryExecutor::addQueryInterceptorCallback(
            static function (string $sql) use ($competitor, $fingerprint, &$fired): void {
                if ($fired || stripos($sql, 'insert into') === false || stripos($sql, 'commerce_refunds') === false) {
                    return;
                }
                $fired = true;
                $competitor->getPDO()->prepare(
                    'INSERT INTO commerce_refunds (uuid, tenant_uuid, order_uuid, idempotency_key, '
                        . 'request_fingerprint, amount, currency, method, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute(['a28winner002', self::TENANT, self::ORDER, self::KEY, $fingerprint, 500, 'USD',
                    'manual', 'completed']);
                $competitor->getPDO()->prepare(
                    'INSERT INTO commerce_refund_lines (refund_uuid, order_line_uuid, quantity, amount) '
                        . 'VALUES (?, ?, ?, ?)'
                )->execute(['a28winner002', 'a28line00001', 1, 500]);
            }
        );

        $refund = $this->refunds()->issue(ServerLane::context($this->caller), self::ORDER, $input, self::KEY);

        self::assertTrue($fired, 'the competitor must have inserted to prove this test raced');
        self::assertSame('a28winner002', $refund['uuid'], 'the winner is replayed');
        self::assertIsArray($refund['lines']);
        self::assertCount(1, $refund['lines'], 'the winner\'s committed line is replayed');
        self::assertSame('a28line00001', (string) $refund['lines'][0]['order_line_uuid']);
        self::assertSame(500, (int) $refund['lines'][0]['amount']);
    }

    private function refunds(): RefundService
    {
        $tenants = new class (self::TENANT) implements CurrentTenantResolver {
            public function __construct(private string $tenant)
            {
            }

            public function tenantUuid(ApplicationContext $context): string
            {
                return $this->tenant;
            }
        };

        return new RefundService(new OrderRepository(), new RefundRepository(), new StockRepository(), $tenants);
    }

    private function seedPaidOrder(): void
    {
        $this->caller->table('commerce_orders')->insert([
            'uuid' => self::ORDER,
            'tenant_uuid' => self::TENANT,
            'order_number' => 'ORD-A28-1',
            'status' => 'paid',
            'origin' => 'admin',
            'fulfillment_status' => 'unfulfilled',
            'marketplace_partitioned' => false,
            'email' => 'buyer@example.com',
            'currency' => 'USD',
            'subtotal' => 1000,
            'grand_total' => 1000,
            'placed_at' => '2026-08-11 07:00:00',
        ]);
    }

    private function purge(): void
    {
        $refunds = $this->caller->table('commerce_refunds')->select(['uuid'])
            ->where('tenant_uuid', '=', self::TENANT)->get();
        foreach ($refunds as $row) {
            $this->caller->table('commerce_refund_lines')->where('refund_uuid', '=', (string) $row['uuid'])->delete();
        }
        $this->caller->table('commerce_refunds')->where('tenant_uuid', '=', self::TENANT)->delete();
        $this->caller->table('commerce_order_events')->where('order_uuid', '=', self::ORDER)->delete();
        $this->caller->table('commerce_orders')->where('tenant_uuid', '=', self::TENANT)->delete();
    }
}
