<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Refunds;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Events\EventDispatcher;
use Glueful\Events\EventService;
use Glueful\Events\ListenerProvider;
use Glueful\Extensions\Commerce\Events\RefundCompleted;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\IdempotencyConflictException;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundInput;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundRepository;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundService;
use Glueful\Extensions\Commerce\Orders\Refunds\RefundValidationException;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Contracts\Payments\PayableReference;
use Glueful\Extensions\Contracts\Payments\RefundCollector;
use Glueful\Extensions\Contracts\Payments\RefundRequest;
use Glueful\Extensions\Contracts\Payments\RefundResult;

/**
 * Refund line rules (Commerce 1.21.0): the per-line returnable-quantity bound (always, not
 * only when restocking), the shipping-remainder bound on the part of a line-attributed refund
 * not assigned to lines, and per-line restock.
 *
 * The seeded order: line A (2 × 1000), line B (1 × 500), shipping 500, grand total 3000.
 */
final class RefundLineRulesTest extends CommerceTestCase
{
    private const ORDER = 'rlrorder0001';
    private const LINE_A = 'rlrlinea0001';
    private const LINE_B = 'rlrlineb0001';
    private const VARIANT_A = 'rlrvara00001';
    private const VARIANT_B = 'rlrvarb00001';

    protected function setUp(): void
    {
        parent::setUp();

        $stock = new StockRepository();
        foreach ([self::VARIANT_A, self::VARIANT_B] as $variant) {
            $stock->ensureRow($this->context, '', $variant, true);
            $stock->increment($this->context, '', $variant, 5);
        }

        $this->connection->table('commerce_orders')->insert([
            'uuid' => self::ORDER,
            'tenant_uuid' => '',
            'order_number' => 'ORD-RLR-1',
            'status' => 'paid',
            'email' => 'buyer@example.com',
            'guest_token_hash' => str_repeat('a', 64),
            'currency' => 'USD',
            'subtotal' => 2500,
            'shipping_total' => 500,
            'grand_total' => 3000,
        ]);
        $this->seedLine(self::LINE_A, self::VARIANT_A, 1000, 2);
        $this->seedLine(self::LINE_B, self::VARIANT_B, 500, 1);
    }

    // --- quantity bound ---------------------------------------------------

    public function testNegativeQuantityIsRefused(): void
    {
        $this->assertRefused(
            'lines.0.quantity: must not be negative.',
            new RefundInput(100, null, [$this->line(self::LINE_A, -1, 100)], false)
        );
    }

    public function testQuantityOverTheRemainingIsRefusedWithoutRestockCountingEarlierNonRestockRefunds(): void
    {
        $this->assertRefused(
            'lines.0.quantity: exceeds the remaining returnable quantity.',
            new RefundInput(1000, null, [$this->line(self::LINE_A, 3, 1000)], false)
        );

        $this->issue(new RefundInput(1000, null, [$this->line(self::LINE_A, 1, 1000)], false));
        // One more unit is still returnable on line A …
        $this->issue(new RefundInput(500, null, [$this->line(self::LINE_A, 1, 500)], false), 'idem-second');

        // … and then none: both earlier refunds count though neither restocked.
        $this->assertRefused(
            'lines.0.quantity: exceeds the remaining returnable quantity.',
            new RefundInput(100, null, [$this->line(self::LINE_A, 1, 100)], false),
            'idem-third'
        );
        self::assertSame(5, $this->stockOf(self::VARIANT_A), 'no restock was requested');
    }

    public function testPendingGatewayRefundQuantityCountsAgainstTheBound(): void
    {
        $service = $this->service($this->collector([new RefundResult(RefundResult::PENDING)]));
        $pending = $service->issue(
            $this->context,
            self::ORDER,
            new RefundInput(1000, null, [$this->line(self::LINE_A, 2, 1000)], false),
            'idem-pending'
        );
        self::assertSame('pending', $pending['status']);

        $this->assertRefused(
            'lines.0.quantity: exceeds the remaining returnable quantity.',
            new RefundInput(100, null, [$this->line(self::LINE_A, 1, 100)], false),
            'idem-after-pending'
        );
    }

    public function testMoneyOnlyLineWithQuantityZeroIsAcceptedAndStored(): void
    {
        $refund = $this->issue(new RefundInput(300, null, [$this->line(self::LINE_A, 0, 300)], false));

        self::assertSame('completed', $refund['status']);
        $lines = (new RefundRepository())->linesFor($this->context, '', (string) $refund['uuid']);
        self::assertCount(1, $lines);
        self::assertSame(0, (int) $lines[0]['quantity']);
        self::assertSame(300, (int) $lines[0]['amount']);
        self::assertFalse($lines[0]['restock']);
        self::assertSame(5, $this->stockOf(self::VARIANT_A));
    }

    // --- shipping remainder bound -----------------------------------------

