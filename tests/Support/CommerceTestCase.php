<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Extensions\Commerce\CommerceServiceProvider;
use Glueful\Extensions\Commerce\Http\Middleware\CostAccessMiddleware;
use Glueful\Extensions\Commerce\Support\AllowAllCostAccess;
use Glueful\Routing\RouteSwitches;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

abstract class CommerceTestCase extends TestCase
{
    protected ApplicationContext $context;
    protected Connection $connection;

    /** @var array<string,mixed> extra container bindings a test may inject */
    protected array $bindings = [];

    /** @var list<class-string> migration classes to run */
    protected const MIGRATIONS = [
        \Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceCatalogTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceInventoryTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceCartTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceOrderTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\PrecreateDiscountRedemptionsOnMysql::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceDiscountTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceRefundTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceCatalogBreadthTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceCustomerDeliveryTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateCommerceShippingTaxTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateMarketplaceSellerTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateSellerOrderTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateMarketplaceLedgerTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreatePayoutTable::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateSellerPayoutAccountsTable::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateSellerReservesTable::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateChargebacksTable::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateSellerLifecycleEventsTable::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateSellerApiKeysTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateSellerWebhookTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateWishlistTables::class,
        \Glueful\Extensions\Commerce\Database\Migrations\EnforceStockQuantityTrackedNotNull::class,
        \Glueful\Extensions\Commerce\Database\Migrations\AddWalkInOrderFieldsAndDraftAttemptLedger::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreatePaymentLinksTable::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateStockLocations::class,
        \Glueful\Extensions\Commerce\Database\Migrations\AddCostBarcodeAndMovementDetail::class,
        \Glueful\Extensions\Commerce\Database\Migrations\AddOrderPricesIncludeTax::class,
        \Glueful\Extensions\Commerce\Database\Migrations\AddManualDraftDiscounts::class,
        \Glueful\Extensions\Commerce\Database\Migrations\AddOrderLineNetAmounts::class,
        \Glueful\Extensions\Commerce\Database\Migrations\AddRefundLineRestock::class,
        \Glueful\Extensions\Commerce\Database\Migrations\CreateDraftOperationsTable::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = new Connection([
            'engine' => 'sqlite',
            'sqlite' => ['primary' => $this->sqlitePath()],
            'pooling' => ['enabled' => false],
        ]);

        $schema = $this->connection->getSchemaBuilder();
        foreach (static::MIGRATIONS as $migration) {
            (new $migration())->up($schema);
        }

        $connection = $this->connection;
        $bindings = &$this->bindings;
        // Route switches as an application boot declares them (framework + Commerce's own),
        // built fresh on every lookup so a routes.php `require` sees the config the test set.
        $routeSwitches = function (): RouteSwitches {
            $switches = RouteSwitches::forContext($this->context);
            foreach (CommerceServiceProvider::ROUTE_SWITCHES as $key => $default) {
                $switches->declare($key, $default);
            }

            return $switches;
        };

        $container = new class ($connection, $bindings, $routeSwitches) implements ContainerInterface {
            /** @param array<string,mixed> $bindings */
            public function __construct(
                private Connection $connection,
                private array &$bindings,
                private \Closure $routeSwitches,
            ) {
            }

            public function get(string $id): mixed
            {
                if ($id === 'database' || $id === Connection::class) {
                    return $this->connection;
                }

                if (array_key_exists($id, $this->bindings)) {
                    return $this->bindings[$id];
                }

                if ($id === RouteSwitches::class) {
                    return ($this->routeSwitches)();
                }

                throw new \RuntimeException("Unknown service: {$id}");
            }

            public function has(string $id): bool
            {
                return $id === 'database'
                    || $id === Connection::class
                    || $id === RouteSwitches::class
                    || array_key_exists($id, $this->bindings);
            }
        };

        $this->context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
        $this->context->setContainer($container);
        $this->context->mergeConfigDefaults('commerce', require __DIR__ . '/../../config/commerce.php');

        // Every admin catalog/marketplace-admin route carries Commerce's cost-access middleware;
        // the engine default (allow all) keeps native behaviour. A test may rebind it.
        $this->bind(CostAccessMiddleware::ALIAS, new CostAccessMiddleware($this->context, new AllowAllCostAccess()));
    }

    protected function tearDown(): void
    {
        // Process-wide statement hooks (LocationStatements, HookedStatement, interceptors)
        // must never leak into the next test.
        QueryExecutor::clearQueryInterceptors();
        HookedStatement::reset();
        parent::tearDown();
    }

    /**
     * SQLite target for the per-test connection. `:memory:` (the default) is
     * private per-connection -- fine for every ordinary test, useless for a
     * test that needs a SECOND, independent {@see Connection} to observe the
     * SAME data (e.g. a transaction-visibility proof). Override to return a
     * real file path in that case.
     */
    protected function sqlitePath(): string
    {
        return ':memory:';
    }

    protected function appContext(): ApplicationContext
    {
        return $this->context;
    }

    protected function connection(): Connection
    {
        return $this->connection;
    }

    protected function bind(string $id, mixed $service): void
    {
        $this->bindings[$id] = $service;
    }

    protected function contextContainer(): ContainerInterface
    {
        return $this->context->getContainer();
    }
}
