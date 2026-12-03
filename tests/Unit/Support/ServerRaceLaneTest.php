<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Support;

use Glueful\Extensions\Commerce\Tests\Support\ServerRaceLane;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * C8: the race harness fails a test instead of hanging it or hiding why. No
 * database is involved, so this runs on every lane.
 */
final class ServerRaceLaneTest extends TestCase
{
    use ServerRaceLane;

    private const PROBE = __DIR__ . '/fixtures/race_lane_probe_child.php';

    public function testAChildThatOverrunsItsTimeoutIsKilledAndFailsTheTest(): void
    {
        $handle = $this->launchRaceChild(self::PROBE, [], 'sleep', ['ms' => 20_000]);
        $start = microtime(true);

        try {
            $this->collectRaceChild($handle, 0.5);
            self::fail('Expected the overrunning child to fail the test.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('race child still running after 0.5s; killed.', $e->getMessage());
        }

        self::assertLessThan(5.0, microtime(true) - $start, 'collect returned at the timeout, not at the child\'s end');
    }

    public function testUnparseableStdoutFailsShowingTheRawOutput(): void
    {
        $handle = $this->launchRaceChild(self::PROBE, [], 'garbage', []);

        try {
            $this->collectRaceChild($handle);
            self::fail('Expected unparseable output to fail the test.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('race child produced no parseable JSON result.', $e->getMessage());
            self::assertStringContainsString("raw stdout: 'PHP Fatal error: not a JSON result'", $e->getMessage());
            self::assertStringContainsString('stderr: probe stderr line', $e->getMessage());
        }
    }

    public function testAwaitingASignalReturnsTheChildsReport(): void
    {
        $handle = $this->launchRaceChild(self::PROBE, [], 'signal', ['ms' => 300]);

        $report = $this->awaitRaceChildSignal($handle, static fn (array $r): bool => $r['phase'] === 'held');

        self::assertSame(['session' => 7, 'phase' => 'held', 'step' => 0], $report);
        self::assertSame(['ok' => true], $this->collectRaceChild($handle));
    }

    public function testAChildThatExitsWithoutTheAwaitedSignalFailsTheTest(): void
    {
        $handle = $this->launchRaceChild(self::PROBE, [], 'result', ['value' => 'done']);

        try {
            $this->awaitRaceChildSignal($handle, static fn (array $r): bool => true);
            self::fail('Expected a child that never signals to fail the test.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('race child exited before reaching the awaited state.', $e->getMessage());
            self::assertStringContainsString('"echo":"done"', $e->getMessage());
        }
    }

    public function testAChildThatNeverReachesTheAwaitedStateFailsAtTheTimeout(): void
    {
        $handle = $this->launchRaceChild(self::PROBE, [], 'signal', ['ms' => 3000]);

        try {
            $this->awaitRaceChildSignal($handle, static fn (array $r): bool => $r['phase'] === 'step', 0.5);
            self::fail('Expected the wait to time out.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('did not reach the awaited state within 0.5s', $e->getMessage());
        } finally {
            $this->collectRaceChild($handle);
        }
    }

    public function testAChildThatFinishesInTimeReturnsItsResult(): void
    {
        $handle = $this->launchRaceChild(self::PROBE, [], 'result', ['value' => str_repeat('x', 200_000)]);

        self::assertSame(['ok' => true, 'echo' => str_repeat('x', 200_000)], $this->collectRaceChild($handle));
    }
}