    public function testUnassignedPartIsBoundByTheRemainingShipping(): void
    {
        // 300 of 1300 is not assigned to lines: 200 of the 500 shipping remains.
        $this->issue(new RefundInput(1300, null, [$this->line(self::LINE_A, 1, 1000)], false));

        $this->assertRefused(
            'lines: the amount not assigned to lines exceeds the remaining refundable shipping.',
            new RefundInput(301, null, [$this->line(self::LINE_B, 0, 100)], false),
            'idem-201'
        );

        $second = $this->issue(
            new RefundInput(300, null, [$this->line(self::LINE_B, 0, 100)], false),
            'idem-200'
        );
        self::assertSame('completed', $second['status']);
    }

    public function testOlderLineLessRefundOverShippingLeavesZeroButAFullyAssignedRefundStillPasses(): void
    {
        // A line-less refund counts whole as unassigned: 800 > 500 shipping, so 0 remains.
        $this->issue(new RefundInput(800, 'goodwill', [], false));

        $this->assertRefused(
            'lines: the amount not assigned to lines exceeds the remaining refundable shipping.',
            new RefundInput(1000, null, [$this->line(self::LINE_A, 1, 999)], false),
            'idem-one-left'
        );

        $assigned = $this->issue(
            new RefundInput(1000, null, [$this->line(self::LINE_A, 1, 1000)], false),
            'idem-assigned'
        );
        self::assertSame('completed', $assigned['status']);
    }

    public function testLineLessFullRefundStillWorksAfterALineAttributedRefund(): void
    {
        $this->issue(new RefundInput(1500, null, [$this->line(self::LINE_A, 1, 1000)], false));

        $full = $this->issue(new RefundInput(null, 'rest', [], false), 'idem-full');

        self::assertSame(1500, (int) $full['amount']);
        $order = $this->connection->table('commerce_orders')->where('uuid', '=', self::ORDER)->first();
        self::assertNotNull($order);
        self::assertSame(3000, (int) $order['refunded_total']);
        self::assertSame('refunded', $order['status']);
    }

    // --- per-line restock -------------------------------------------------

    public function testPerLineRestockRestocksOnlyThatLine(): void
    {
        $refund = $this->issue(new RefundInput(1200, null, [
            $this->line(self::LINE_A, 1, 1000, true),
            $this->line(self::LINE_B, 0, 200),
        ], false));

        self::assertSame(6, $this->stockOf(self::VARIANT_A));
        self::assertSame(5, $this->stockOf(self::VARIANT_B));
        self::assertTrue((bool) $refund['restocked'], 'restocked = at least one line restocked');

        $byLine = $this->restockByLine((string) $refund['uuid']);
        self::assertSame([self::LINE_A => true, self::LINE_B => false], $byLine);
        self::assertSame(
            [self::LINE_A => true, self::LINE_B => false],
            array_column($refund['lines'], 'restock', 'order_line_uuid')
        );
    }

    public function testRestockTrueOnALineWithQuantityZeroIsRefused(): void
    {
        $this->assertRefused(
            'lines.0.quantity: must be greater than zero to restock.',
            new RefundInput(100, null, [$this->line(self::LINE_A, 0, 100, true)], false)
        );
    }

    public function testTopLevelRestockStaysTheDefaultForLinesThatDoNotSetTheirOwn(): void
    {
        // Unchanged: an inheriting line with quantity 0 is refused under top-level restock.
        $this->assertRefused(
            'lines.0.quantity: must be greater than zero to restock.',
            new RefundInput(100, null, [$this->line(self::LINE_A, 0, 100)], true)
        );
        // Unchanged: restock with no lines is refused.
        $this->assertRefused(
            'lines: required when restock is requested.',
            new RefundInput(100, null, [], true),
            'idem-no-lines'
        );

        // Line A inherits restock; line B opts out as a money-only line.
        $refund = $this->issue(new RefundInput(1100, null, [
            $this->line(self::LINE_A, 1, 1000),
            $this->line(self::LINE_B, 0, 100, false),
        ], true));

        self::assertSame(6, $this->stockOf(self::VARIANT_A));
        self::assertSame(5, $this->stockOf(self::VARIANT_B));
        self::assertSame(
            [self::LINE_A => true, self::LINE_B => false],
            $this->restockByLine((string) $refund['uuid'])
        );
    }

    public function testAllLinesOptingOutLeavesTheRefundNotRestocked(): void
    {
        $refund = $this->issue(new RefundInput(1000, null, [$this->line(self::LINE_A, 1, 1000, false)], true));

        self::assertFalse((bool) $refund['restocked']);
        self::assertSame(5, $this->stockOf(self::VARIANT_A));
    }

