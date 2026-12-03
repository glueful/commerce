<?php

/**
 * Standalone subprocess for SellerVariantReassignmentRaceTest: runs one seller variant patch
 * (`CatalogService::updateSellerVariant()`) in its own OS process, connection and session, so it
 * genuinely contends with the parent's open transaction on the product row.
 *
 * argv: 1=the lane's Connection config JSON, 2=action (`patch`), 3=args JSON with `tenant`,
 * `seller`, `variant`, `changes`, and `signal` (the progress file; see ServerRaceLane).
 *
 * The child writes `{"session": <id>, "phase": "connected"}` to the signal file before it starts.
 *
 * stdout: {"ok":true} or {"ok":false,"exceptionClass":"...","message":"..."}.
 */

declare(strict_types=1);

require __DIR__ . '/../../../../vendor/autoload.php';

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductChildrenRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Psr\Container\ContainerInterface;

[, $configJson, , $argsJson] = $argv;
/** @var array<string,mixed> $config */
$config = json_decode($configJson, true, 512, JSON_THROW_ON_ERROR);
/** @var array<string,mixed> $args */
$args = json_decode($argsJson, true, 512, JSON_THROW_ON_ERROR);

$connection = new Connection($config);
$session = (int) $connection->getPDO()->query(
    $connection->getDriverName() === 'pgsql' ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()'
)->fetchColumn();
$signalPath = (string) $args['signal'];
file_put_contents($signalPath . '.tmp', json_encode(['session' => $session, 'phase' => 'connected', 'step' => 0]));
rename($signalPath . '.tmp', $signalPath);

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

$tenants = new class ((string) $args['tenant']) implements CurrentTenantResolver {
    public function __construct(private string $tenant)
    {
    }

    public function tenantUuid(ApplicationContext $context): string
    {
        return $this->tenant;
    }
};

$catalog = new CatalogService(
    new ProductRepository(),
    new VariantRepository(),
    $tenants,
    new StockRepository(),
    new ProductChildrenRepository(),
    new ShippingClassRepository()
);

try {
    $catalog->updateSellerVariant($context, (string) $args['seller'], (string) $args['variant'], $args['changes']);
    echo json_encode(['ok' => true]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'exceptionClass' => $e::class, 'message' => $e->getMessage()]);
}
