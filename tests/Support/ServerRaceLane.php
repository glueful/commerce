<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;

/**
 * The real-server race lane (PostgreSQL or MySQL, see {@see ServerLane}),
 * first copied from DraftFinalizationTest's pgsql block so the
 * stock-location race tests could share it without refactoring that test.
 *
 * Use it only from a {@see CommerceTestCase}: it migrates with
 * `CommerceTestCase::MIGRATIONS` (the full live list, migration 024
 * included). Every connection, the parent's and each child's (the children
 * receive this same config as argv), has the framework's transaction retry
 * enabled, so a deadlock victim is replayed by its OUTERMOST
 * `Connection::transaction()` (stock locations spec §7.0, §7.6).
 *
 * The lane runs against a shared database: every fixture lives under its
 * own tenant and {@see ServerLane::purgeStockTenant()} is scoped to it.
 * Connections come from {@see ServerLane::migratedConnection()}.
 */
trait ServerRaceLane
{
    /** How long {@see self::collectRaceChild()} waits for a child before killing it. */
    private const RACE_CHILD_TIMEOUT_S = 30.0;

    /**
     * The lane's config with the framework default attempts and no backoff
     * (same as StockWriteScopeTest). Skips the test when no server lane is set.
     *
     * @return array<string,mixed>
     */
    private function laneConfig(): array
    {
        return ServerLane::config();
    }

    private function laneContext(Connection $connection): ApplicationContext
    {
        return ServerLane::context($connection);
    }

    /** {@see ServerLane::purgeStockTenant()} */
    private function purgeStockTenant(Connection $connection, string $tenant): void
    {
        ServerLane::purgeStockTenant($connection, $tenant);
    }

    /**
     * @param array<string,mixed> $config
     * @param array<string,mixed> $args
     * @return array{0: resource, 1: array<int,resource>}
     */
    private function launchRaceChild(string $fixture, array $config, string $action, array $args): array
    {
        $process = proc_open(
            [
                PHP_BINARY,
                $fixture,
                json_encode($config, JSON_THROW_ON_ERROR),
                $action,
                json_encode($args, JSON_THROW_ON_ERROR),
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * Waits for a race child and returns its decoded stdout JSON. Fails the
     * test, never hangs it: a child still running after `$timeoutS` is killed
     * (SIGKILL) and the test fails saying so; stdout that is not a JSON object
     * fails the test showing the raw stdout and stderr.
     *
     * @param array{0: resource, 1: array<int,resource>} $handle
     * @return array<string,mixed>
     */
    private function collectRaceChild(array $handle, float $timeoutS = self::RACE_CHILD_TIMEOUT_S): array
    {
        [$process, $pipes] = $handle;
        $output = [1 => '', 2 => ''];
        $deadline = microtime(true) + $timeoutS;
        $timedOut = false;
        foreach ([1, 2] as $fd) {
            stream_set_blocking($pipes[$fd], false);
        }

        while (true) {
            $open = array_values(array_filter([$pipes[1], $pipes[2]], static fn ($pipe): bool => !feof($pipe)));
            if ($open === []) {
                break;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $timedOut = true;
                break;
            }
            $write = null;
            $except = null;
            if (stream_select($open, $write, $except, 0, (int) min(200_000, $remaining * 1_000_000)) === false) {
                break;
            }
            foreach ($open as $pipe) {
                $output[$pipe === $pipes[1] ? 1 : 2] .= (string) fread($pipe, 65536);
            }
        }

        if ($timedOut) {
            proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        [$stdout, $stderr] = [$output[1], $output[2]];

        if ($timedOut) {
            self::fail(sprintf(
                "race child still running after %.1fs; killed.\nstdout so far: %s\nstderr so far: %s",
                $timeoutS,
                $stdout === '' ? '(none)' : $stdout,
                $stderr === '' ? '(none)' : $stderr
            ));
        }

        $result = json_decode(trim($stdout), true);
        if (!is_array($result)) {
            self::fail(sprintf(
                "race child produced no parseable JSON result.\nraw stdout: %s\nstderr: %s",
                var_export($stdout, true),
                $stderr === '' ? '(none)' : $stderr
            ));
        }

        return $result;
    }
}