    public function testGatewayCompletionRestocksOnlyThePerLineRestockLinesAndEventCarriesThem(): void
    {
        $events = $this->captureRefundCompleted();
        $service = $this->service($this->collector([
            new RefundResult(RefundResult::COMPLETED, 'prov-1'),
        ]));

        $refund = $service->issue($this->context, self::ORDER, new RefundInput(1500, null, [
            $this->line(self::LINE_A, 1, 1000),
            $this->line(self::LINE_B, 1, 500, true),
        ], false), 'idem-gateway');

        self::assertSame('completed', $refund['status']);
        self::assertSame(5, $this->stockOf(self::VARIANT_A));
        self::assertSame(6, $this->stockOf(self::VARIANT_B));

        self::assertCount(1, $events->events);
        $eventLines = array_column($events->events[0]->refund['lines'], 'restock', 'order_line_uuid');
        self::assertSame([self::LINE_A => false, self::LINE_B => true], $eventLines);
    }

    public function testRefundListingCarriesPerLineRestock(): void
    {
        $this->issue(new RefundInput(1000, null, [$this->line(self::LINE_A, 1, 1000, true)], false));

        $listed = (new RefundRepository())->listForOrder($this->context, '', self::ORDER);
        self::assertCount(1, $listed);
        self::assertTrue($listed[0]['lines'][0]['restock']);
    }

    public function testReplayOfAPerLineRestockRequestMatchesAndADifferentFlagConflicts(): void
    {
        $input = new RefundInput(1000, null, [$this->line(self::LINE_A, 1, 1000, true)], false);
        $first = $this->issue($input, 'idem-replay');
        $again = $this->issue($input, 'idem-replay');
        self::assertSame($first['uuid'], $again['uuid']);
        self::assertSame(6, $this->stockOf(self::VARIANT_A), 'a replay never restocks twice');

        $this->expectException(IdempotencyConflictException::class);
        $this->issue(new RefundInput(1000, null, [$this->line(self::LINE_A, 1, 1000, false)], false), 'idem-replay');
    }

    // --- helpers ----------------------------------------------------------

    /** @return array{order_line_uuid:string,quantity:int,amount:int,restock?:bool} */
    private function line(string $uuid, int $quantity, int $amount, ?bool $restock = null): array
    {
        $line = ['order_line_uuid' => $uuid, 'quantity' => $quantity, 'amount' => $amount];
        if ($restock !== null) {
            $line['restock'] = $restock;
        }

        return $line;
    }

    /** @return array<string,mixed> */
    private function issue(RefundInput $input, string $key = 'idem-first'): array
    {
        return $this->service()->issue($this->context, self::ORDER, $input, $key);
    }

    private function assertRefused(string $message, RefundInput $input, string $key = 'idem-refused'): void
    {
        $before = $this->connection->table('commerce_refunds')->count();
        try {
            $this->issue($input, $key);
            self::fail('Expected the refund to be refused: ' . $message);
        } catch (RefundValidationException $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertSame($before, $this->connection->table('commerce_refunds')->count());
    }

    private function service(?RefundCollector $collector = null): RefundService
    {
        return new RefundService(
            new OrderRepository(),
            new RefundRepository(),
            new StockRepository(),
            new SentinelTenantResolver(),
            $collector
        );
    }

    /**
     * A gateway that answers with the given outcomes in order.
     *
     * @param list<RefundResult> $queue
     */
    private function collector(array $queue): RefundCollector
    {
        return new class ($queue) implements RefundCollector {
            /** @param list<RefundResult> $queue */
            public function __construct(private array $queue)
            {
            }

            public function refund(
                ApplicationContext $context,
                PayableReference $payable,
                RefundRequest $request
            ): RefundResult {
                return array_shift($this->queue) ?? throw new \RuntimeException('Scripted collector exhausted.');
            }
        };
    }

    private function stockOf(string $variant): int
    {
        return (new StockRepository())->quantity($this->context, '', $variant);
    }

    /** @return array<string,bool> */
    private function restockByLine(string $refundUuid): array
    {
        $rows = $this->connection->table('commerce_refund_lines')
            ->where('refund_uuid', '=', $refundUuid)
            ->orderBy('order_line_uuid', 'ASC')
            ->get();

        $byLine = [];
        foreach ($rows as $row) {
            $byLine[(string) $row['order_line_uuid']] = (bool) $row['restock'];
        }

        return $byLine;
    }

    private function captureRefundCompleted(): object
    {
        $capture = new class {
            /** @var list<RefundCompleted> */
            public array $events = [];
        };
        $listeners = new ListenerProvider();
        $eventService = new EventService(new EventDispatcher($listeners), $listeners);
        $eventService->addListener(RefundCompleted::class, function (RefundCompleted $e) use ($capture): void {
            $capture->events[] = $e;
        });
        $this->bind(EventService::class, $eventService);

        return $capture;
    }

    private function seedLine(string $uuid, string $variant, int $unitPrice, int $quantity): void
    {
        $this->connection->table('commerce_order_lines')->insert([
            'uuid' => $uuid,
            'order_uuid' => self::ORDER,
            'variant_uuid' => $variant,
            'product_name' => 'Item ' . $uuid,
            'sku' => strtoupper($uuid),
            'unit_price' => $unitPrice,
            'quantity' => $quantity,
            'line_total' => $unitPrice * $quantity,
        ]);
    }
}
