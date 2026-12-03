<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Inventory;

use Glueful\Auth\UserIdentity;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\CommerceServiceProvider;
use Glueful\Extensions\Commerce\Console\StockAdjustCommand;
use Glueful\Extensions\Commerce\Http\Admin\AdminStockController;
use Glueful\Extensions\Commerce\Inventory\InventoryService;
use Glueful\Extensions\Commerce\Inventory\StockReasonConfigurationException;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Marketplace\SellerRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookDeliveryRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookEndpointRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookEventRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookOutboxPublisher;
use Glueful\Extensions\Commerce\Marketplace\SellerWebhookPayloadProjector;
use Glueful\Extensions\Commerce\Tests\Support\CommerceRouterTestCase;
use Glueful\Http\Response;
use Glueful\Routing\Middleware\RequireScopeMiddleware;
use Glueful\Routing\RouteMiddleware;
use Glueful\Routing\Router;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cost/barcode/write-off plan, Task 8 (design spec §5.4, owner-approved): in production
 * an invalid `commerce.stock.adjustment_reasons` only logs at boot, so every manual
 * adjustment fails closed instead. The admin endpoint, the seller endpoint and the
 * CLI each refuse a valid-looking `adjustment` with the configuration error naming the
 * key, and write nothing: no movement, unchanged total and location level, no
 * `stock.adjusted` outbox row. Fixing the config lets the same adjustments succeed.
 */
final class AdjustmentConfigFailClosedTest extends CommerceRouterTestCase
{
    private const OWNER = 'ownerUserFc01';
    private const BAD_KEY = 'commerce.stock.adjustment_reasons.sample';

    private string $logFile = '';
    private string|false $previousLog = false;

    /** @var array<string,mixed> */
    private array $seller = [];
    private string $variant = '';

