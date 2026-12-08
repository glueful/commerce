<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Orders\Refunds;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Events\EventService;
use Glueful\Extensions\Commerce\Events\RefundCompleted;
use Glueful\Extensions\Commerce\Events\RefundFailed;
use Glueful\Extensions\Commerce\Inventory\MovementCost;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockWriteScope;
use Glueful\Extensions\Commerce\Marketplace\LedgerPostingService;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceRefundGuard;
use Glueful\Extensions\Commerce\Marketplace\SellerRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookOutboxPublisher;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\OrderStateMachine;
use Glueful\Extensions\Commerce\Payments\OrderPayable;
use Glueful\Extensions\Contracts\Payments\PayableReference;
use Glueful\Extensions\Contracts\Payments\RefundCollector;
use Glueful\Extensions\Contracts\Payments\RefundRequest;
use Glueful\Extensions\Contracts\Payments\RefundResult;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Helpers\Utils;
use Glueful\Http\Exceptions\Client\NotFoundException;

/**
 * Manual-first refund issuance plus the gateway saga. Every mutation claims the order
 * via an affected-row checked `refund_revision` bump before any validation or capacity
 * read runs — that claim, not an aggregate read, is the serialization primitive (see
 * class docs in the Layer 1 design doc).
 *
 * The gateway saga (`issueGateway`/`callAndFinalize`/`finalize`/`settle`) never performs
 * network I/O inside a `db()->transaction()`: the RESERVE transaction claims the order
 * and inserts a `pending` refund, commits, and only THEN calls the collector; the
 * FINALIZE transaction (`finalize`) claims the order again, then atomically claims the
 * refund out of `pending` via `RefundRepository::claimPending()` — the idempotency point
 * where exactly one finalizer wins and losers get back the already-terminal row.
 *
 * `$marketplaceGuard` and `$ledgerPosting` are APPENDED OPTIONAL collaborators (design
 * spec §2.8, MV3 Task 7) — the same idiom as {@see
 * \Glueful\Extensions\Commerce\Orders\OrderPaymentService}'s `$sellerOrders`/
 * `$ledgerPosting` pair: every pre-MV3 direct-construction call site (tests included)
 * stays source-compatible. Together they let `validate()` tighten/auto-expand a
 * `marketplace_partitioned` order's refund line attribution and `applyCompletion()` post
 * the refund's settlement entries, without touching non-partitioned behavior at all.
 */
