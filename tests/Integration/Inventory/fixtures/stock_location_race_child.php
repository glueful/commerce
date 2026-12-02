<?php

/**
 * Standalone subprocess for StockLocationRaceTest's real-server race lane
 * (stock locations Task 10, spec §11): runs one stock-location write in a
 * genuinely separate OS process, database connection and session. The hold_*
 * actions and change_default keep their transaction OPEN for `args.sleepMs`
 * after the write, so the parent's concurrent write really contends with the
 * uncommitted rows and locks instead of merely running afterwards.
 *
 * Same argv contract and stdout JSON shape as
 * `Orders/fixtures/draft_finalization_race_child.php`.
 *
 * argv: 1=the lane's Connection config JSON (pgsql or mysql, with the framework
 * `retry` config; see tests/Support/ServerLane.php), 2=action, 3=args JSON
 *
 * Every args object carries `tenant`. Holding actions (begin, do the action,
 * sleep `args.sleepMs` milliseconds, commit) run inside
 * `Connection::transaction()`, the outermost frame that owns retry:
 *  - hold_decrement: StockRepository::decrement(variant, quantity, location).
 *    result: {"decremented": bool}
 *  - hold_transfer: InventoryService::transfer(from, to, lines, key, reference).
 *    result: {"transferUuid": "...", "replayed": bool}
 *  - hold_increment: StockRepository::increment(variant, quantity, location|null).
 *  - hold_adopt: hold_increment at the default location (location forced null);
 *    on an un-levelled variant this is the lazy adoption (spec §7.3).
 *  - hold_default: StockLocationResolver::defaultFor(). result: {"defaultUuid": "..."}
 *  - hold_insert_default: inserts a default location row (default_marker 1)
 *    with code `args.code`, as another creator of the tenant's default would.
 *    result: {"defaultUuid": "..."}
 *  - change_default: StockLocationService::makeDefault(location).
 *  - hold_archive: StockLocationService::archive(location), run STANDALONE (it
 *    refuses an open transaction) and held from inside its own transaction
 *    (see $archiveHold below). result: {"status": "..."}
 *  - hold_steps: runs `args.steps` in order inside ONE transaction, then holds.
 *    Each step is {op, ...}: `increment` / `decrement` (variant, quantity,
 *    location|null), `lock_stock` (variant: `SELECT ... FOR UPDATE` on its
 *    commerce_stock row, as any earlier writer of that row would hold it),
 *    `sleep` (ms). result: {"stepsAt": [microtime after each step], "results": [...]}
 *
 * Non-holding action:
 *  - transfer: InventoryService::transfer() called STANDALONE, so its own
 *    `db()->transaction()` is the outermost frame and a deadlock replays the
 *    whole transfer (spec §7.0, §7.6). Waits `args.startDelayMs` first.
 *    result: {"transferUuid": "...", "replayed": bool}
 *
 * Every action waits `args.startDelayMs` (default 0) before it starts.
 *
 * Signal file (C11, C15): when `args.signal` is a path, the child writes its
 * progress there as JSON (atomically, by rename), so the parent can wait for
 * a state instead of sleeping a fixed head start:
 * `{"session": <id>, "phase": "connected"|"step"|"held", "step": <n>}`.
 * `session` is the child's database session (`pg_backend_pid()` /
 * `CONNECTION_ID()`), for the parent's lock-wait probe; `connected` is written
 * before anything else, `step` after each hold_steps step (`step` = steps
 * done), `held` once the work is done and the transaction is held open.
 *
 * Every action reports `attempts` (how many times the outermost frame ran the
 * work; > 1 means a retryable failure was replayed) and `retries` (the failure
 * message behind each replay, e.g. a deadlock's SQLSTATE 40P01 / MySQL 1213),
 * both from ONE explicit hook: the framework TransactionManager's own
 * "retrying" log entry, written once per replay by whichever frame is
 * outermost (the child's, or a standalone service call's own). Nothing is
 * counted from the queries the code under test happens to make, and nothing
 * is read from server-wide statistics.
 * Also microtime(true) timestamps on the shared host clock: `startedAt`
 * (before the work), `heldAt` (work done, transaction still open),
 * `releasedAt` (just before the commit) and `committedAt`.
 *
 * stdout: {"ok":true, ...result, attempts, retries, timestamps} or
 * {"ok":false,"exceptionClass":"...","message":"...", attempts, retries}.
 */

declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Inventory\StockTransferRepository;
use Glueful\Extensions\Commerce\Tests\Support\TransactionLogSpy;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Psr\Container\ContainerInterface;

[, $configJson, $action, $argsJson] = $argv;
/** @var array<string,mixed> $config */
$config = json_decode($configJson, true, 512, JSON_THROW_ON_ERROR);
/** @var array<string,mixed> $args */
$args = json_decode($argsJson, true, 512, JSON_THROW_ON_ERROR);

$connection = new Connection($config);
$replays = TransactionLogSpy::attach($connection);
$session = (int) $connection->getPDO()->query(
    $connection->getDriverName() === 'pgsql' ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()'
)->fetchColumn();
$signalPath = isset($args['signal']) ? (string) $args['signal'] : null;
$signal = static function (string $phase, int $step = 0) use ($signalPath, $session): void {
    if ($signalPath === null) {
        return;
    }
    $tmp = $signalPath . '.tmp';
    file_put_contents($tmp, json_encode(['session' => $session, 'phase' => $phase, 'step' => $step]));
    rename($tmp, $signalPath);
};
$signal('connected');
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
$context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
$context->setContainer($container);
$context->mergeConfigDefaults('commerce', require __DIR__ . '/../../../../config/commerce.php');

$tenant = (string) $args['tenant'];
$tenants = new class ($tenant) implements CurrentTenantResolver {
    public function __construct(private string $tenant)
    {
    }

    public function tenantUuid(ApplicationContext $context): string
    {
        return $this->tenant;
    }
};

$locationRepository = new StockLocationRepository();
$resolver = new StockLocationResolver($locationRepository);
$stock = new StockRepository(null, $resolver);
$inventory = new InventoryService(
    $stock,
    $tenants,
    locations: $resolver,
    transfers: new StockTransferRepository(),
    locationRepository: $locationRepository,
);
$locations = new StockLocationService($locationRepository, $resolver, $tenants);

$nullableLocation = static fn (mixed $value): ?string => $value === null ? null : (string) $value;

$transfer = static fn (): array => $inventory->transfer(
    $context,
    (string) $args['from'],
    (string) $args['to'],
    $args['lines'],
    (string) $args['key'],
    isset($args['reference']) ? (string) $args['reference'] : null
);

$work = match ($action) {
    'hold_decrement' => static fn (): array => [
        'decremented' => $stock->decrement(
            $context,
            $tenant,
            (string) $args['variant'],
            (int) $args['quantity'],
            $nullableLocation($args['location'] ?? null)
        ),
    ],
    'hold_transfer' => static function () use ($transfer): array {
        $result = $transfer();

        return ['transferUuid' => (string) $result['transfer']['uuid'], 'replayed' => $result['replayed']];
    },
    'hold_increment', 'hold_adopt' => static function () use (
        $stock,
        $context,
        $tenant,
        $args,
        $action,
        $nullableLocation
    ): array {
        $stock->increment(
            $context,
            $tenant,
            (string) $args['variant'],
            (int) $args['quantity'],
            $action === 'hold_adopt' ? null : $nullableLocation($args['location'] ?? null)
        );

        return [];
    },
    'hold_default' => static fn (): array => ['defaultUuid' => $resolver->defaultFor($context, $tenant)],
    'hold_insert_default' => static function () use ($locationRepository, $context, $tenant, $args): array {
        $uuid = substr(md5(uniqid('', true)), 0, 12);
        $locationRepository->insert($context, [
            'uuid' => $uuid,
            'tenant_uuid' => $tenant,
            'name' => (string) $args['code'],
            'code' => (string) $args['code'],
            'kind' => 'store',
            'status' => 'active',
            'default_marker' => 1,
            'revision' => 0,
        ]);

        return ['defaultUuid' => $uuid];
    },
    'change_default' => static fn (): array => [
        'defaultUuid' => (string) $locations->makeDefault($context, (string) $args['location'])['uuid'],
    ],
    'hold_archive' => null,
    'hold_steps' => static function () use (
        $stock,
        $context,
        $tenant,
        $args,
        $connection,
        $nullableLocation,
        $signal
    ): array {
        $stepsAt = [];
        $results = [];
        foreach ($args['steps'] as $step) {
            $results[] = match ($step['op']) {
                'increment' => $stock->increment(
                    $context,
                    $tenant,
                    (string) $step['variant'],
                    (int) $step['quantity'],
                    $nullableLocation($step['location'] ?? null)
                ),
                'decrement' => $stock->decrement(
                    $context,
                    $tenant,
                    (string) $step['variant'],
                    (int) $step['quantity'],
                    $nullableLocation($step['location'] ?? null)
                ),
                'lock_stock' => $connection->table('commerce_stock')->executeRawFirst(
                    'SELECT quantity FROM commerce_stock WHERE tenant_uuid = ? AND variant_uuid = ? FOR UPDATE',
                    [$tenant, (string) $step['variant']]
                ) !== null,
                'sleep' => usleep((int) $step['ms'] * 1000),
                default => throw new \RuntimeException('Unknown step: ' . $step['op']),
            };
            $stepsAt[] = microtime(true);
            $signal('step', count($stepsAt));
        }

        return ['stepsAt' => $stepsAt, 'results' => $results];
    },
    'transfer' => null,
    default => throw new \RuntimeException("Unknown action: {$action}"),
};