    /** @var list<array{location_uuid: string, quantity: int}> */
    private array $levelsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'commerce-failclosed-log');
        $this->previousLog = ini_get('error_log');
        ini_set('error_log', $this->logFile);

        $_ENV['APP_ENV'] = 'production';
        $this->enableMarketplace();
        $this->activateWorkspace();
        $this->context->mergeConfigDefaults('commerce', [
            'stock' => ['adjustment_reasons' => ['sample' => ['direction' => 'either', 'write_off' => true]]],
        ]);

        // Boot completes in production; the invalid config is only logged.
        (new CommerceServiceProvider($this->contextContainer()))->boot($this->context);
        self::assertStringContainsString(self::BAD_KEY, (string) file_get_contents($this->logFile));

        $this->seller = $this->seedSeller('fail-closed', self::OWNER);
        $this->variant = (string) $this->seedProduct((string) $this->seller['uuid'], 'fail-closed-p')
            ['variants'][0]['uuid'];
        (new StockRepository())->increment($this->context, $this->tenant, $this->variant, 10);
        $this->connection->table('commerce_seller_webhook_endpoints')->insert([
            'uuid' => 'epFailClose01',
            'tenant_uuid' => $this->tenant,
            'seller_uuid' => (string) $this->seller['uuid'],
            'url' => 'https://example.test/hook',
            'subscribed_events' => json_encode(['stock.adjusted'], JSON_THROW_ON_ERROR),
            'status' => 'active',
            'revision' => 0,
            'consecutive_failures' => 0,
            'created_by' => 'creatorFc0001',
        ]);
        $this->bind(InventoryService::class, $this->buildInventoryService());
        $this->levelsBefore = $this->stock()->levels($this->context, $this->tenant, $this->variant);
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_ENV']);
        ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
        parent::tearDown();
    }

    public function testAdminEndpointFailsClosed(): void
    {
        $this->assertRefusedWithoutWrites(function (): void {
            $this->freshRouter()->dispatch($this->adminRequest());
        });
        self::assertSame(500, $this->dispatch($this->freshRouter(), $this->adminRequest())->getStatusCode());
        $this->assertNothingWritten();

        $this->fixConfig();
        $response = $this->dispatch($this->freshRouter(), $this->adminRequest());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertAdjustedOnce();
    }

    public function testSellerEndpointFailsClosed(): void
    {
        $this->assertRefusedWithoutWrites(function (): void {
            $this->freshRouter()->dispatch($this->sellerRequest());
        });
        self::assertSame(500, $this->dispatch($this->freshRouter(), $this->sellerRequest())->getStatusCode());
        $this->assertNothingWritten();

        $this->fixConfig();
        $response = $this->dispatch($this->freshRouter(), $this->sellerRequest());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertAdjustedOnce();
    }

    public function testCliFailsClosed(): void
    {
        $tester = new CommandTester($this->command());
        $exit = $tester->execute(['variant-uuid' => $this->variant, 'delta' => '-2', '--reason' => 'adjustment']);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString(self::BAD_KEY, (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $this->assertNothingWritten();

        $this->fixConfig();
        $tester = new CommandTester($this->command());
        $exit = $tester->execute(['variant-uuid' => $this->variant, 'delta' => '-2', '--reason' => 'adjustment']);
        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertAdjustedOnce();
    }

    protected function buildInventoryService(): InventoryService
    {
        return new InventoryService(
            new StockRepository(),
            $this->fixedTenant(),
            new VariantRepository(),
            new ProductRepository(),
            new SellerRepository(),
            new SellerWebhookOutboxPublisher(
                new MarketplaceMode(),
                new SellerRepository(),
                new SellerWebhookEndpointRepository(),
                new SellerWebhookEventRepository(),
                new SellerWebhookDeliveryRepository(),
                new SellerWebhookPayloadProjector()
            )
        );
    }

    protected function freshRouter(): Router
    {
        $this->bind('auth', $this->scopedAuthMiddleware());
        $this->bind('require_scope', new RequireScopeMiddleware());
        $this->bind(AdminStockController::class, new AdminStockController(
            $this->context,
            $this->buildInventoryService(),
            null,
            null,
            $this->fixedTenant()
        ));

        return parent::freshRouter();
    }

    private function assertRefusedWithoutWrites(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('The adjustment must be refused while the config is invalid.');
        } catch (StockReasonConfigurationException $e) {
            self::assertStringContainsString(self::BAD_KEY, $e->getMessage());
        }
        $this->assertNothingWritten();
    }

    private function assertNothingWritten(): void
    {
        self::assertSame(0, $this->movementCount(), 'no movement row');
        self::assertSame(10, $this->stock()->quantity($this->context, $this->tenant, $this->variant));
        self::assertSame(
            $this->levelsBefore,
            $this->stock()->levels($this->context, $this->tenant, $this->variant),
            'the location levels are unchanged'
        );
        self::assertSame(0, $this->outboxCount(), 'no stock.adjusted outbox row');
    }

    private function assertAdjustedOnce(): void
    {
        self::assertSame(1, $this->movementCount());
        self::assertSame(8, $this->stock()->quantity($this->context, $this->tenant, $this->variant));
        self::assertSame(8, $this->locationQuantity());
        self::assertSame(1, $this->outboxCount());
    }

    /** A corrected definition: the write-off reason now decreases only. */
    private function fixConfig(): void
    {
        $this->context->mergeConfigDefaults('commerce', [
            'stock' => ['adjustment_reasons' => ['sample' => ['direction' => 'decrease', 'write_off' => true]]],
        ]);
        $this->bind(InventoryService::class, $this->buildInventoryService());
    }

    private function adminRequest(): Request
    {
        $request = $this->jsonRequest("/commerce/admin/stock/{$this->variant}/adjust");
        $request->headers->set('X-Test-Scopes', 'commerce:write,commerce:read');

        return $request;
    }

    private function sellerRequest(): Request
    {
        return $this->jsonRequest("/commerce/seller/{$this->seller['uuid']}/variants/{$this->variant}/stock/adjust");
    }

    private function jsonRequest(string $uri): Request
    {
        $body = json_encode(['delta' => -2, 'reason' => 'adjustment'], JSON_THROW_ON_ERROR);
        $request = Request::create($uri, 'POST', [], [], [], [], $body);
        $request->headers->set('Content-Type', 'application/json');
        $request->headers->set('X-Test-User', self::OWNER);

        return $request;
    }

    private function scopedAuthMiddleware(): RouteMiddleware
    {
        return new class implements RouteMiddleware {
            public function handle(Request $request, callable $next, mixed ...$params): mixed
            {
                $userUuid = $request->headers->get('X-Test-User');
                if ($userUuid === null || $userUuid === '') {
                    return Response::unauthorized('Authentication required');
                }

                $request->attributes->set('user', ['uuid' => $userUuid]);
                $request->attributes->set('auth.user', new UserIdentity($userUuid));

                $scopes = $request->headers->get('X-Test-Scopes');
                if ($scopes !== null && trim($scopes) !== '') {
                    $request->attributes->set('api_key_scopes', array_map('trim', explode(',', $scopes)));
                }

                return $next($request);
            }
        };
    }

    private function command(): StockAdjustCommand
    {
        return new StockAdjustCommand($this->context->getContainer(), $this->context);
    }

    private function stock(): StockRepository
    {
        return new StockRepository();
    }

    private function locationQuantity(): int
    {
        $levels = $this->stock()->levels($this->context, $this->tenant, $this->variant);

        return array_sum(array_column($levels, 'quantity'));
    }

    private function movementCount(): int
    {
        return $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', $this->variant)
            ->count();
    }

    private function outboxCount(): int
    {
        return $this->connection->table('commerce_seller_webhook_events')
            ->where('event_type', '=', 'stock.adjusted')
            ->count();
    }
}
