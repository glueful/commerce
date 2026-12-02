<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationConflictException;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferConflictException;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferShortageException;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\QueryLoggingPdoStatement;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Commerce\Tests\Support\ServerRaceLane;
use Glueful\Extensions\Commerce\Tests\Support\StockLaneFixtures;
use Glueful\Extensions\Commerce\Tests\Support\TransactionLogSpy;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Validation\ValidationException;

/**
 * Real-server race lane (PostgreSQL or MySQL, {@see ServerLane}) for stock locations (spec §6.3, §7.0-§7.3, §7.6,
 * §11): every race runs the contending writes in genuinely separate OS
 * processes with separate database sessions.
 *
 * Interleaving technique (as DraftFinalizationTest): the child performs its
 * write inside an open transaction and holds it for `sleepMs`; the parent
 * waits for the child's "held" signal (C15: polled, no fixed head start),
 * then performs its own write, which must contend with
 * the child's uncommitted rows. Each test then PROVES the contention happened
 * from the child's timestamps (same host clock): the child's write was done
 * before the parent started, the parent started well before the child
 * committed, and the parent only returned after the child began committing.
 * A race that did not overlap fails loudly instead of passing vacuously.
 *
 * Where the spec allows either side to win, the assertions are the
 * invariants (no oversell, adoption exactly once, SUM(levels) == total, no
 * double movement), not the winner.
 */
final class StockLocationRaceTest extends CommerceTestCase
{
    use ServerRaceLane;
    use StockLaneFixtures;

    private const FIXTURE = __DIR__ . '/fixtures/stock_location_race_child.php';

    private const A = 'slrcvariantA';
    private const B = 'slrcvariantB';

    /** How long a holding child keeps its transaction open after its write. */
    private const HOLD_MS = 1200;

    /** The parent must have started at least this long before the child committed. */
    private const MIN_OVERLAP_S = 0.2;

    /** Adoption's total-row lock (spec §7.3 step 2). */
    private const TOTAL_ROW_LOCK = '/^SELECT quantity, tracked FROM commerce_stock WHERE .* FOR UPDATE$/';

    /** An insert of a level row (createLevel). */
    private const LEVEL_INSERT = '/^INSERT INTO\W+commerce_stock_levels\W/';

    /** The default read with the shared lock (StockLocationRepository::findDefaultForShare). */
    private const DEFAULT_SHARE_READ = '/default_marker = \?( FOR SHARE| LOCK IN SHARE MODE)$/';

    /** A location row insert (lazy default creation). */
    private const LOCATION_INSERT = '/^INSERT INTO\W+commerce_stock_locations\W/';

    /** @var list<array{0: resource, 1: array<int,resource>}> children not yet collected */
    private array $openChildren = [];

    /** The first child that failed to collect in {@see self::tearDownLane()}. */
    private ?\Throwable $laneTeardownFailure = null;

    private Connection $server;
    private ApplicationContext $serverContext;
    private StockLocationResolver $resolver;
    private StockLocationService $locationService;
    private StockRepository $stock;
    private InventoryService $inventory;