/**
 * hold_archive: archive() refuses to run inside an open transaction (A17), so it
 * runs standalone and holds from INSIDE its own transaction: this repository
 * sleeps `sleepMs` right after the archived status is written, before commit.
 */
$archiveHold = new class ((int) ($args['sleepMs'] ?? 0), $signal) extends StockLocationRepository {
    /** @var array<string,float> */
    public array $timings = [];

    public function __construct(private int $sleepMs, private \Closure $signal)
    {
    }

    public function updateGuarded(
        ApplicationContext $context,
        string $tenant,
        string $uuid,
        int $revision,
        array $changes,
    ): bool {
        $claimed = parent::updateGuarded($context, $tenant, $uuid, $revision, $changes);
        if ($claimed && ($changes['status'] ?? null) === 'archived') {
            $this->timings['heldAt'] = microtime(true);
            ($this->signal)('held');
            usleep($this->sleepMs * 1000);
            $this->timings['releasedAt'] = microtime(true);
        }

        return $claimed;
    }
};

$out = [];

try {
    if ($action === 'hold_archive') {
        usleep((int) ($args['startDelayMs'] ?? 0) * 1000);
        $startedAt = microtime(true);
        $archived = (new StockLocationService($archiveHold, $resolver, $tenants))
            ->archive($context, (string) $args['location']);
        $out = [
            'ok' => true,
            'status' => (string) $archived['status'],
            'startedAt' => $startedAt,
            'heldAt' => $archiveHold->timings['heldAt'] ?? null,
            'releasedAt' => $archiveHold->timings['releasedAt'] ?? null,
            'committedAt' => microtime(true),
        ];
    } elseif ($action === 'transfer') {
        usleep((int) ($args['startDelayMs'] ?? 0) * 1000);
        $startedAt = microtime(true);
        $result = $transfer();
        $committedAt = microtime(true);
        $out = [
            'ok' => true,
            'transferUuid' => (string) $result['transfer']['uuid'],
            'replayed' => $result['replayed'],
            'startedAt' => $startedAt,
            'committedAt' => $committedAt,
        ];
    } else {
        usleep((int) ($args['startDelayMs'] ?? 0) * 1000);
        $timings = [];
        $startedAt = microtime(true);
        $result = $connection->transaction(static function () use ($work, $args, $signal, &$timings): array {
            $result = $work();
            $timings['heldAt'] = microtime(true);
            $signal('held');
            usleep((int) $args['sleepMs'] * 1000);
            $timings['releasedAt'] = microtime(true);

            return $result;
        });
        $out = ['ok' => true] + $result + [
            'startedAt' => $startedAt,
            'heldAt' => $timings['heldAt'],
            'releasedAt' => $timings['releasedAt'],
            'committedAt' => microtime(true),
        ];
    }
} catch (\Throwable $e) {
    $out = ['ok' => false, 'exceptionClass' => $e::class, 'message' => $e->getMessage()];
}
$out['retries'] = $replays->retries();
$out['attempts'] = 1 + count($out['retries']);

echo json_encode($out, JSON_THROW_ON_ERROR);