final class RefundService
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly RefundRepository $refunds,
        private readonly StockRepository $stock,
        private readonly CurrentTenantResolver $tenants,
        private readonly ?RefundCollector $collector = null,
        private readonly ?MarketplaceRefundGuard $marketplaceGuard = null,
        private readonly ?LedgerPostingService $ledgerPosting = null,
        private readonly ?SellerRepository $sellers = null,
        private readonly ?SellerWebhookOutboxPublisher $webhooks = null,
    ) {
    }

    /**
     * Canonical request fingerprint: sha256 of the order, amount, reason, restock flag,
     * and lines (sorted by order_line_uuid so attribution order never affects the hash).
     *
     * A line's own `restock` is hashed only when the line sets it: a request without any
     * per-line `restock` hashes byte-identically to the pre-per-line-restock fingerprint, so
     * an idempotency key stored before the upgrade still replays. A null `restock` counts as
     * unset.
     */
    public static function fingerprint(string $orderUuid, RefundInput $input): string
    {
        $lines = array_map(static function (array $line): array {
            if (array_key_exists('restock', $line) && $line['restock'] === null) {
                unset($line['restock']);
            }

            return $line;
        }, $input->lines);
        usort(
            $lines,
            static fn (array $a, array $b): int => ((string) $a['order_line_uuid']) <=> ((string) $b['order_line_uuid'])
        );

        $payload = [
            'order' => $orderUuid,
            'amount' => $input->amount,
            'reason' => $input->reason,
            'restock' => $input->restock,
            'lines' => array_values($lines),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> the refund row plus its 'lines' */
    public function issue(
        ApplicationContext $c,
        string $orderUuid,
        RefundInput $input,
        string $idempotencyKey,
        ?string $initiatedBy = null
    ): array {
        $tenant = $this->tenants->tenantUuid($c);
        $fingerprint = self::fingerprint($orderUuid, $input);

        // Idempotency lookup happens BEFORE any order-state validation: a replayed
        // completed full refund must still answer after the order has become `refunded`.
        $existing = $this->refunds->findByIdempotencyKey($c, $tenant, $idempotencyKey);
        if ($existing !== null) {
            return $this->replay($c, $tenant, $existing, $fingerprint);
        }

        return $this->collector === null
            ? $this->issueManual($c, $tenant, $orderUuid, $input, $idempotencyKey, $fingerprint, $initiatedBy)
            : $this->issueGateway($c, $tenant, $orderUuid, $input, $idempotencyKey, $fingerprint, $initiatedBy);
    }

    /** @return array<string,mixed> */
    private function issueManual(
        ApplicationContext $c,
        string $tenant,
        string $orderUuid,
        RefundInput $input,
        string $idempotencyKey,
        string $fingerprint,
        ?string $initiatedBy
    ): array {
        return $this->refusing($c, function () use (
            $c,
            $tenant,
            $orderUuid,
            $input,
            $idempotencyKey,
            $fingerprint,
            $initiatedBy
        ): array {
            if (!$this->orders->claimOrderFinancialMutation($c, $tenant, $orderUuid)) {
                throw new NotFoundException('Resource not found.');
            }

            // Re-probe after the claim: a same-key winner may have committed while
            // this transaction waited, including a full refund that changed order
            // status out from under us.
            $existing = $this->refunds->findByIdempotencyKey($c, $tenant, $idempotencyKey);
            if ($existing !== null) {
                return $this->replay($c, $tenant, $existing, $fingerprint);
            }

            [$order, $amount, $lines] = $this->validate($c, $tenant, $orderUuid, $input);

            $refund = $this->buildRow(
                $c,
                $tenant,
                $orderUuid,
                (string) $order['currency'],
                $amount,
                $input,
                self::restocksAny($lines),
                $idempotencyKey,
                $fingerprint,
                'manual',
                'completed',
                $initiatedBy
            );
            $winner = $this->insertOrFindWinner($c, $tenant, $refund, $lines, $idempotencyKey);
            if ($winner !== null) {
                // The winner committed after this transaction's snapshot (R9): its lines are
                // read with the same locking (current) read that found it.
                return $this->replay($c, $tenant, $winner, $fingerprint, true);
            }

            // Re-check capacity after the insert (defense-in-depth; the claim above
            // is the real serialization primitive).
            $this->assertCapacity($c, $tenant, $order);

            $this->applyCompletion($c, $tenant, $order, $refund, $lines);

            $refund['lines'] = $lines;

            return $refund;
        });
    }

    /**
     * Gateway saga step 1: RESERVE. Same validation and row shape as the manual path, but
     * the refund is inserted `pending` and the transaction commits with no network I/O.
     * The collector call (step 2, `callAndFinalize`) only ever happens after this commits.
     *
     * @return array<string,mixed>
     */
    private function issueGateway(
        ApplicationContext $c,
        string $tenant,
        string $orderUuid,
        RefundInput $input,
        string $idempotencyKey,
        string $fingerprint,
        ?string $initiatedBy
    ): array {
        $refund = $this->refusing($c, function () use (
            $c,
            $tenant,
            $orderUuid,
            $input,
            $idempotencyKey,
            $fingerprint,
            $initiatedBy
        ): array {
            if (!$this->orders->claimOrderFinancialMutation($c, $tenant, $orderUuid)) {
                throw new NotFoundException('Resource not found.');
            }

            // Re-probe after the claim: a same-key winner may have committed while this
            // transaction waited. Resume outside the transaction; never call the
            // collector here.
            $existing = $this->refunds->findByIdempotencyKey($c, $tenant, $idempotencyKey);
            if ($existing !== null) {
                $this->assertFingerprint($existing, $fingerprint);
                return $existing;
            }

            [$order, $amount, $lines] = $this->validate($c, $tenant, $orderUuid, $input);

            $row = $this->buildRow(
                $c,
                $tenant,
                $orderUuid,
                (string) $order['currency'],
                $amount,
                $input,
                self::restocksAny($lines),
                $idempotencyKey,
                $fingerprint,
                'gateway',
                'pending',
                $initiatedBy
            );
            $winner = $this->insertOrFindWinner($c, $tenant, $row, $lines, $idempotencyKey);
            if ($winner !== null) {
                $this->assertFingerprint($winner, $fingerprint);
                return $winner;
            }

            // Re-check capacity after the insert (defense-in-depth; the claim above is
            // the real serialization primitive).
            $this->assertCapacity($c, $tenant, $order);

            return $row;
        });

        if (($refund['status'] ?? null) !== RefundResult::PENDING) {
            return $refund + ['lines' => $this->refunds->linesFor($c, $tenant, (string) $refund['uuid'])];
        }

        return $this->callAndFinalize($c, $tenant, $refund);
    }

    /**
     * Gateway saga step 2: CALL. Outside every transaction; the refund uuid IS the
     * collector's idempotency key, so replays of the same refund always present the same
     * key to the gateway regardless of how many times the HTTP request is retried.
     *
     * @param array<string,mixed> $refund
     * @return array<string,mixed>
     */
    private function callAndFinalize(ApplicationContext $c, string $tenant, array $refund): array
    {
        $collector = $this->collector
            ?? throw new \LogicException('Gateway refund path invoked without a bound collector.');

        try {
            $result = $collector->refund(
                $c,
                new PayableReference(
                    OrderPayable::TYPE,
                    (string) $refund['order_uuid'],
                    (int) $refund['amount'],
                    (string) $refund['currency']
                ),
                new RefundRequest(
                    (int) $refund['amount'],
                    (string) $refund['currency'],
                    (string) $refund['uuid'],
                    isset($refund['reason']) ? (string) $refund['reason'] : null
                )
            );
        } catch (\Throwable $e) {
            $this->refunds->setFailureReason($c, $tenant, (string) $refund['uuid'], $e->getMessage());
            throw new RefundOutcomeUnknownException(
                'Refund outcome unknown; retry with the same Idempotency-Key.',
                0,
                $e
            );
        }

        return $this->finalize($c, $tenant, (string) $refund['uuid'], $result);
    }

    /**
     * Tenant-scoped, idempotent settlement callback for asynchronous gateway outcomes.
     * Terminal refunds return unchanged; a pending refund runs the same finalize
     * transaction the inline saga uses.
     *
     * @return array<string,mixed>
     */
    public function settle(ApplicationContext $c, string $refundUuid, RefundResult $result): array
    {
        $tenant = $this->tenants->tenantUuid($c);
        $refund = $this->refunds->findByUuid($c, $tenant, $refundUuid)
            ?? throw new NotFoundException('Resource not found.');

        if ($refund['status'] !== 'pending') {
            return $refund + ['lines' => $this->refunds->linesFor($c, $tenant, (string) $refund['uuid'])];
        }

        return $this->finalize($c, $tenant, $refundUuid, $result);
    }

    /**
     * Gateway saga step 3: FINALIZE. Claims the order, then atomically claims the refund
     * out of `pending` (the idempotency point: exactly one finalizer wins, losers get the
     * already-terminal row back). Completed transitions reuse `applyCompletion()` — the
     * SAME totals/restock/transition/event logic as the manual path. Failed transitions
     * record the failure and dispatch `RefundFailed` after commit; because a failed
     * refund is no longer `pending`, `RefundRepository::pendingAmountSum()` and
     * `reservedAmountSum()` stop counting it — the capacity hold is released implicitly.
     *
     * @return array<string,mixed>
     */
    private function finalize(ApplicationContext $c, string $tenant, string $refundUuid, RefundResult $result): array
    {
        // Boundary validation: an unknown collector status is an infrastructure error, not
        // a business outcome. The refund stays pending so a corrected settle() can retry.
        if (!in_array($result->status, [RefundResult::COMPLETED, RefundResult::PENDING, RefundResult::FAILED], true)) {
            $this->refunds->setFailureReason($c, $tenant, $refundUuid, 'Unknown collector status: ' . $result->status);
            throw new RefundOutcomeUnknownException('Collector returned an unknown status.');
        }

        if ($result->status === RefundResult::PENDING) {
            $pending = $this->refunds->findByUuid($c, $tenant, $refundUuid)
                ?? throw new NotFoundException('Resource not found.');
            return $pending + ['lines' => $this->refunds->linesFor($c, $tenant, $refundUuid)];
        }

        $snapshot = $this->refunds->findByUuid($c, $tenant, $refundUuid)
            ?? throw new NotFoundException('Resource not found.');

        return $this->refusing($c, function () use ($c, $tenant, $refundUuid, $result, $snapshot): array {
            // Global refund lock order: order claim first, refund status claim second.
            if (!$this->orders->claimOrderFinancialMutation($c, $tenant, (string) $snapshot['order_uuid'])) {
                throw new NotFoundException('Resource not found.');
            }

            $current = $this->refunds->findByUuid($c, $tenant, $refundUuid)
                ?? throw new NotFoundException('Resource not found.');
            if ($current['status'] !== 'pending') {
                return $current + ['lines' => $this->refunds->linesFor($c, $tenant, $refundUuid)];
            }

            $to = $result->status; // completed | failed
            // The completed branch clears failure_reason: a prior collector-throw
            // (callAndFinalize's catch) or a prior settle() may have recorded one while the
            // refund was still pending, and a subsequent replay/settle that completes must
            // not leave that stale reason sitting on an otherwise-successful refund.
            $set = $to === RefundResult::COMPLETED
                ? [
                    'provider_ref' => $result->providerRef,
                    'completed_at' => db($c)->getDriver()->formatDateTime(),
                    'failure_reason' => null,
                ]
                : ['failure_reason' => $result->failureReason];

            if (!$this->refunds->claimPending($c, $tenant, $refundUuid, $to, $set)) {
                // Already finalized by a concurrent replay/settle — idempotent no-op.
                return $this->refunds->findByUuid($c, $tenant, $refundUuid)
                    + ['lines' => $this->refunds->linesFor($c, $tenant, $refundUuid)];
            }

            // We hold the order+refund claims exclusively within this transaction, so
            // $current (fetched just above, before claimPending applied $set) overlaid with
            // $set is the up-to-date row — no need to re-fetch it from the database.
            // array_merge (not the `+` operator) so $set's values win over $current's stale
            // (null) ones for the same keys.
            $refund = array_merge($current, $set, ['status' => $to]);
            $order = $this->orders->findByUuid($c, $tenant, (string) $refund['order_uuid'])
                ?? throw new NotFoundException('Resource not found.');

            if ($to === RefundResult::COMPLETED) {
                // Restocks exactly the lines whose persisted `restock` is set.
                $this->applyCompletion(
                    $c,
                    $tenant,
                    $order,
                    $refund,
                    $this->refunds->linesFor($c, $tenant, $refundUuid)
                );
            } else {
                $this->orders->recordEvent(
                    $c,
                    (string) $order['uuid'],
                    'refund.failed',
                    ['amount' => $refund['amount'], 'reason' => $result->failureReason],
                    null,
                    'internal'
                );
                db($c)->afterCommit(fn () => $this->dispatch($c, new RefundFailed($order, $refund)));
            }

            return $refund + ['lines' => $this->refunds->linesFor($c, $tenant, $refundUuid)];
        });
    }

    /**
     * The transaction boundary of every refund write: {@see StockWriteScope::run()}, not
     * `db()->transaction()` (A21). A business refusal found inside (an unknown order, a
     * validation error, a concurrent refund, an idempotency conflict) is refused, so the
     * claim, the refund row, any restock and the callbacks they registered are undone
     * and it is thrown, unchanged, once the transaction is over: never logged as
     * "Transaction failed". Standalone it is the outermost transaction and owns deadlock
     * replay, as before. A same-key duplicate insert is handled inside it
     * ({@see self::insertOrFindWinner()}); any other database failure still propagates
     * through the framework transaction.
     *
     * @param callable(): array<string,mixed> $work
     * @return array<string,mixed>
     */
    private function refusing(ApplicationContext $c, callable $work): array
    {
        return StockWriteScope::run($c, static function () use ($work): array {
            try {
                return $work();
            } catch (
                NotFoundException
                | RefundValidationException
                | ConcurrentRefundException
                | IdempotencyConflictException $refusal
            ) {
                StockWriteScope::refuse($refusal);
            }
        });
    }

    /**
     * Inserts the refund row and its lines, or returns the same-key winner when a
     * concurrent refund with this idempotency key committed first (two requests with one
     * key against different orders do not serialize on the order claim).
     *
     * The A13 nested-scope shape (A28), inside {@see self::refusing()}'s scope: the insert
     * runs in an inner {@see StockWriteScope::run()}, so the duplicate is undone at that
     * raw savepoint (the transaction stays usable on PostgreSQL) and the winner is re-read
     * with a locking (current) read. Nothing is logged as "Transaction failed"; the old
     * backstop caught the \PDOException only after the framework transaction had failed
     * and logged it. A violation with no same-key row behind it is rethrown.
     *
     * @param array<string,mixed> $row
     * @param list<array{order_line_uuid:string,quantity:int,amount:int,restock?:bool}> $lines
     * @return array<string,mixed>|null null once inserted
     */
    private function insertOrFindWinner(
        ApplicationContext $c,
        string $tenant,
        array $row,
        array $lines,
        string $idempotencyKey
    ): ?array {
        return StockWriteScope::insertOrFindWinner(
            $c,
            function () use ($c, $row, $lines): void {
                $this->refunds->insert($c, $row, $lines);
            },
            fn (): ?array => $this->refunds->findByIdempotencyKey($c, $tenant, $idempotencyKey, true)
        );
    }

    /**
     * Runs after the order claim, so every bound read here (balance, returned quantities,
     * shipping remainder) is serialized with every other refund on the order.
     *
     * @return array{
     *     0: array<string,mixed>,
     *     1: int,
     *     2: list<array{order_line_uuid:string,quantity:int,amount:int,restock:bool}>
     * }
     */
    private function validate(ApplicationContext $c, string $tenant, string $orderUuid, RefundInput $input): array
    {
        $order = $this->orders->findByUuid($c, $tenant, $orderUuid);
        if ($order === null) {
            throw new NotFoundException('Resource not found.');
        }

        if (!in_array((string) $order['status'], ['paid', 'fulfilled'], true)) {
            throw new RefundValidationException('status: order must be paid or fulfilled to accept a refund.');
        }

        $remaining = (int) $order['grand_total']
            - (int) $order['refunded_total']
            - $this->refunds->pendingAmountSum($c, $tenant, $orderUuid);

        $amount = $input->amount ?? $remaining;

        if ($amount <= 0) {
            throw new RefundValidationException('amount: must be greater than zero.');
        }
        if ($amount > $remaining) {
            throw new RefundValidationException('amount: exceeds the remaining refundable balance.');
        }

        $lines = $this->validateLines($c, $tenant, $orderUuid, $input, $amount);

        // Design spec §2.8 (MV3 Task 7): marketplace-aware line-attribution tightening/
        // auto-expansion for a marketplace_partitioned order, layered ON TOP of the
        // validateLines() shape validation above — never replacing it. Reads the order's
        // OWN marketplace_partitioned snapshot, never current activeFor(), so a
        // non-partitioned refund (or one with no guard wired) never reaches the guard at
        // all — zero marketplace queries, byte-identical behavior.
        //
        // The guard either passes the caller's lines through unchanged or, for a
        // full-remaining refund the caller did not attribute, replaces them with an
        // auto-expansion. Auto-expanded lines carry no per-line restock, so they take the
        // top-level flag (as before) — and only where they return a unit.
        $partitioned = (bool) ($order['marketplace_partitioned'] ?? false);
        $guarded = $partitioned && $this->marketplaceGuard !== null;
        if ($guarded) {
            $normalized = $this->marketplaceGuard->validateAndNormalize($c, $tenant, $order, $amount, $lines);
            if ($normalized !== $lines) {
                $lines = array_map(static fn (array $line): array => [
                    'order_line_uuid' => (string) $line['order_line_uuid'],
                    'quantity' => (int) $line['quantity'],
                    'amount' => (int) $line['amount'],
                    'restock' => $input->restock && (int) $line['quantity'] > 0,
                ], $normalized);
            }
        }

        // A request with no lines stays an unattributed refund and is not bound by shipping.
        // A guarded marketplace_partitioned order is not bound either: there the guard owns
        // attribution, and the part a caller leaves unassigned is, by design, the
        // marketplace-funded remainder LedgerPostingService::postRefund() posts — not only
        // shipping (and an auto-expansion is the guard's own attribution, not the caller's).
        if ($input->lines !== [] && !$guarded) {
            $this->assertShippingRemainder($c, $tenant, $order, $amount, $lines);
        }

        return [$order, $amount, $lines];
    }

    /**
     * The part of a line-attributed refund not assigned to lines can only be shipping: it
     * must not exceed the order's shipping less what earlier non-failed refunds (pending
     * included) left unassigned. An earlier refund with no lines counts whole, which is how
     * an older refund that went past shipping leaves 0, never a negative remainder. A fully
     * line-assigned refund is never refused here.
     *
     * @param array<string,mixed> $order
     * @param list<array{order_line_uuid:string,quantity:int,amount:int,restock:bool}> $lines
     */
    private function assertShippingRemainder(
        ApplicationContext $c,
        string $tenant,
        array $order,
        int $amount,
        array $lines
    ): void {
        $unassigned = $amount - array_sum(array_column($lines, 'amount'));
        if ($unassigned <= 0) {
            return;
        }

        $remainingShipping = max(
            0,
            (int) ($order['shipping_total'] ?? 0)
                - $this->refunds->unassignedAmountSum($c, $tenant, (string) $order['uuid'])
        );
        if ($unassigned > $remainingShipping) {
            throw new RefundValidationException(
                'lines: the amount not assigned to lines exceeds the remaining refundable shipping.'
            );
        }
    }

    /**
     * Every line returns `0 ≤ quantity ≤ order line quantity − Σ quantity on that line's
     * earlier non-failed refunds` (restocked or not; restocked units are a subset of returned
     * units, so this one bound covers restock too). A line's own `restock` wins; a line that
     * does not set one inherits the top-level flag. A restocking line needs quantity > 0.
     *
     * @return list<array{order_line_uuid:string,quantity:int,amount:int,restock:bool}>
     */
    private function validateLines(
        ApplicationContext $c,
        string $tenant,
        string $orderUuid,
        RefundInput $input,
        int $amount
    ): array {
        if ($input->restock && $input->lines === []) {
            throw new RefundValidationException('lines: required when restock is requested.');
        }

        if ($input->lines === []) {
            return [];
        }

        $returned = $this->refunds->returnedQuantityByLine($c, $tenant, $orderUuid);

        $lines = [];
        $sum = 0;
        $seenLineUuids = [];

        foreach ($input->lines as $index => $line) {
            $lineUuid = (string) $line['order_line_uuid'];
            if (isset($seenLineUuids[$lineUuid])) {
                throw new RefundValidationException(
                    "lines.{$index}.order_line_uuid: must be unique within the refund request."
                );
            }
            $seenLineUuids[$lineUuid] = true;

            $orderLine = db($c)->table('commerce_order_lines')
                ->where('order_uuid', '=', $orderUuid)
                ->where('uuid', '=', $lineUuid)
                ->first();

            if ($orderLine === null) {
                throw new RefundValidationException(
                    "lines.{$index}.order_line_uuid: does not belong to this order."
                );
            }

            $lineAmount = (int) $line['amount'];
            if ($lineAmount < 0) {
                throw new RefundValidationException("lines.{$index}.amount: must not be negative.");
            }
            $sum += $lineAmount;

            $quantity = (int) $line['quantity'];
            if ($quantity < 0) {
                throw new RefundValidationException("lines.{$index}.quantity: must not be negative.");
            }

            $restock = isset($line['restock']) ? (bool) $line['restock'] : $input->restock;
            if ($restock && $quantity <= 0) {
                throw new RefundValidationException(
                    "lines.{$index}.quantity: must be greater than zero to restock."
                );
            }

            $returnable = max(0, (int) $orderLine['quantity'] - ($returned[$lineUuid] ?? 0));
            if ($quantity > $returnable) {
                throw new RefundValidationException(
                    "lines.{$index}.quantity: exceeds the remaining returnable quantity."
                );
            }

            $lines[] = [
                'order_line_uuid' => $lineUuid,
                'quantity' => $quantity,
                'amount' => $lineAmount,
                'restock' => $restock,
            ];
        }

        if ($sum > $amount) {
            throw new RefundValidationException('lines: attributed amount exceeds the refund amount.');
        }

        return $lines;
    }

    /** @param array<string,mixed> $order */
    private function assertCapacity(ApplicationContext $c, string $tenant, array $order): void
    {
        $reserved = $this->refunds->reservedAmountSum($c, $tenant, (string) $order['uuid']);
        if ($reserved > (int) $order['grand_total']) {
            throw new ConcurrentRefundException('Refund capacity exceeded by a concurrent request.');
        }
    }

    /** @return array<string,mixed> */
    private function buildRow(
        ApplicationContext $c,
        string $tenant,
        string $orderUuid,
        string $currency,
        int $amount,
        RefundInput $input,
        bool $restocked,
        string $idempotencyKey,
        string $fingerprint,
        string $method,
        string $status,
        ?string $initiatedBy
    ): array {
        return [
            'uuid' => Utils::generateNanoID(),
            'tenant_uuid' => $tenant,
            'order_uuid' => $orderUuid,
            'idempotency_key' => $idempotencyKey,
            'request_fingerprint' => $fingerprint,
            'amount' => $amount,
            'currency' => $currency,
            'method' => $method,
            'status' => $status,
            'reason' => $input->reason,
            // "This refund restocked at least one line"; per-line truth is commerce_refund_lines.restock.
            'restocked' => $restocked,
            'initiated_by' => $initiatedBy,
            'completed_at' => $status === 'completed' ? db($c)->getDriver()->formatDateTime() : null,
        ];
    }

    /** @param list<array<string,mixed>> $lines */
    private static function restocksAny(array $lines): bool
    {
        foreach ($lines as $line) {
            if ((bool) ($line['restock'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bumps totals, transitions the order when fully refunded, restocks the lines whose
     * `restock` is set, records the internal audit event, and registers the after-commit
     * `RefundCompleted` dispatch. Shared by the manual path here and the gateway saga's
     * `finalize()` (which passes the persisted lines).
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $refund
     * @param list<array<string,mixed>> $lines
     */
    private function applyCompletion(
        ApplicationContext $c,
        string $tenant,
        array $order,
        array $refund,
        array $lines
    ): void {
        $orderUuid = (string) $order['uuid'];
        $amount = (int) $refund['amount'];
        $refundedTotal = (int) $order['refunded_total'];
        $grandTotal = (int) $order['grand_total'];
        $newTotal = $refundedTotal + $amount;

        // Draft isolation (admin-order-creation cycle 2, Task 8): CALLER-GATED.
        // Every path into this write already passed
        // `OrderRepository::claimOrderFinancialMutation()`, which refuses drafts
        // outright, so this CAS never needs its own status predicate.
        $affected = db($c)->table('commerce_orders')->executeModification(
            <<<'SQL'
UPDATE commerce_orders
SET refunded_total = refunded_total + ?, updated_at = ?
WHERE tenant_uuid = ? AND uuid = ? AND refunded_total = ? AND refunded_total + ? <= grand_total
SQL,
            [$amount, db($c)->getDriver()->formatDateTime(), $tenant, $orderUuid, $refundedTotal, $amount]
        );

        if ($affected !== 1) {
            throw new ConcurrentRefundException('Order totals changed concurrently.');
        }

        // Design spec §2.8 (MV3 Task 7): posted INSIDE this same transaction, immediately
        // after the CAS above — a marketplace_partitioned order with the ledger
        // collaborator wired posts refund_debit/commission_reversal (per seller) plus any
        // marketplace-funded remainder before anything else in this method runs. $lines is
        // already the persisted refund_lines set for both callers (the manual path's
        // freshly-inserted rows, the gateway finalize path's freshly-read linesFor()), so
        // this never re-derives attribution. Any LedgerException (or any other throw) rolls
        // the CAS, the refund row itself (manual path), and every posting back together.
        // MV5c-2 Task 4 (design spec §2.4/§4 lock order): capture `refund.completed`
        // BEFORE postRefund() below claims any LedgerAccountLock -- this class never
        // claims a seller revision anywhere else, so this call's own claim (inside
        // capture(), sorted, ascending seller_uuid) MUST land before postRefund()'s
        // per-seller (+ marketplace) account-lock claims to preserve the "revision
        // before account lock" global order.
        $partitioned = (bool) ($order['marketplace_partitioned'] ?? false);
        if ($partitioned) {
            $this->captureRefundCompleted($c, $tenant, $order, $refund, $lines);
        }

        if ($partitioned && $this->ledgerPosting !== null) {
            $this->ledgerPosting->postRefund($c, $tenant, $order, $refund, $lines);
        }

        if ($newTotal === $grandTotal) {
            OrderStateMachine::assertTransition((string) $order['status'], 'refunded');
            $this->orders->transition($c, $tenant, $orderUuid, 'refunded');
        }

        $this->restockLines($c, $tenant, $orderUuid, $refund, $lines);

        $actorUuid = $refund['initiated_by'] === null ? null : (string) $refund['initiated_by'];
        $this->orders->recordEvent(
            $c,
            $orderUuid,
            'refund.completed',
            [
                'refund_uuid' => $refund['uuid'],
                'amount' => $amount,
                'method' => $refund['method'],
                'reason' => $refund['reason'],
            ],
            $actorUuid,
            'internal'
        );

        $orderFresh = $this->orders->findByUuid($c, $tenant, $orderUuid);
        $refundFresh = $this->refunds->findByUuid($c, $tenant, (string) $refund['uuid']);

        if ($orderFresh !== null && $refundFresh !== null) {
            $refundFresh['lines'] = $this->refunds->linesFor($c, $tenant, (string) $refund['uuid']);
            db($c)->afterCommit(function () use ($c, $orderFresh, $refundFresh): void {
                $this->dispatch($c, new RefundCompleted($orderFresh, $refundFresh));
            });
        }
    }

    /**
     * `refund.completed` outbox capture (MV5c-2 Task 4, design spec §2.3/§2.4).
     * Fans out to every seller who OWNS at least one of this refund's persisted
     * lines (resolved via `commerce_order_lines.seller_uuid` -- the SAME
     * per-line attribution {@see \Glueful\Extensions\Commerce\Marketplace\LedgerPostingService::postRefund()}
     * itself joins against), attributing to each seller ONLY the sum of ITS OWN
     * lines' refund amounts -- never the refund's whole grand amount, never
     * another seller's lines, never the internal `delta_R`/commission-reversal
     * ledger math. See `applyCompletion()`'s own call-site docblock for why
     * this MUST run before `postRefund()`.
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $refund
     * @param list<array{order_line_uuid:string,quantity:int,amount:int,restock?:bool}> $lines
     */
    private function captureRefundCompleted(
        ApplicationContext $c,
        string $tenant,
        array $order,
        array $refund,
        array $lines
    ): void {
        if ($this->webhooks === null || $this->sellers === null || $lines === []) {
            return;
        }

        $lineUuids = array_values(array_unique(array_column($lines, 'order_line_uuid')));
        $orderLines = db($c)->table('commerce_order_lines')
            ->where('order_uuid', '=', (string) $order['uuid'])
            ->whereIn('uuid', $lineUuids)
            ->get();

        $sellerByLine = [];
        foreach ($orderLines as $orderLine) {
            $sellerUuid = $orderLine['seller_uuid'] ?? null;
            if ($sellerUuid !== null && $sellerUuid !== '') {
                $sellerByLine[(string) $orderLine['uuid']] = (string) $sellerUuid;
            }
        }

        $occurredAt = (string) ($refund['completed_at'] ?? db($c)->getDriver()->formatDateTime());
        $reason = $refund['reason'] ?? null;

        $data = [];
        foreach ($lines as $line) {
            $lineUuid = (string) $line['order_line_uuid'];
            $sellerUuid = $sellerByLine[$lineUuid] ?? null;
            if ($sellerUuid === null) {
                continue;
            }

            if (!isset($data[$sellerUuid])) {
                $data[$sellerUuid] = [
                    'order_uuid' => (string) $order['uuid'],
                    'refund_uuid' => (string) $refund['uuid'],
                    'currency' => (string) $refund['currency'],
                    'occurred_at' => $occurredAt,
                    'reason' => $reason,
                    'amount' => 0,
                    'lines' => [],
                ];
            }

            $data[$sellerUuid]['amount'] += (int) $line['amount'];
            $data[$sellerUuid]['lines'][] = [
                'order_line_uuid' => $lineUuid,
                'quantity' => (int) $line['quantity'],
                'amount' => (int) $line['amount'],
            ];
        }

        if ($data === []) {
            return;
        }

        $this->webhooks->capture($c, $tenant, 'refund.completed', [
            'data' => $data,
            'source_ref' => (string) $refund['uuid'],
        ]);
    }

    /**
     * Restocks only the lines whose `restock` is set.
     *
     * @param array<string,mixed> $refund
     * @param list<array<string,mixed>> $lines
     */
    private function restockLines(
        ApplicationContext $c,
        string $tenant,
        string $orderUuid,
        array $refund,
        array $lines
    ): void {
        foreach ($lines as $line) {
            if (!(bool) ($line['restock'] ?? false)) {
                continue;
            }

            $orderLine = db($c)->table('commerce_order_lines')
                ->where('order_uuid', '=', $orderUuid)
                ->where('uuid', '=', $line['order_line_uuid'])
                ->first();
            if ($orderLine === null) {
                continue;
            }

            $variantUuid = (string) $orderLine['variant_uuid'];
            $tracked = $this->stock->trackedState($c, $tenant, $variantUuid);

            // A missing stock row is an integrity violation, not a legitimate skip: every
            // variant gets a row via StockRepository::ensureRow() (tracked flag distinguishes
            // physical/digital), so its absence means the row vanished between validation and
            // completion. Fail the whole refund rather than silently completing with
            // restocked=true and no stock movement.
            if ($tracked === null) {
                throw new ConcurrentRefundException('Stock state changed during refund; retry.');
            }

            if (!$tracked) {
                continue;
            }

            if (
                !$this->stock->restock(
                    $c,
                    $tenant,
                    $variantUuid,
                    (int) $line['quantity'],
                    StockRepository::lineLocation($orderLine),
                    'refund_restock',
                    (string) $refund['uuid'],
                    true,
                    MovementCost::ofLine($orderLine)
                )
            ) {
                throw new ConcurrentRefundException('Stock state changed during refund; retry.');
            }
        }
    }

    /**
     * `$currentLines`: `$existing` was found by a locking re-read inside the open
     * transaction after it committed (the manual insert race, R9), so its lines are read
     * with a locking (current) read too ({@see RefundRepository::linesFor()}). Lock
     * order: the winner's refund row (already held FOR UPDATE), then its lines, the
     * order every same-key loser follows, and nothing is waited on afterwards.
     *
     * @param array<string,mixed> $existing
     * @return array<string,mixed>
     */
    private function replay(
        ApplicationContext $c,
        string $tenant,
        array $existing,
        string $fingerprint,
        bool $currentLines = false
    ): array {
        $this->assertFingerprint($existing, $fingerprint);

        $status = (string) $existing['status'];

        if ($status === 'pending' && $this->collector !== null) {
            // Resume the call+finalize saga with the SAME refund uuid as the collector
            // idempotency key, regardless of how many times the HTTP request is retried.
            return $this->callAndFinalize($c, $tenant, $existing);
        }

        $existing['lines'] = $this->refunds->linesFor($c, $tenant, (string) $existing['uuid'], $currentLines);

        return $existing;
    }

    /** @param array<string,mixed> $existing */
    private function assertFingerprint(array $existing, string $fingerprint): void
    {
        if ((string) $existing['request_fingerprint'] !== $fingerprint) {
            throw new IdempotencyConflictException('This idempotency key was already used with a different request.');
        }
    }

    private function dispatch(ApplicationContext $c, object $event): void
    {
        $container = container($c);
        if ($container->has(EventService::class)) {
            $container->get(EventService::class)->dispatch($event);
        }
    }
}
