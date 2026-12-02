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
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\PgsqlRaceLane;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Validation\ValidationException;

/**
 * Real-PostgreSQL race lane for stock locations (spec §6.3, §7.0-§7.3, §7.6,
 * §11): every race runs the contending writes in genuinely separate OS
 * processes with separate database sessions.
 *
 * Interleaving technique (as DraftFinalizationTest): the child performs its
 * write inside an open transaction and holds it for `sleepMs`; the parent
 * sleeps a head start, then performs its own write, which must contend with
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
    use PgsqlRaceLane;

    private const FIXTURE = __DIR__ . '/fixtures/stock_location_race_child.php';

    private const A = 'slrcvariantA';
    private const B = 'slrcvariantB';

    /** Parent head start: the child boots (~0.1s), writes and starts holding. */
    private const HEAD_START_US = 400_000;

    /** How long a holding child keeps its transaction open after its write. */
    private const HOLD_MS = 1200;

    /** The parent must have started at least this long before the child committed. */
    private const MIN_OVERLAP_S = 0.2;

    /** @var list<array{0: resource, 1: array<int,resource>}> children not yet collected */
    private array $openChildren = [];

    private Connection $pg;
    private ApplicationContext $pgContext;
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
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

        $tenant = 'slrcoversell';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 5);
            $wh1 = $this->createLocation('WH1');
            $this->stock->increment($this->pgContext, $tenant, self::A, 1, $wh1);

            $handle = $this->launch('hold_decrement', [
                'tenant' => $tenant,
                'variant' => self::A,
                'quantity' => 1,
                'location' => $wh1,
                'sleepMs' => self::HOLD_MS,
            ]);
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $mine = $this->stock->decrement($this->pgContext, $tenant, self::A, 1, $wh1);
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
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

        $tenant = 'slrcxfersale';
        $this->bootLane($tenant);

        try {
            $this->seedTracked($tenant, self::A, 4);
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            $this->stock->increment($this->pgContext, $tenant, self::A, 3, $wh1);

            $handle = $this->launch('hold_transfer', [
                'tenant' => $tenant,
                'from' => $wh1,
                'to' => $main,
                'lines' => [['variant_uuid' => self::A, 'quantity' => 3]],
                'key' => 'race-transfer-vs-sale',
                'sleepMs' => self::HOLD_MS,
            ]);
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $sold = $this->stock->decrement($this->pgContext, $tenant, self::A, 1, $wh1);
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
     * which then needs A@MAIN (T1) while T1 needs A@WH1 (T2): PostgreSQL
     * aborts one with 40P01, and that transfer's own outermost
     * `db()->transaction()` replays the WHOLE transfer (spec §7.0, §7.6).
     * Both transfers run standalone in children so each is its own outermost
     * frame; either may be the victim.
     */
    public function testOppositeTransfersBothComplete(): void
    {
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

        $tenant = 'slrcopposite';
        $this->bootLane($tenant);
        $gate = new Connection($this->pgConfig());
        $gatePdo = $gate->getPDO();

        try {
            $main = $this->main($tenant);
            $wh1 = $this->createLocation('WH1');
            foreach ([self::A, self::B] as $variant) {
                $this->seedTracked($tenant, $variant, 10);
                $this->stock->increment($this->pgContext, $tenant, $variant, 10, $wh1);
            }
            $deadlocksBefore = $this->deadlockCount();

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
                usleep(500_000);
                self::assertSame(1, $this->backendsWaitingOnLocks(), 'T2 must be queued on A@WH1 first');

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
                usleep(500_000);
                self::assertSame(
                    2,
                    $this->backendsWaitingOnLocks(),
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
            self::assertSame(1, $this->deadlocksSince($deadlocksBefore), 'PostgreSQL detected exactly one deadlock');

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
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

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
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $mine = $this->inventory->transfer($this->pgContext, $main, $wh1, $lines, 'race-same-key', 'NOTE-1');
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
     * Same interleaving as above, but the parent reuses the key with a
     * different body: the catch branch's locking re-read finds a different
     * request hash, so the parent gets the 409 conflict and moves nothing.
     */
    public function testConcurrentSameKeyDifferentBodyConflictsAndMovesOnce(): void
    {
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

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
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $conflict = null;
            try {
                $this->inventory->transfer(
                    $this->pgContext,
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
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

        $tenant = 'slrcdefault1';
        $this->bootLane($tenant);

        try {
            self::assertSame(0, $this->locationRowCount($tenant));

            $handle = $this->launch('hold_default', ['tenant' => $tenant, 'sleepMs' => self::HOLD_MS]);
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $mine = $this->resolver->defaultFor($this->pgContext, $tenant);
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
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

        $tenant = 'slrcdefault2';
        $this->bootLane($tenant);

        try {
            $handle = $this->launch('hold_default', ['tenant' => $tenant, 'sleepMs' => self::HOLD_MS]);
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $mine = $this->pg->transaction(function () use ($tenant): string {
                $default = $this->resolver->defaultFor($this->pgContext, $tenant);
                $this->stock->ensureRow($this->pgContext, $tenant, self::A, true);
                $this->stock->increment($this->pgContext, $tenant, self::A, 2);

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
     * Two first receipts at a location the variant has no level row for: the
     * parent's insert blocks on the `(tenant, variant, location)` unique index,
     * then createLevel's duplicate path re-reads the child's row with a locking
     * read and addToLevel adds to it.
     */
    public function testConcurrentFirstReceiptsAtNewLocation(): void
    {
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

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
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $this->stock->increment($this->pgContext, $tenant, self::A, 3, $wh2);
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
     */
    public function testAdoptionRaceWithStableDefaultCreatesExactlyOneLevel(): void
    {
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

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
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $this->stock->increment($this->pgContext, $tenant, self::A, 1);
            $parentEnd = microtime(true);

            $child = $this->collect($handle);
            self::assertTrue($child['ok'] ?? false, (string) json_encode($child));
            $this->assertParentWaitedOnChild($child, $parentStart, $parentEnd);

            self::assertSame([$main => 8], $this->levelsOf($tenant, self::A), 'one level row, adopted once');
            self::assertSame(8, $this->total($tenant, self::A));
        } finally {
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
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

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
            usleep(self::HEAD_START_US);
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
            $this->stock->increment($this->pgContext, $tenant, self::A, 1);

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
     * A9, receipt first: the child receives stock at WH1 and holds; WH1 is
     * share-locked until it commits. The parent's archive takes WH1 `FOR UPDATE`
     * before its "holds no stock" check, so it waits for the receipt, then sees
     * the stock and refuses. Outcome: (archive refused, stock received).
     */
    public function testArchiveWaitsForAnInFlightReceiptAndRefuses(): void
    {
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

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
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $refusal = null;
            try {
                $this->locationService->archive($this->pgContext, $wh1);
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
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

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
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $refusal = null;
            try {
                $this->stock->increment($this->pgContext, $tenant, self::A, 2, $wh1);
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
        if (getenv('COMMERCE_TEST_DB_DRIVER') !== 'pgsql') {
            self::markTestSkipped('Requires a PostgreSQL test lane.');
        }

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
            usleep(self::HEAD_START_US);

            $parentStart = microtime(true);
            $refusal = null;
            try {
                $this->inventory->transfer(
                    $this->pgContext,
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

    // --- lane plumbing -----------------------------------------------------

    private function bootLane(string $tenant): void
    {
        $this->pg = $this->migratedConnection($this->pgConfig());
        $this->pgContext = $this->pgsqlContext($this->pg);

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

        $this->purgeStockTenant($this->pg, $tenant);
    }

    /** Collects every child still running (so none writes after the purge), then purges. */
    private function tearDownLane(string $tenant): void
    {
        foreach ($this->openChildren as $handle) {
            $this->collectRaceChild($handle);
        }
        $this->openChildren = [];
        $this->purgeStockTenant($this->pg, $tenant);
    }

    /**
     * @param array<string,mixed> $args
     * @return array{0: resource, 1: array<int,resource>}
     */
    private function launch(string $action, array $args): array
    {
        $handle = $this->launchRaceChild(self::FIXTURE, $this->pgConfig(), $action, $args);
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

    // --- fixtures and reads -------------------------------------------------

    /** A tracked variant created through StockRepository, its stock at the default. */
    private function seedTracked(string $tenant, string $variant, int $quantity): void
    {
        $this->stock->ensureRow($this->pgContext, $tenant, $variant, true);
        $this->stock->increment($this->pgContext, $tenant, $variant, $quantity);
    }

    /**
     * Legacy (pre-levels) stock: the only way to recreate a tracked total
     * with no level rows is to delete them directly.
     */
    private function seedLegacyStock(string $tenant, string $variant, int $quantity): void
    {
        $this->seedTracked($tenant, $variant, $quantity);
        $this->pg->table('commerce_stock_levels')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', $variant)
            ->delete();
    }

    private function main(string $tenant): string
    {
        return $this->resolver->defaultFor($this->pgContext, $tenant);
    }

    private function createLocation(string $code): string
    {
        return (string) $this->locationService->create($this->pgContext, ['name' => $code, 'code' => $code])['uuid'];
    }

    private function total(string $tenant, string $variant): int
    {
        return $this->stock->quantity($this->pgContext, $tenant, $variant);
    }

    private function levelAt(string $tenant, string $variant, string $location): int
    {
        return $this->stock->quantity($this->pgContext, $tenant, $variant, $location);
    }

    /** @return array<string,int> location_uuid => quantity, straight from the table */
    private function levelsOf(string $tenant, string $variant): array
    {
        $rows = $this->pg->table('commerce_stock_levels')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', $variant)
            ->get();

        $levels = [];
        foreach ($rows as $row) {
            $levels[(string) $row['location_uuid']] = (int) $row['quantity'];
        }

        return $levels;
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
        return $this->pg->table('commerce_stock_levels')
            ->where('tenant_uuid', '=', $tenant)
            ->where('variant_uuid', '=', $variant)
            ->where('location_uuid', '=', $location)
            ->count();
    }

    private function movementCount(string $tenant, string $transferUuid): int
    {
        return $this->pg->table('commerce_stock_movements')
            ->where('tenant_uuid', '=', $tenant)
            ->where('reference_uuid', '=', $transferUuid)
            ->count();
    }

    private function transferRowCount(string $tenant): int
    {
        return $this->pg->table('commerce_stock_transfers')->where('tenant_uuid', '=', $tenant)->count();
    }

    private function movementRowCount(string $tenant): int
    {
        return $this->pg->table('commerce_stock_movements')->where('tenant_uuid', '=', $tenant)->count();
    }

    /** The A9 invariant, whichever side won: an archived location holds no stock. */
    private function assertNoStockOnArchived(string $tenant, string $location): void
    {
        if ($this->locationStatus($tenant, $location) !== 'archived') {
            return;
        }
        $row = $this->pg->table('commerce_stock_levels')->executeRawFirst(
            'SELECT COALESCE(SUM(quantity), 0) AS held FROM commerce_stock_levels WHERE tenant_uuid = ? AND location_uuid = ?',
            [$tenant, $location]
        );
        self::assertSame(0, (int) ($row['held'] ?? 0), 'stock landed on an archived location');
    }

    private function locationStatus(string $tenant, string $location): string
    {
        $row = $this->pg->table('commerce_stock_locations')
            ->where('tenant_uuid', '=', $tenant)
            ->where('uuid', '=', $location)
            ->first();

        return (string) ($row['status'] ?? '');
    }

    private function locationRowCount(string $tenant): int
    {
        return $this->pg->table('commerce_stock_locations')->where('tenant_uuid', '=', $tenant)->count();
    }

    private function defaultRowCount(string $tenant): int
    {
        $row = $this->pg->table('commerce_stock_locations')->executeRawFirst(
            'SELECT COUNT(*) AS n FROM commerce_stock_locations WHERE tenant_uuid = ? AND default_marker IS NOT NULL',
            [$tenant]
        );

        return (int) ($row['n'] ?? 0);
    }

    /** Other sessions of this database currently blocked on a heavyweight lock. */
    private function backendsWaitingOnLocks(): int
    {
        $row = $this->pg->table('commerce_stock_levels')->executeRawFirst(
            "SELECT COUNT(*) AS n FROM pg_stat_activity WHERE datname = current_database() "
                . "AND wait_event_type = 'Lock' AND pid <> pg_backend_pid()"
        );

        return (int) ($row['n'] ?? 0);
    }

    private function deadlockCount(): int
    {
        $this->pg->getPDO()->query('SELECT pg_stat_clear_snapshot()');
        $row = $this->pg->table('commerce_stock_levels')->executeRawFirst(
            'SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()'
        );

        return (int) ($row['deadlocks'] ?? 0);
    }

    /**
     * Deadlocks PostgreSQL recorded for this database since `$before`. The
     * detecting backend flushes its statistics when it exits, which can trail
     * the child process by a moment, so this polls briefly for the first
     * increment before reading the final count.
     */
    private function deadlocksSince(int $before): int
    {
        $deadline = microtime(true) + 5.0;
        while ($this->deadlockCount() === $before && microtime(true) < $deadline) {
            usleep(100_000);
        }

        return $this->deadlockCount() - $before;
    }
}