    /**
     * Concurrent claims of the last unit at one location: the guarded level
     * update serializes them on the level row, so exactly one wins.
     */
    public function testConcurrentClaimsAtOneLocationNeverOversell(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcoversell';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 5);
            $wh1 = $this->createLocation('WH1');
            $this->stock->increment($this->serverContext, $tenant, self::A, 1, $wh1);

            $handle = $this->launch('hold_decrement', [
                'tenant' => $tenant,
                'variant' => self::A,
                'quantity' => 1,
                'location' => $wh1,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $mine = $this->stock->decrement($this->serverContext, $tenant, self::A, 1, $wh1);
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertSame(
                1,
                count(array_filter([$mine, $child['decremented']])),
                'exactly one concurrent claim of the last unit at WH1 succeeds'
            );
            self::assertSame(0, $this->levelAt($tenant, self::A, $wh1));
            self::assertSame(5, $this->levelAt($tenant, self::A, $this->main($tenant)));
            self::assertSame(5, $this->total($tenant, self::A));
            $this->assertLevelsSumToTotal($tenant, self::A);
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * A transfer out of WH1 holds the WH1 level row; a sale at WH1 waits for
     * it and then finds the location empty.
     */
    public function testTransferRacingSaleAtSource(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcxfersale';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 4);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            $this->stock->increment($this->serverContext, $tenant, self::A, 3, $wh1);

            $handle = $this->launch('hold_transfer', [
                'tenant' => $tenant,
                'from' => $wh1,
                'to' => $main,
                'lines' => [['variant_uuid' => self::A, 'quantity' => 3]],
                'key' => 'race-transfer-vs-sale',
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $sold = $this->stock->decrement($this->serverContext, $tenant, self::A, 1, $wh1);
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertFalse($child['replayed']);
            self::assertFalse($sold, 'the sale waits for the transfer and then finds WH1 empty');
            self::assertSame(0, $this->levelAt($tenant, self::A, $wh1));
            self::assertSame(7, $this->levelAt($tenant, self::A, $main));
            self::assertSame(7, $this->total($tenant, self::A));
            $this->assertLevelsSumToTotal($tenant, self::A);
            self::assertSame(2, $this->movementCount($tenant, (string) $child['transferUuid']));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * Two transfers in opposite directions over the same variants. Lines are
     * sorted by variant, but within one variant a transfer locks its SOURCE
     * level first, so MAIN->WH1 and WH1->MAIN take A@MAIN / A@WH1 in opposite
     * orders. The deadlock is forced, not hoped for: the parent holds a lock on
     * A@WH1 (a gate), T2 (WH1->MAIN) queues on it first, T1 (MAIN->WH1) then
     * locks A@MAIN and queues behind T2. Releasing the gate hands A@WH1 to T2,
     * which then needs A@MAIN (T1) while T1 needs A@WH1 (T2): the database
     * aborts one (PostgreSQL 40P01, MySQL 1213), and that transfer's own outermost
     * `db()->transaction()` replays the WHOLE transfer (spec §7.0, §7.6).
     * Both transfers run standalone in children so each is its own outermost
     * frame; either may be the victim.
     */
    public function testOppositeTransfersBothComplete(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcopposite';
        $this->bootLane($tenant);
        $gate = new Connection($this->laneConfig());
        $gatePdo = $gate->getPDO();
        $gateSession = ServerLane::sessionId($gate);

        try {
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            foreach ([self::A, self::B] as $variant) {
                $this->seedTracked($tenant, $variant, 10);
                $this->stock->increment($this->serverContext, $tenant, $variant, 10, $wh1);
            }

            $gatePdo->beginTransaction();
            $lock = $gatePdo->prepare(
                'SELECT quantity FROM commerce_stock_levels '
                    . 'WHERE tenant_uuid = ? AND variant_uuid = ? AND location_uuid = ? FOR UPDATE'
            );
            $lock->execute([$tenant, self::A, $wh1]);
            self::assertNotFalse($lock->fetch(), 'the gate locks A@WH1');

            try {
                $t2 = $this->launch('transfer', [
                    'tenant' => $tenant,
                    'from' => $wh1,
                    'to' => $main,
                    'lines' => [
                        ['variant_uuid' => self::B, 'quantity' => 2],
                        ['variant_uuid' => self::A, 'quantity' => 2],
                    ],
                    'key' => 'race-opposite-wh1-main',
                ]);
                $t2Session = $this->awaitSession($t2);
                self::assertSame(1, $this->awaitBlockedBy([$gateSession], 1), 'T2 must be queued on A@WH1 first');
                self::assertSame(0, $this->sessionsBlockedBy([$t2Session]), 'T2 blocks nobody yet');

                $t1 = $this->launch('transfer', [
                    'tenant' => $tenant,
                    'from' => $main,
                    'to' => $wh1,
                    'lines' => [
                        ['variant_uuid' => self::A, 'quantity' => 3],
                        ['variant_uuid' => self::B, 'quantity' => 3],
                    ],
                    'key' => 'race-opposite-main-wh1',
                ]);
                $this->awaitSession($t1);
                self::assertSame(
                    2,
                    $this->awaitBlockedBy([$gateSession, $t2Session], 2),
                    'T1 must hold A@MAIN and be queued on A@WH1 behind T2'
                );
            } finally {
                $gatePdo->commit();
            }

            $first = $this->collect($t1);
            $second = $this->collect($t2);
            self::assertTrue($first['ok'] ?? false, 'MAIN->WH1: ' . json_encode($first));
            self::assertTrue($second['ok'] ?? false, 'WH1->MAIN: ' . json_encode($second));
            self::assertFalse($first['replayed']);
            self::assertFalse($second['replayed']);

            // Exactly one transfer body ran twice: one deadlock victim, replayed once
            // by its outermost transaction. Either side may be the victim.
            $attempts = [(int) $first['attempts'], (int) $second['attempts']];
            sort($attempts);
            self::assertSame([1, 2], $attempts, 'exactly one transfer was replayed after the deadlock');
            $this->assertOneDeadlockReplay(
                ['MAIN->WH1' => $first, 'WH1->MAIN' => $second],
                'the database detected the deadlock and the victim replayed once'
            );

            foreach ([self::A, self::B] as $variant) {
                self::assertSame(20, $this->total($tenant, $variant), 'transfers never change the total');
                self::assertSame(9, $this->levelAt($tenant, $variant, $main));
                self::assertSame(11, $this->levelAt($tenant, $variant, $wh1));
                $this->assertLevelsSumToTotal($tenant, $variant);
            }

            // The victim's aborted attempt left no ledger row and no movement behind.
            self::assertSame(2, $this->transferRowCount($tenant));
            self::assertSame(4, $this->movementCount($tenant, (string) $first['transferUuid']));
            self::assertSame(4, $this->movementCount($tenant, (string) $second['transferUuid']));
            self::assertSame(8, $this->movementRowCount($tenant));
        } finally {
            if ($gatePdo->inTransaction()) {
                $gatePdo->rollBack();
            }
            $this->tearDownLane($tenant);
        }
    }

    /**
     * The same transfer (key and body) twice at once. The child has inserted
     * the ledger row and moved the stock but not committed; the parent's
     * unlocked fast path sees nothing, its savepoint-guarded insert blocks on
     * the `(tenant_uuid, idempotency_key)` unique index and fails once the
     * child commits. claimOrReplay's catch branch rolls back the savepoint and
     * re-reads the winner with a locking read: a replay, nothing moved twice.
     */
    public function testConcurrentSameKeyTransfersMoveStockOnce(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcsamekey1';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 10);
            $this->seedTracked($tenant, self::B, 10);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            $lines = [['variant_uuid' => self::A, 'quantity' => 4], ['variant_uuid' => self::B, 'quantity' => 1]];

            $handle = $this->launch('hold_transfer', [
                'tenant' => $tenant,
                'from' => $main,
                'to' => $wh1,
                'lines' => $lines,
                'key' => 'race-same-key',
                'reference' => 'NOTE-1',
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $mine = $this->inventory->transfer($this->serverContext, $main, $wh1, $lines, 'race-same-key', 'NOTE-1');
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertFalse($child['replayed']);
            self::assertTrue($mine['replayed'], 'the contending same-key transfer is a replay');
            self::assertSame($child['transferUuid'], $mine['transfer']['uuid']);

            self::assertSame(6, $this->levelAt($tenant, self::A, $main));
            self::assertSame(4, $this->levelAt($tenant, self::A, $wh1));
            self::assertSame(9, $this->levelAt($tenant, self::B, $main));
            self::assertSame(1, $this->levelAt($tenant, self::B, $wh1));
            foreach ([self::A, self::B] as $variant) {
                self::assertSame(10, $this->total($tenant, $variant));
                $this->assertLevelsSumToTotal($tenant, $variant);
            }
            self::assertSame(1, $this->transferRowCount($tenant));
            self::assertSame(
                4,
                $this->movementCount($tenant, (string) $child['transferUuid']),
                'two movements per line'
            );
            self::assertSame(4, $this->movementRowCount($tenant));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * A22: claimOrReplay() called STANDALONE (no caller transaction) loses the
     * same insert race. Its duplicate is undone at an inner savepoint and the
     * locking re-read runs inside its own outer scope, so the standalone
     * transaction commits normally: nothing is logged as "Transaction failed"
     * and the winner is resolved (same request: a replay of the child's row).
     */
    public function testStandaloneClaimOrReplayLosingTheInsertRaceIsNotLogged(): void
    {
        $tenant = 'slrcclaimsta';
        $this->bootLane($tenant);
        $log = TransactionLogSpy::attach($this->server);

        try {
            $this->seedTracked($tenant, self::A, 10);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            $lines = [['variant_uuid' => self::A, 'quantity' => 2]];

            $handle = $this->launch('hold_transfer', [
                'tenant' => $tenant,
                'from' => $main,
                'to' => $wh1,
                'lines' => $lines,
                'key' => 'race-claim-standalone',
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);
            $log->records = [];

            // The hash transfer() computes for the same request, so the winner is a replay.
            $hash = hash(
                'sha256',
                json_encode(['from' => $main, 'to' => $wh1, 'lines' => $lines], JSON_THROW_ON_ERROR)
            );
            $parentStart = microtime(true);
            $claim = (new StockTransferRepository())->claimOrReplay(
                $this->serverContext,
                $tenant,
                'race-claim-standalone',
                $hash,
                [
                    'uuid' => 'slrcclaimmin',
                    'from_location_uuid' => $main,
                    'to_location_uuid' => $wh1,
                    'lines' => $lines,
                    'reference' => null,
                ]
            );
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertSame('replay', $claim['state']);
            self::assertSame($child['transferUuid'], $claim['transfer']['uuid']);
            self::assertSame([], $log->errors(), 'nothing logged at error level');
            self::assertSame(0, $this->server->getTransactionManager()->getLevel());
            self::assertSame(1, $this->transferRowCount($tenant));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * Same interleaving as above, but the parent reuses the key with a
     * different body: the catch branch's locking re-read finds a different
     * request hash, so the parent gets the 409 conflict and moves nothing.
     */
    public function testConcurrentSameKeyDifferentBodyConflictsAndMovesOnce(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcsamekey2';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 10);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');

            $handle = $this->launch('hold_transfer', [
                'tenant' => $tenant,
                'from' => $main,
                'to' => $wh1,
                'lines' => [['variant_uuid' => self::A, 'quantity' => 4]],
                'key' => 'race-same-key-other-body',
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $conflict = null;
            try {
                $this->inventory->transfer(
                    $this->serverContext,
                    $main,
                    $wh1,
                    [['variant_uuid' => self::A, 'quantity' => 5]],
                    'race-same-key-other-body'
                );
            } catch (StockTransferConflictException $e) {
                $conflict = $e;
            }
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertInstanceOf(StockTransferConflictException::class, $conflict, 'same key, different body: 409');
            self::assertFalse($child['replayed']);
            self::assertSame(6, $this->levelAt($tenant, self::A, $main));
            self::assertSame(4, $this->levelAt($tenant, self::A, $wh1));
            self::assertSame(10, $this->total($tenant, self::A));
            $this->assertLevelsSumToTotal($tenant, self::A);
            self::assertSame(1, $this->transferRowCount($tenant));
            self::assertSame(2, $this->movementRowCount($tenant));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * Lazy default creation (spec §7.2) racing on a tenant with no locations:
     * the parent's insert blocks on the `(tenant_uuid, default_marker)` unique
     * index until the child commits, then takes the duplicate path (savepoint
     * rollback + locking re-read) and returns the child's default. The parent
     * calls defaultFor() standalone, as a request outside any transaction does.
     */
    public function testConcurrentDefaultCreationYieldsOneDefault(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcdefault1';
        $this->bootLane($tenant);

        try {
            self::assertSame(0, $this->locationRowCount($tenant));

            $handle = $this->launch('hold_default', ['tenant' => $tenant, 'sleepMs' => self::HOLD_MS]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $mine = $this->resolver->defaultFor($this->serverContext, $tenant);
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertSame($child['defaultUuid'], $mine, 'both callers resolve the same default');
            self::assertSame(1, $this->defaultRowCount($tenant));
            self::assertSame(1, $this->locationRowCount($tenant));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * The same race with the parent already inside a transaction, the shape
     * most production callers have (stock writes resolve the default inside
     * their own transaction): the duplicate is undone at the savepoint only,
     * so the parent's transaction stays usable and its next stock write
     * commits at the child's default.
     */
    public function testConcurrentDefaultCreationInsideOpenTransactionKeepsItUsable(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcdefault2';
        $this->bootLane($tenant);

        try {
            $handle = $this->launch('hold_default', ['tenant' => $tenant, 'sleepMs' => self::HOLD_MS]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $mine = $this->server->transaction(function () use ($tenant): string {
                $default = $this->resolver->defaultFor($this->serverContext, $tenant);
                $this->stock->ensureRow($this->serverContext, $tenant, self::A, true);
                $this->stock->increment($this->serverContext, $tenant, self::A, 2);

                return $default;
            });
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertSame($child['defaultUuid'], $mine);
            self::assertSame(1, $this->defaultRowCount($tenant));
            self::assertSame(1, $this->locationRowCount($tenant));
            self::assertSame([$mine => 2], $this->levelsOf($tenant, self::A));
            self::assertSame(2, $this->total($tenant, self::A));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * C8: the same race where the two creators use DIFFERENT codes, so only the
     * `(tenant_uuid, default_marker)` unique index can stop a second default
     * (with equal codes the `(tenant_uuid, code)` index may fire first and mask
     * it). The child inserts a default coded HQ and holds; the parent's lazy
     * default (MAIN) blocks on the default-marker index, fails once the child
     * commits, and returns the child's HQ default. One default, one location.
     */
    public function testConcurrentDefaultCreationWithDifferentCodesIsStoppedByTheDefaultMarker(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcdefault3';
        $this->bootLane($tenant);

        try {
            $handle = $this->launch('hold_insert_default', [
                'tenant' => $tenant,
                'code' => 'HQ',
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $this->recordStatements();
            $parentStart = microtime(true);
            $mine = $this->resolver->defaultFor($this->serverContext, $tenant);
            $parentEnd = microtime(true);
            $statements = $this->recordedStatements();

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertCount(1, $this->matching($statements, self::LOCATION_INSERT), 'the parent tried its MAIN');
            self::assertSame($child['defaultUuid'], $mine, 'the parent resolves the child\'s default');
            self::assertSame(1, $this->defaultRowCount($tenant));
            $codes = array_column(
                $this->server->table('commerce_stock_locations')->where('tenant_uuid', '=', $tenant)->get(),
                'code'
            );
            self::assertSame(['HQ'], $codes, 'the parent\'s MAIN insert was undone');
        } finally {
            $this->stopRecordingStatements();
            $this->tearDownLane($tenant);
        }
    }

    /**
     * C6: the SHARED-lock branch of lazy default creation (the resolver's
     * duplicate catch re-reads the winner with the shared lock): a tenant with
     * legacy stock and no location at all. The child creates the default (MAIN)
     * and holds; the parent's `null`-location receipt adopts, so it reads the
     * default with the shared lock and, finding none, creates it.
     * - PostgreSQL: the shared read of a row another session has not committed
     *   finds nothing and does not wait; the parent's insert waits on the unique
     *   index, fails once the child commits, and the shared re-read returns the
     *   child's default.
     * - MySQL (5.7 and 8.0, measured): the shared read itself waits for the
     *   child's uncommitted row and then returns it; the parent never inserts.
     * Either way: one default, the opening balance and the receipt both at it.
     */
    public function testAdoptingReceiptRacingTheDefaultsCreationUsesTheWinner(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcdefault4';
        $this->bootLane($tenant);

        try {
            $this->server->table('commerce_stock')->insert([
                'uuid' => 'slrcdef4stk1',
                'tenant_uuid' => $tenant,
                'variant_uuid' => self::A,
                'quantity' => 6,
                'tracked' => true,
            ]);
            self::assertSame(0, $this->locationRowCount($tenant), 'no location yet: the default is created lazily');

            $handle = $this->launch('hold_default', ['tenant' => $tenant, 'sleepMs' => self::HOLD_MS]);
            $this->awaitHeld($handle);

            $this->recordStatements();
            $parentStart = microtime(true);
            $this->stock->increment($this->serverContext, $tenant, self::A, 1);
            $parentEnd = microtime(true);
            $statements = $this->recordedStatements();

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            $default = (string) $child['defaultUuid'];
            self::assertSame(1, $this->defaultRowCount($tenant));
            self::assertSame(1, $this->locationRowCount($tenant));
            self::assertSame([$default => 7], $this->levelsOf($tenant, self::A), 'adopted once, at the winner');
            self::assertSame(7, $this->total($tenant, self::A));

            $inserts = $this->matching($statements, self::LOCATION_INSERT);
            if (ServerLane::driver() === 'pgsql') {
                self::assertCount(1, $inserts, 'PostgreSQL: the shared read found nothing, the parent inserted');
                $afterInsert = array_slice($statements, (int) array_search($inserts[0], $statements, true) + 1);
                self::assertNotSame(
                    [],
                    $this->matching($afterInsert, self::DEFAULT_SHARE_READ),
                    'the duplicate was resolved by the SHARED re-read'
                );
            } else {
                self::assertSame([], $inserts, 'MySQL: the shared read waited for the child\'s row and found it');
            }
        } finally {
            $this->stopRecordingStatements();
            $this->tearDownLane($tenant);
        }
    }

    /**
     * Two first receipts at a location the variant has no level row for: the
     * parent's insert blocks on the `(tenant, variant, location)` unique index,
     * then createLevel's duplicate path re-reads the child's row with a locking
     * read and addToLevel adds to it.
     */
    public function testConcurrentFirstReceiptsAtNewLocation(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcreceipt1';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 10);
            $main = $this->main($tenant);
            $wh2 = $this->createLocation('WH2');
            self::assertSame([$main => 10], $this->levelsOf($tenant, self::A), 'adopted, nothing at WH2 yet');

            $handle = $this->launch('hold_increment', [
                'tenant' => $tenant,
                'variant' => self::A,
                'quantity' => 2,
                'location' => $wh2,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $this->stock->increment($this->serverContext, $tenant, self::A, 3, $wh2);
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertSame(1, $this->levelRowCountAt($tenant, self::A, $wh2), 'one WH2 level row');
            self::assertSame(5, $this->levelAt($tenant, self::A, $wh2));
            self::assertSame(10, $this->levelAt($tenant, self::A, $main));
            self::assertSame(15, $this->total($tenant, self::A));
            $this->assertLevelsSumToTotal($tenant, self::A);
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * Lazy adoption (spec §7.3) with a default that never changes: the child
     * adopts the legacy balance at MAIN and holds; the parent's cheap check
     * sees no levels, it waits on the total-row lock, and its locking re-check
     * then finds the child's level and skips adoption.
     *
     * C8: the outcome alone cannot tell which branch skipped the second
     * adoption (createLevel's duplicate catch would also end with one MAIN
     * row), so the parent's statements are recorded: it never tries to insert
     * a level row (the locking re-check, step 3, returned first). A later write
     * of the now-levelled variant returns at the cheap check (step 1): it never
     * locks the total row ahead of its level row.
     */
    public function testAdoptionRaceWithStableDefaultCreatesExactlyOneLevel(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcadopt001';
        $this->bootLane($tenant);

        try {
            $this->seedLegacyStock($tenant, self::A, 6);
            $main = $this->main($tenant);

            $handle = $this->launch('hold_adopt', [
                'tenant' => $tenant,
                'variant' => self::A,
                'quantity' => 1,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $this->recordStatements();
            $parentStart = microtime(true);
            $this->stock->increment($this->serverContext, $tenant, self::A, 1);
            $parentEnd = microtime(true);
            $racing = $this->recordedStatements();

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertSame([$main => 8], $this->levelsOf($tenant, self::A), 'one level row, adopted once');
            self::assertSame(8, $this->total($tenant, self::A));
            self::assertNotSame([], $this->matching($racing, self::TOTAL_ROW_LOCK), 'the parent locked the total row');
            self::assertSame(
                [],
                $this->matching($racing, self::LEVEL_INSERT),
                'the locking re-check skipped adoption; no level insert was attempted'
            );

            $this->recordStatements();
            $this->stock->increment($this->serverContext, $tenant, self::A, 1);
            $levelled = $this->recordedStatements();
            self::assertSame(
                [],
                $this->matching($levelled, self::TOTAL_ROW_LOCK),
                'a levelled variant returns at the cheap check, before any total-row lock'
            );
            self::assertSame([$main => 9], $this->levelsOf($tenant, self::A));
        } finally {
            $this->stopRecordingStatements();
            $this->tearDownLane($tenant);
        }
    }

    /**
     * Lazy adoption racing a default change (spec §7.3's motivating race), with
     * adoption reading the default under a SHARED lock:
     * 1. child A adopts the legacy balance at MAIN (share-locking the MAIN row)
     *    and holds its transaction open;
     * 2. child B's makeDefault(WH1) needs MAIN `FOR UPDATE`, so it blocks until
     *    A commits -- the opening balance can never land at a default that is
     *    being replaced;
     * 3. the parent writes only after B committed, so its (null-location)
     *    increment resolves the NEW default and lands at WH1.
     * Invariants: total 8 == SUM(levels); the opening balance 6 adopted exactly
     * once, at MAIN; WH1 holds the parent's unit. No row count is asserted.
     */
    public function testAdoptionRaceAcrossDefaultChangeAdoptsOpeningBalanceOnce(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcadopt002';
        $this->bootLane($tenant);

        try {
            $this->seedLegacyStock($tenant, self::A, 6);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            self::assertSame([], $this->levelsOf($tenant, self::A), 'legacy stock, WH1 empty');

            $adopter = $this->launch('hold_adopt', [
                'tenant' => $tenant,
                'variant' => self::A,
                'quantity' => 1,
                'sleepMs' => 1600,
            ]);
            $this->awaitHeld($adopter);
            $changer = $this->launch('change_default', ['tenant' => $tenant, 'location' => $wh1, 'sleepMs' => 0]);

            // B can only finish after A commits; collect both before the parent writes.
            $changed = $this->collect($changer);
            $adopted = $this->collect($adopter);
            self::assertTrue($adopted['ok'] ?? false, 'adopter: ' . json_encode($adopted));
            self::assertTrue($changed['ok'] ?? false, 'default change: ' . json_encode($changed));
            self::assertSame(1, $adopted['attempts'], 'the adopter ran once');
            self::assertSame(1, $changed['attempts'], 'the default change ran once');
            self::assertSame($wh1, $changed['defaultUuid']);

            // The shared lock ordered them: A held its adoption before B began, B began
            // well before A committed, and B's makeDefault completed only after A released.
            self::assertLessThan($changed['startedAt'], $adopted['heldAt'], 'A adopted before the change began');
            self::assertGreaterThanOrEqual(
                self::MIN_OVERLAP_S,
                (float) $adopted['releasedAt'] - (float) $changed['startedAt'],
                'the default change began well before the adopter committed'
            );
            self::assertGreaterThanOrEqual(
                (float) $adopted['releasedAt'],
                (float) $changed['heldAt'],
                'the default change blocked until the adopter committed'
            );

            $parentStart = microtime(true);
            self::assertLessThan($parentStart, $changed['committedAt'], 'the default moved before the parent wrote');
            $this->stock->increment($this->serverContext, $tenant, self::A, 1);

            $levels = $this->levelsOf($tenant, self::A);
            self::assertSame(8, $this->total($tenant, self::A));
            self::assertSame(
                8,
                array_sum($levels),
                'SUM(levels) == total; a second adoption would add the opening balance again'
            );

            $opening = array_filter($levels, static fn (int $quantity): bool => $quantity >= 6);
            self::assertSame(
                [$main],
                array_keys($opening),
                'the opening balance 6 is held by exactly one location: MAIN, the default at adoption time'
            );
            self::assertGreaterThanOrEqual(
                1,
                $levels[$wh1] ?? 0,
                'the parent\'s increment landed at the new default WH1'
            );
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * C7, the reverse interleaving: the default change is in flight FIRST. The
     * child runs makeDefault(WH1) and holds it (MAIN and WH1 locked, not
     * committed); the parent's write then adopts the legacy variant, so it reads
     * the default with the shared lock, waits for the child, and only goes on
     * once the change committed. Adoption lands at the NEW default WH1: exactly
     * one level row holds the opening balance, SUM(levels) == total, and no
     * second default (nor a stray MAIN) is created.
     * - PostgreSQL (measured): the shared read re-checks MAIN after the wait,
     *   no longer finds it the default and returns nothing; lazy creation then
     *   fails on the unique index (MAIN's code already exists) and the shared
     *   re-read returns WH1.
     * - MySQL 5.7 / 8.0 (measured): the shared read returns WH1 after the wait.
     *
     * @dataProvider adoptingWritesBehindADefaultChange
     */
    public function testAdoptionBehindAnInFlightDefaultChangeLandsAtTheNewDefault(string $write): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcreverse1';
        $this->bootLane($tenant);

        try {
            $this->seedLegacyStock($tenant, self::A, 6);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            $wh2 = $this->createLocation('WH2');
            self::assertSame([], $this->levelsOf($tenant, self::A), 'legacy stock: not adopted yet');

            $handle = $this->launch('change_default', [
                'tenant' => $tenant,
                'location' => $wh1,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $this->recordStatements();
            $parentStart = microtime(true);
            $result = match ($write) {
                'increment' => $this->stock->increment($this->serverContext, $tenant, self::A, 1),
                'decrement' => $this->stock->decrement($this->serverContext, $tenant, self::A, 1),
                'receipt at WH2' => $this->stock->increment($this->serverContext, $tenant, self::A, 1, $wh2),
            };
            $parentEnd = microtime(true);
            $statements = $this->recordedStatements();

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);
            self::assertSame($wh1, $this->main($tenant), 'the default moved to WH1');

            $levels = $this->levelsOf($tenant, self::A);
            $expected = match ($write) {
                'increment' => [$wh1 => 7],
                'decrement' => [$wh1 => 5],
                'receipt at WH2' => [$wh1 => 6, $wh2 => 1],
            };
            ksort($expected);
            self::assertSame($expected, $levels, 'the opening balance was adopted once, at the new default');
            self::assertArrayNotHasKey($main, $levels, 'nothing at MAIN, the default being replaced');
            $this->assertLevelsSumToTotal($tenant, self::A);
            if ($write === 'decrement') {
                self::assertTrue($result, 'the sale was made from the adopted balance');
            }
            self::assertSame(1, $this->defaultRowCount($tenant));
            self::assertSame(3, $this->locationRowCount($tenant), 'no second default or stray MAIN was created');

            $lazyInserts = $this->matching($statements, self::LOCATION_INSERT);
            if (ServerLane::driver() === 'pgsql') {
                self::assertCount(1, $lazyInserts, 'PostgreSQL: the shared read found no default; lazy creation ran');
            } else {
                self::assertSame([], $lazyInserts, 'MySQL: the shared read returned WH1 after the wait');
            }
        } finally {
            $this->stopRecordingStatements();
            $this->tearDownLane($tenant);
        }
    }

    /** @return array<string,array{string}> */
    public static function adoptingWritesBehindADefaultChange(): array
    {
        return [
            'null-location increment' => ['increment'],
            'null-location sale' => ['decrement'],
            'receipt at an explicit location' => ['receipt at WH2'],
        ];
    }

    /**
     * A9, receipt first: the child receives stock at WH1 and holds; WH1 is
     * share-locked until it commits. The parent's archive takes WH1 `FOR UPDATE`
     * before its "holds no stock" check, so it waits for the receipt, then sees
     * the stock and refuses. Outcome: (archive refused, stock received).
     */
    public function testArchiveWaitsForAnInFlightReceiptAndRefuses(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcarchrcv1';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 5);
            $wh1 = $this->createLocation('WH1');

            $handle = $this->launch('hold_increment', [
                'tenant' => $tenant,
                'variant' => self::A,
                'quantity' => 2,
                'location' => $wh1,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $refusal = null;
            try {
                $this->locationService->archive($this->serverContext, $wh1);
            } catch (StockLocationConflictException $e) {
                $refusal = $e;
            }
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertNoStockOnArchived($tenant, $wh1);
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertNotNull($refusal, 'the archive saw the received stock and refused');
            self::assertSame('A location holding stock cannot be archived.', $refusal->getMessage());
            self::assertSame('active', $this->locationStatus($tenant, $wh1));
            self::assertSame(2, $this->levelAt($tenant, self::A, $wh1));
            self::assertSame(7, $this->total($tenant, self::A));
            $this->assertLevelsSumToTotal($tenant, self::A);
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * A9, archive first: the child archives WH1 and holds (row locked
     * `FOR UPDATE`, archived but uncommitted). The parent's receipt at WH1
     * reads the row with a shared lock, waits for the archive to commit, then
     * reads it archived and is refused. Outcome: (archived, receipt refused).
     */
    public function testReceiptWaitsForAnInFlightArchiveAndIsRefused(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcarchrcv2';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 5);
            $wh1 = $this->createLocation('WH1');

            $handle = $this->launch('hold_archive', [
                'tenant' => $tenant,
                'location' => $wh1,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $refusal = null;
            try {
                $this->stock->increment($this->serverContext, $tenant, self::A, 2, $wh1);
            } catch (ValidationException $e) {
                $refusal = $e;
            }
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            self::assertSame('archived', $child['status']);
            $this->assertNoStockOnArchived($tenant, $wh1);
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertNotNull($refusal, 'the receipt read the archived row and was refused');
            self::assertSame(['location_uuid' => ['Location is archived.']], $refusal->errors());
            self::assertSame('archived', $this->locationStatus($tenant, $wh1));
            self::assertSame(0, $this->levelRowCountAt($tenant, self::A, $wh1), 'no stock on the archived location');
            self::assertSame(5, $this->total($tenant, self::A));
            $this->assertLevelsSumToTotal($tenant, self::A);
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * A9 for transfer-in: the same archive-first race with a transfer INTO the
     * location being archived. The transfer is refused on `to` and moves nothing.
     */
    public function testTransferIntoALocationBeingArchivedIsRefused(): void
    {
        ServerLane::requireDriver();

        $tenant = 'slrcarchrcv3';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 5);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');

            $handle = $this->launch('hold_archive', [
                'tenant' => $tenant,
                'location' => $wh1,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $refusal = null;
            try {
                $this->inventory->transfer(
                    $this->serverContext,
                    $main,
                    $wh1,
                    [['variant_uuid' => self::A, 'quantity' => 2]],
                    'race-transfer-into-archive'
                );
            } catch (ValidationException $e) {
                $refusal = $e;
            }
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertNoStockOnArchived($tenant, $wh1);
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertNotNull($refusal, 'the transfer read the archived destination and was refused');
            self::assertSame(['to' => ['Location is archived.']], $refusal->errors());
            self::assertSame('archived', $this->locationStatus($tenant, $wh1));
            self::assertSame(0, $this->levelRowCountAt($tenant, self::A, $wh1));
            self::assertSame(5, $this->levelAt($tenant, self::A, $main));
            self::assertSame(0, $this->transferRowCount($tenant));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * A2 under a real concurrent claim: the child sells 2 of WH1's 3 units and
     * holds. The parent's transfer of 3 out of WH1 takes its snapshot while the
     * sale is uncommitted (WH1 = 3 in that snapshot), blocks on the level row,
     * and is refused once the sale commits. The shortage reports what WH1 held
     * when the move was refused (1), read with a locking (current) read. On
     * MySQL REPEATABLE READ a plain read here would return the snapshot's 3; on
     * PostgreSQL READ COMMITTED it would not (each statement reads fresh).
     */
    public function testShortTransferReportsTheLockedAvailableNotTheSnapshot(): void
    {
        $tenant = 'slrcshortage';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 2);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            $this->stock->increment($this->serverContext, $tenant, self::A, 3, $wh1);

            $handle = $this->launch('hold_decrement', [
                'tenant' => $tenant,
                'variant' => self::A,
                'quantity' => 2,
                'location' => $wh1,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $shortage = null;
            try {
                $this->inventory->transfer(
                    $this->serverContext,
                    $wh1,
                    $main,
                    [['variant_uuid' => self::A, 'quantity' => 3]],
                    'race-short-transfer'
                );
            } catch (StockTransferShortageException $e) {
                $shortage = $e;
            }
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            self::assertTrue($child['decremented']);
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertNotNull($shortage, 'the transfer waited for the sale and was then short');
            self::assertSame(
                [['variant_uuid' => self::A, 'requested' => 3, 'available' => 1]],
                $shortage->shortages,
                'available is the locked value after the sale, not the snapshot\'s 3'
            );
            self::assertSame(1, $this->levelAt($tenant, self::A, $wh1));
            self::assertSame(2, $this->levelAt($tenant, self::A, $main));
            self::assertSame(3, $this->total($tenant, self::A));
            $this->assertLevelsSumToTotal($tenant, self::A);
            self::assertSame(0, $this->transferRowCount($tenant));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * The MySQL three-way cycle (final-fix report, M5 point 5), forced:
     * - A (one transaction, two variants) adopts X, so it holds the default
     *   MAIN share-locked, then pauses;
     * - C holds Y's stock row (as any earlier writer of Y in its transaction
     *   would), then pauses;
     * - B, makeDefault(WH1), queues for MAIN `FOR UPDATE` behind A's share lock;
     * - C adopts Y and asks for MAIN share-locked: InnoDB queues row-lock
     *   requests FIFO, so C waits behind B's queued exclusive request;
     * - A moves on to Y and waits for C's stock row: A -> C -> B -> A.
     * MySQL detects the deadlock and aborts one of the three; its outermost
     * transaction replays it. PostgreSQL grants C's share lock past the
     * waiting B (no FIFO for share-only holders), so there the same schedule
     * makes no cycle and nothing is replayed.
     * Invariants either way: each opening balance adopted exactly once, at one
     * location (MAIN, the default while A and C held it; WH1 for both when A
     * is the victim, see below), SUM(levels) == total, and the default ends at
     * WH1.
     */
    public function testAdoptionMakeDefaultThreeWayCycleIsDetectedAndReplayed(): void
    {
        $tenant = 'slrc3waycycl';
        $this->bootLane($tenant);
        $mysql = ServerLane::driver() === 'mysql';

        try {
            // X and Y are adopted; M is already levelled and sorts between them, so
            // the two adoptions' empty level ranges fall in different index gaps.
            // Without it they share one gap, and their gap locks add a second,
            // two-way cycle ({@see self::testFirstAdoptionsOfTwoVariantsCanDeadlockOnTheLevelGap()}).
            [$x, $m, $y] = ['slrc3wayvarA', 'slrc3wayvarM', 'slrc3wayvarZ'];
            self::assertTrue($x < $m && $m < $y);
            $this->seedLegacyStock($tenant, $x, 5);
            $this->seedTracked($tenant, $m, 1);
            $this->seedLegacyStock($tenant, $y, 4);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');

            $multi = $this->launch('hold_steps', [
                'tenant' => $tenant,
                'steps' => [
                    ['op' => 'increment', 'variant' => $x, 'quantity' => 1, 'location' => null],
                    // Long enough that C (adopting Y ~1.6s in) is queued, and seen
                    // queued by the parent's poll, well before A moves on to Y.
                    ['op' => 'sleep', 'ms' => 3500],
                    ['op' => 'increment', 'variant' => $y, 'quantity' => 1, 'location' => null],
                ],
                'sleepMs' => 0,
            ]);
            $aSession = $this->awaitStep($multi, 1);
            $holder = $this->launch('hold_steps', [
                'tenant' => $tenant,
                'steps' => [
                    ['op' => 'lock_stock', 'variant' => $y],
                    ['op' => 'sleep', 'ms' => 1300],
                    ['op' => 'increment', 'variant' => $y, 'quantity' => 1, 'location' => null],
                ],
                'sleepMs' => 0,
            ]);
            $this->awaitStep($holder, 1);
            $changer = $this->launch('change_default', ['tenant' => $tenant, 'location' => $wh1, 'sleepMs' => 0]);
            $bSession = $this->awaitSession($changer);

            self::assertSame(1, $this->awaitBlockedBy([$aSession], 1), 'B queues for MAIN behind A\'s share lock');
            // C asks for MAIN once its sleep step is done (A holds until its own 3.5s sleep ends).
            $this->awaitStep($holder, 2);
            if ($mysql) {
                self::assertSame(
                    2,
                    $this->awaitBlockedBy([$aSession, $bSession], 2),
                    'MySQL: C\'s share request on MAIN waits behind B\'s queued exclusive one'
                );
            } else {
                // C's adoption of Y (its share request on MAIN included) completes while A
                // still holds MAIN and B still waits for it.
                $this->awaitStep($holder, 3);
                self::assertSame(
                    1,
                    $this->sessionsBlockedBy([$aSession, $bSession]),
                    'PostgreSQL: C\'s share request on MAIN is granted past the waiting B'
                );
            }

            $a = $this->collect($multi);
            $c = $this->collect($holder);
            $b = $this->collect($changer);
            foreach (['A' => $a, 'B' => $b, 'C' => $c] as $name => $child) {
                self::assertTrue($child['ok'] ?? false, $name . ': ' . json_encode($child));
            }

            $attempts = [(int) $a['attempts'], (int) $b['attempts'], (int) $c['attempts']];
            // Where the opening balances land: at MAIN, the default A and C held
            // share-locked, unless A was the victim. Then A's adoption of X was undone,
            // B committed WH1 as the default before C's share request on the default
            // was granted, so C resolved (and adopted Y at) WH1, and A's replay adopted
            // X at WH1 too. Each balance is still adopted once, at one location.
            $openingAt = $main;
            if ($mysql) {
                $victim = $this->assertOneDeadlockReplay(
                    ['A' => $a, 'B' => $b, 'C' => $c],
                    'MySQL detected the cycle; exactly one of A, B, C was the victim and replayed once'
                );
                self::assertSame(4, array_sum($attempts));
                if ($victim === 'A') {
                    $openingAt = $wh1;
                }
            } else {
                self::assertSame([1, 1, 1], $attempts, 'no cycle, nothing replayed');
                $this->assertNoReplays(['A' => $a, 'B' => $b, 'C' => $c]);
            }
            self::assertSame($wh1, $b['defaultUuid']);
            self::assertSame($wh1, $this->main($tenant), 'the default ends at WH1');

            self::assertSame(6, $this->total($tenant, $x));
            self::assertSame(6, $this->total($tenant, $y));
            foreach ([$x => 5, $y => 4] as $variant => $opening) {
                $levels = $this->levelsOf($tenant, $variant);
                $this->assertLevelsSumToTotal($tenant, $variant);
                self::assertSame(
                    [$openingAt],
                    array_keys(array_filter($levels, static fn (int $q): bool => $q >= $opening)),
                    "the opening balance of {$variant} was adopted once, where the default was resolved"
                );
            }
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * MySQL gap locks and first adoption, measured: adoption's locking re-check
     * of a variant's (empty) level range takes a next-key lock on the first
     * index record after it, gap included, and the opening-balance insert then
     * holds that gap (inherited). A second variant whose level falls in the
     * same gap waits for it, whatever its stock row: here P adopts X and holds
     * its transaction, Q adopts Y (Y sorts just after X, no level after them)
     * and waits on P. When P then writes Y it waits for Q's stock row: P -> Q
     * -> P, a deadlock between two adoptions of different variants. InnoDB
     * detects it and the victim's outermost transaction replays. Any two
     * variants whose first levels fall between the same two index records
     * qualify (index order is tenant, variant, location; adjacent tenants with
     * no levels between them included). PostgreSQL has no gap locks: Q never
     * waits and nothing is replayed.
     */
    public function testFirstAdoptionsOfTwoVariantsCanDeadlockOnTheLevelGap(): void
    {
        $tenant = 'slrcgapadopt';
        $this->bootLane($tenant);
        $mysql = ServerLane::driver() === 'mysql';

        try {
            [$x, $y] = ['slrcgapadopX', 'slrcgapadopY'];
            $this->seedLegacyStock($tenant, $x, 3);
            $this->seedLegacyStock($tenant, $y, 2);
            $main = $this->main($tenant);

            $p = $this->launch('hold_steps', [
                'tenant' => $tenant,
                'steps' => [
                    ['op' => 'increment', 'variant' => $x, 'quantity' => 1, 'location' => null],
                    ['op' => 'sleep', 'ms' => 1200],
                    ['op' => 'increment', 'variant' => $y, 'quantity' => 1, 'location' => null],
                ],
                'sleepMs' => 0,
            ]);
            $pSession = $this->awaitStep($p, 1);
            $q = $this->launch('hold_adopt', ['tenant' => $tenant, 'variant' => $y, 'quantity' => 1, 'sleepMs' => 0]);

            if ($mysql) {
                self::assertSame(
                    1,
                    $this->awaitBlockedBy([$pSession], 1),
                    'Q\'s adoption of Y waits on P\'s level gap'
                );
            }

            $first = $this->collect($p);
            $second = $this->collect($q);
            foreach (['P' => $first, 'Q' => $second] as $name => $child) {
                self::assertTrue($child['ok'] ?? false, $name . ': ' . json_encode($child));
            }
            $attempts = [(int) $first['attempts'], (int) $second['attempts']];
            if ($mysql) {
                $this->assertOneDeadlockReplay(['P' => $first, 'Q' => $second], 'MySQL detected the cycle');
                self::assertSame(3, array_sum($attempts), 'the victim replayed once');
            } else {
                self::assertSame([1, 1], $attempts, 'no gap locks, no cycle');
                $this->assertNoReplays(['P' => $first, 'Q' => $second]);
                self::assertLessThan((float) $first['stepsAt'][2], (float) $second['committedAt'], 'Q never waited');
            }

            self::assertSame(4, $this->total($tenant, $x));
            self::assertSame(4, $this->total($tenant, $y));
            self::assertSame([$main => 4], $this->levelsOf($tenant, $x), 'X adopted once');
            self::assertSame([$main => 4], $this->levelsOf($tenant, $y), 'Y adopted once');
            $this->assertLevelsSumToTotal($tenant, $x);
            $this->assertLevelsSumToTotal($tenant, $y);
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * Gap locks (MySQL REPEATABLE READ) and location creation, measured: a
     * location created while another transaction holds an adoption (the
     * default share-locked, the stock row and the empty level range locked)
     * or a receipt at an explicit location (that row share-locked) does not
     * wait at all. Creation inserts one `commerce_stock_locations` row; those
     * transactions hold record locks on existing location rows (unique-index
     * equality reads), never a gap the new row falls into.
     */
    public function testCreatingALocationDoesNotWaitForAnInFlightAdoptionOrReceipt(): void
    {
        $tenant = 'slrcgapcreat';
        $this->bootLane($tenant);

        try {
            $this->seedLegacyStock($tenant, self::A, 3);
            $this->seedTracked($tenant, self::B, 2);
            $wh1 = $this->createLocation('WH1');

            foreach (
                [
                    'adoption' => ['hold_adopt', ['variant' => self::A, 'quantity' => 1]],
                    'receipt' => ['hold_increment', ['variant' => self::B, 'quantity' => 1, 'location' => $wh1]],
                ] as $label => [$action, $args]
            ) {
                $handle = $this->launch($action, ['tenant' => $tenant, 'sleepMs' => self::HOLD_MS] + $args);
                $this->awaitHeld($handle);

                $parentStart = microtime(true);
                $created = $this->createLocation('NEW' . strtoupper(substr($label, 0, 3)));
                $parentEnd = microtime(true);

                $child = $this->collect($handle);
                self::assertTrue($child['ok'] ?? false, $label . ': ' . json_encode($child));
                self::assertLessThan($parentStart, (float) $child['heldAt'], "{$label}: the child held first");
                self::assertLessThan(
                    (float) $child['releasedAt'],
                    $parentEnd,
                    "{$label}: the location was created while the child still held its transaction"
                );
                self::assertSame('active', $this->locationStatus($tenant, $created));
            }
            self::assertSame(4, $this->locationRowCount($tenant));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * The one measured case where creating a location waits: the tenant has no
     * default yet, and an in-flight first write (here an adoption) has just
     * created it lazily, uncommitted. Creation first resolves the default:
     * its own lazy insert of the default row waits on that uncommitted row
     * (the unique `(tenant_uuid, default_marker)` check), then takes the
     * duplicate path and re-reads the winner. Bound: it waits only for that
     * one transaction, then succeeds; nothing fails or deadlocks, and the
     * tenant has exactly one default.
     */
    public function testCreatingALocationWaitsOnlyForAnUncommittedLazyDefault(): void
    {
        $tenant = 'slrcgapdeflt';
        $this->bootLane($tenant);

        try {
            $this->seedLegacyStock($tenant, self::A, 3);
            $this->server->table('commerce_stock_locations')->where('tenant_uuid', '=', $tenant)->delete();
            self::assertSame(0, $this->locationRowCount($tenant), 'legacy stock, no default yet');

            $handle = $this->launch('hold_adopt', [
                'tenant' => $tenant,
                'variant' => self::A,
                'quantity' => 1,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $created = $this->createLocation('WH1');
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertSame(1, $this->defaultRowCount($tenant));
            self::assertSame(2, $this->locationRowCount($tenant));
            self::assertSame('active', $this->locationStatus($tenant, $created));
            $default = $this->main($tenant);
            self::assertNotSame($created, $default);
            self::assertSame([$default => 4], $this->levelsOf($tenant, self::A));
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * L1 / R20: a `null`-location write that adopts must place the opening
     * balance and its own write at the SAME default. Schedule (the parent is
     * the writer W, variant X legacy stock 5, no level rows):
     * 1. child H holds X's stock row (`lock_stock`);
     * 2. W starts: it resolves its `null` location, then adoption waits on H
     *    for X's stock row;
     * 3. child M runs makeDefault(WH1) while W waits;
     * 4. H commits and W goes on.
     * Before R20, W read the default plainly in step 2 (MAIN), so M committed
     * at once and adoption's own share-locked read then found WH1: on
     * PostgreSQL READ COMMITTED the opening balance landed at WH1 and the write
     * at MAIN (a split receipt; a refused negative adjust). With R20 W holds
     * the default MAIN with the shared lock from step 2, M waits for W, and the
     * balance and the write both land at MAIN. (On MySQL the old code replayed
     * instead of splitting; the outcome asserted here holds on every engine.)
     *
     * @dataProvider nullLocationAdoptingWrites
     */
    public function testNullLocationWriteThatAdoptsNeverSplitsFromItsOpeningBalance(string $write): void
    {
        $tenant = 'slrcnullsplt';
        $this->bootLane($tenant);

        try {
            $x = 'slrcnullsplX';
            $this->seedLegacyStock($tenant, $x, 5);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            $wh2 = $this->createLocation('WH2');
            $this->locationService->archive($this->serverContext, $wh2);

            $holder = $this->launch('hold_steps', [
                'tenant' => $tenant,
                'steps' => [['op' => 'lock_stock', 'variant' => $x]],
                'sleepMs' => 1500,
            ]);
            $this->awaitHeld($holder);
            $changer = $this->launch('change_default', [
                'tenant' => $tenant,
                'location' => $wh1,
                'sleepMs' => 0,
                'startDelayMs' => 400,
            ]);

            $result = match ($write) {
                'increment' => $this->stock->increment($this->serverContext, $tenant, $x, 1),
                'adjust up' => $this->inventory->adjustAt($this->serverContext, $x, 1),
                'adjust down' => $this->inventory->adjustAt($this->serverContext, $x, -1),
                'restock fallback' => $this->stock->restock(
                    $this->serverContext,
                    $tenant,
                    $x,
                    1,
                    $wh2,
                    'cancel',
                    'slrcnullref1'
                ),
            };
            $parentEnd = microtime(true);

            $held = $this->collect($holder);
            $changed = $this->collect($changer);
            self::assertTrue($held['ok'] ?? false, 'holder: ' . json_encode($held));
            self::assertTrue($changed['ok'] ?? false, 'default change: ' . json_encode($changed));
            self::assertLessThan($changed['startedAt'], $held['heldAt'], 'H held X before M began');
            self::assertLessThan(
                (float) $held['releasedAt'],
                (float) $changed['startedAt'],
                'M began while W was still waiting on H'
            );
            $expected = $write === 'adjust down' ? 4 : 6;
            self::assertSame(
                [$main => $expected],
                $this->levelsOf($tenant, $x),
                'the opening balance and the write landed together at MAIN, the default W locked'
            );
            self::assertSame($expected, $this->total($tenant, $x));
            self::assertSame($wh1, $this->main($tenant), 'the default moved afterwards');
            self::assertGreaterThanOrEqual(
                $parentEnd,
                (float) $changed['heldAt'],
                'M\'s makeDefault waited for W, which held the default with the shared lock'
            );
            if ($write === 'adjust down') {
                self::assertSame(['quantity' => 4, 'location_quantity' => 4, 'location_uuid' => $main], $result);
            }
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /**
     * A29: ensureRow()'s quantity-0 level row for a new tracked variant goes to
     * the default read with the shared lock, like any receipt with no location.
     * Child M runs makeDefault(WH1) and holds it uncommitted; the parent's
     * ensureRow() then waits for M and creates the row at WH1. Before A29 its
     * plain read returned MAIN at once (MVCC: M had not committed) and the row
     * was created at the default M was replacing.
     */
    public function testEnsureRowCreatesTheEmptyLevelAtTheDefaultAnInFlightChangeCommits(): void
    {
        $tenant = 'slrcensurerw';
        $this->bootLane($tenant);

        try {
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');

            $changer = $this->launch('change_default', ['tenant' => $tenant, 'location' => $wh1, 'sleepMs' => 1500]);
            $this->awaitHeld($changer);
            $this->stock->ensureRow($this->serverContext, $tenant, 'slrcensureY1', true);
            $parentEnd = microtime(true);

            $changed = $this->collect($changer);
            self::assertTrue($changed['ok'] ?? false, 'default change: ' . json_encode($changed));
            self::assertLessThan($parentEnd, (float) $changed['heldAt'], 'M held the change before the parent ran');
            self::assertGreaterThanOrEqual(
                (float) $changed['releasedAt'],
                $parentEnd,
                'the parent waited for M to commit'
            );
            self::assertSame([$wh1 => 0], $this->levelsOf($tenant, 'slrcensureY1'), 'not at the replaced MAIN');
            self::assertNotSame($main, $wh1);
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    /** @return array<string,array{string}> */
    public static function nullLocationAdoptingWrites(): array
    {
        return [
            'increment' => ['increment'],
            'adjust up' => ['adjust up'],
            'adjust down' => ['adjust down'],
            'restock fallback' => ['restock fallback'],
        ];
    }

    /**
     * A16 (R20): a receipt with no location holds the default MAIN with the
     * shared lock until it commits. The parent then moves the default to WH1
     * (makeDefault waits for the receipt) and archives MAIN, which by then
     * holds the receipt's units and is refused. Before R20 the receipt read
     * the default plainly and held no lock on it: makeDefault committed at
     * once and archive's SUM missed the uncommitted units, so they landed on
     * an archived location. Outcome either way: never stock on an archived
     * location.
     */
    public function testNullLocationReceiptBlocksMovingAndArchivingTheDefaultUnderIt(): void
    {
        $tenant = 'slrcnullarch';
        $this->bootLane($tenant);

        try {
            $this->stock->ensureRow($this->serverContext, $tenant, self::A, true);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            self::assertSame([$main => 0], $this->levelsOf($tenant, self::A), 'levelled, MAIN empty');

            $handle = $this->launch('hold_increment', [
                'tenant' => $tenant,
                'variant' => self::A,
                'quantity' => 2,
                'location' => null,
                'sleepMs' => self::HOLD_MS,
            ]);
            $this->awaitHeld($handle);

            $parentStart = microtime(true);
            $this->locationService->makeDefault($this->serverContext, $wh1);
            $parentEnd = microtime(true);
            $refusal = null;
            try {
                $this->locationService->archive($this->serverContext, $main);
            } catch (StockLocationConflictException $e) {
                $refusal = $e;
            }

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertNoStockOnArchived($tenant, $main);
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertNotNull($refusal, 'MAIN held the receipt\'s units by the time it could be archived');
            self::assertSame('A location holding stock cannot be archived.', $refusal->getMessage());
            self::assertSame('active', $this->locationStatus($tenant, $main));
            self::assertSame(2, $this->levelAt($tenant, self::A, $main));
            self::assertSame($wh1, $this->main($tenant));
            $this->assertLevelsSumToTotal($tenant, self::A);
        } finally {
            $this->tearDownLane($tenant);
        }
    }

    // --- lane plumbing -----------------------------------------------------

    private function bootLane(string $tenant): void
    {
        $this->server = ServerLane::migratedConnection();
        $this->serverContext = $this->laneContext($this->server);

        $tenants = new class ($tenant) implements CurrentTenantResolver {
            public function __construct(private string $tenant)
            {
            }

            public function tenantUuid(ApplicationContext $context): string
            {
                return $this->tenant;
            }
        };
        $repository = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($repository);
        $this->locationService = new StockLocationService($repository, $this->resolver, $tenants);
        $this->stock = new StockRepository(null, $this->resolver);
        $this->inventory = new InventoryService(
            $this->stock,
            $tenants,
            locations: $this->resolver,
            transfers: new StockTransferRepository(),
        );

        $this->purgeStockTenant($this->server, $tenant);
    }

    /**
     * Collects every child still running (so none writes after the purge), then
     * purges, always (C12): a child that fails to collect (timeout, garbage
     * output) does not stop the others being reaped or the purge. Its failure
     * is kept for {@see self::tearDown()}, which reports it only when the test
     * body passed, so it never masks the body's own failure.
     */
    private function tearDownLane(string $tenant): void
    {
        $failure = null;
        foreach ($this->openChildren as $handle) {
            try {
                $this->collectRaceChild($handle);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        $this->openChildren = [];
        $this->purgeStockTenant($this->server, $tenant);
        $this->laneTeardownFailure ??= $failure;
    }

    protected function tearDown(): void
    {
        $failure = $this->laneTeardownFailure;
        $this->laneTeardownFailure = null;
        parent::tearDown();

        if ($failure !== null && $this->status()->isSuccess()) {
            throw $failure;
        }
    }

    /**
     * @param array<string,mixed> $args
     * @return array{0: resource, 1: array<int,resource>}
     */
    private function launch(string $action, array $args): array
    {
        $handle = $this->launchRaceChild(self::FIXTURE, $this->laneConfig(), $action, $args);
        $this->openChildren[] = $handle;

        return $handle;
    }

    /**
     * @param array{0: resource, 1: array<int,resource>} $handle
     * @return array<string,mixed>
     */
    private function collect(array $handle): array
    {
        $this->openChildren = array_values(array_filter(
            $this->openChildren,
            static fn (array $open): bool => $open[0] !== $handle[0]
        ));

        return $this->collectRaceChild($handle);
    }

    /**
     * Proves the race overlapped: the child's write was done (transaction
     * open) before the parent started, the parent started well before the
     * child committed, and the parent only returned once the child was
     * committing, i.e. it blocked on the child's uncommitted rows.
     *
     * @param array<string,mixed> $child
     */
    private function assertParentWaitedOnChild(array $child, float $parentStart, float $parentEnd): void
    {
        self::assertSame(1, $child['attempts'], 'the holding child ran once');
        self::assertLessThan(
            $parentStart,
            (float) $child['heldAt'],
            'the child held its write before the parent began'
        );
        self::assertGreaterThanOrEqual(
            self::MIN_OVERLAP_S,
            (float) $child['releasedAt'] - $parentStart,
            'the parent began well before the child committed'
        );
        self::assertGreaterThanOrEqual(
            (float) $child['releasedAt'],
            $parentEnd,
            'the parent blocked until the child committed'
        );
    }

    // --- statement recording --------------------------------------------------

    /** Records, from now on, every statement the parent's session executes. */
    private function recordStatements(): void
    {
        QueryLoggingPdoStatement::$queries = [];
        $this->server->getPDO()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [QueryLoggingPdoStatement::class]);
    }

    /** @return list<string> the statements recorded since {@see self::recordStatements()} */
    private function recordedStatements(): array
    {
        $recorded = QueryLoggingPdoStatement::$queries;
        QueryLoggingPdoStatement::$queries = [];

        return $recorded;
    }

    private function stopRecordingStatements(): void
    {
        if (isset($this->server)) {
            $this->server->getPDO()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }
        QueryLoggingPdoStatement::$queries = [];
    }

    /**
     * @param list<string> $statements
     * @return list<string>
     */
    private function matching(array $statements, string $pattern): array
    {
        return array_values(array_filter(
            $statements,
            static fn (string $sql): bool => preg_match($pattern, trim($sql)) === 1
        ));
    }

    // --- fixtures and reads -------------------------------------------------

    /** A tracked variant created through StockRepository, its stock at the default. */
    private function seedTracked(string $tenant, string $variant, int $quantity): void
    {
        $this->stock->ensureRow($this->serverContext, $tenant, $variant, true);
        $this->stock->increment($this->serverContext, $tenant, $variant, $quantity);
    }

    private function main(string $tenant): string
    {
        return $this->resolver->defaultFor($this->serverContext, $tenant);
    }

    private function total(string $tenant, string $variant): int
    {
        return $this->stock->quantity($this->serverContext, $tenant, $variant);
    }

    private function levelAt(string $tenant, string $variant, string $location): int
    {
        return $this->stock->quantity($this->serverContext, $tenant, $variant, $location);
    }

    private function assertLevelsSumToTotal(string $tenant, string $variant): void
    {
        self::assertSame(
            $this->total($tenant, $variant),
            array_sum($this->levelsOf($tenant, $variant)),
            "SUM(levels) == total for {$variant}"
        );
    }

    private function levelRowCountAt(string $tenant, string $variant, string $location): int
    {
        return $this->server->table('commerce_stock_levels')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', $variant)
            ->where('location_uuid', '=', $location)
            ->count();
    }

    private function movementCount(string $tenant, string $transferUuid): int
    {
        return $this->server->table('commerce_stock_movements')
            ->where('tenant_uuid', '=', $tenant)
            ->where('reference_uuid', '=', $transferUuid)
            ->count();
    }

    private function transferRowCount(string $tenant): int
    {
        return $this->server->table('commerce_stock_transfers')->where('tenant_uuid', '=', $tenant)->count();
    }

    private function movementRowCount(string $tenant): int
    {
        return $this->server->table('commerce_stock_movements')->where('tenant_uuid', '=', $tenant)->count();
    }

    /** The A9 invariant, whichever side won: an archived location holds no stock. */
    private function assertNoStockOnArchived(string $tenant, string $location): void
    {
        if ($this->locationStatus($tenant, $location) !== 'archived') {
            return;
        }
        $row = $this->server->table('commerce_stock_levels')->executeRawFirst(
            'SELECT COALESCE(SUM(quantity), 0) AS held FROM commerce_stock_levels '
                . 'WHERE tenant_uuid = ? AND location_uuid = ?',
            [$tenant, $location]
        );
        self::assertSame(0, (int) ($row['held'] ?? 0), 'stock landed on an archived location');
    }

    private function locationStatus(string $tenant, string $location): string
    {
        $row = $this->server->table('commerce_stock_locations')
            ->where('tenant_uuid', '=', $tenant)
            ->where('uuid', '=', $location)
            ->first();

        return (string) ($row['status'] ?? '');
    }

    private function locationRowCount(string $tenant): int
    {
        return $this->server->table('commerce_stock_locations')->where('tenant_uuid', '=', $tenant)->count();
    }

    private function defaultRowCount(string $tenant): int
    {
        $row = $this->server->table('commerce_stock_locations')->executeRawFirst(
            'SELECT COUNT(*) AS n FROM commerce_stock_locations WHERE tenant_uuid = ? AND default_marker IS NOT NULL',
            [$tenant]
        );

        return (int) ($row['n'] ?? 0);
    }

    /**
     * Waits for the child to hold its work (its transaction still open) and
     * returns its database session (C15: instead of a fixed head start).
     *
     * @param array{0: resource, 1: array<int,resource>} $handle
     */
    private function awaitHeld(array $handle): int
    {
        return (int) $this->awaitRaceChildSignal(
            $handle,
            static fn (array $report): bool => $report['phase'] === 'held'
        )['session'];
    }

    /**
     * Waits until a hold_steps child has done `$steps` steps; its session.
     *
     * @param array{0: resource, 1: array<int,resource>} $handle
     */
    private function awaitStep(array $handle, int $steps): int
    {
        return (int) $this->awaitRaceChildSignal(
            $handle,
            static fn (array $report): bool => $report['phase'] === 'held'
                || ($report['phase'] === 'step' && (int) $report['step'] >= $steps)
        )['session'];
    }

    /**
     * Waits until the child is connected; its database session.
     *
     * @param array{0: resource, 1: array<int,resource>} $handle
     */
    private function awaitSession(array $handle): int
    {
        return (int) $this->awaitRaceChildSignal($handle, static fn (array $report): bool => true)['session'];
    }

    /**
     * C11: polls until `$expected` sessions wait on a lock one of `$holders`
     * holds (or is queued ahead for), up to 3s; the last count seen
     * ({@see ServerLane::sessionsBlockedBy()}).
     *
     * @param list<int> $holders
     */
    private function awaitBlockedBy(array $holders, int $expected): int
    {
        return ServerLane::awaitSessionsBlockedBy($this->server, $holders, $expected);
    }

    /** @param list<int> $holders */
    private function sessionsBlockedBy(array $holders): int
    {
        return ServerLane::sessionsBlockedBy($this->server, $holders);
    }

    /**
     * C8: a forced deadlock, proven from the children's OWN reports, never from
     * database-wide statistics (other sessions on the server cannot skew it):
     * each child's `retries` lists the failure behind every replay its outermost
     * frame made. Exactly one replay among `$children`, and its failure is a
     * deadlock the database detected (PostgreSQL SQLSTATE 40P01, MySQL error
     * 1213, reported under SQLSTATE 40001). Returns the victim's name.
     *
     * @param array<string,array<string,mixed>> $children
     */
    private function assertOneDeadlockReplay(array $children, string $message): string
    {
        $replays = $this->replays($children);
        self::assertCount(1, $replays, $message . ': ' . json_encode($replays));
        [$victim, $failure] = $replays[0];
        self::assertMatchesRegularExpression(
            '/SQLSTATE\[40P01\]|SQLSTATE\[40001\]: Serialization failure: 1213 /',
            $failure,
            "{$message}: {$victim} was replayed for a deadlock"
        );

        return $victim;
    }

    /** @param array<string,array<string,mixed>> $children */
    private function assertNoReplays(array $children): void
    {
        self::assertSame([], $this->replays($children), 'nothing was replayed');
    }

    /**
     * @param array<string,array<string,mixed>> $children
     * @return list<array{string, string}> [child name, failure message] per replay
     */
    private function replays(array $children): array
    {
        $replays = [];
        foreach ($children as $name => $child) {
            self::assertIsArray($child['retries'] ?? null, "{$name} reports its retries");
            foreach ($child['retries'] as $failure) {
                $replays[] = [$name, (string) $failure];
            }
        }

        return $replays;
    }
}
