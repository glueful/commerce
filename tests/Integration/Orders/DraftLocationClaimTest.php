<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Orders;

use Glueful\Auth\UserIdentity;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Catalog\AddonRepository;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Http\Admin\AdminOrderDraftController;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Orders\DraftAttemptRepository;
use Glueful\Extensions\Commerce\Orders\DraftCleanupService;
use Glueful\Extensions\Commerce\Orders\DraftConflictException;
use Glueful\Extensions\Commerce\Orders\DraftFinalizationService;
use Glueful\Extensions\Commerce\Orders\DraftOrderService;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\PurchasableLineResolver;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceRouterTestCase;
use Glueful\Extensions\Commerce\Tests\Support\TransactionLogSpy;
use Glueful\Http\Response;
use Glueful\Routing\Middleware\RequireScopeMiddleware;
use Glueful\Routing\RouteMiddleware;
use Glueful\Routing\Router;
use Symfony\Component\HttpFoundation\Request;

/**
 * Stock locations spec §7.5: admin draft orders choose the location a finalize
 * claims from; no location means the default, resolved at finalize.
 *
 * Every draft request goes over HTTP (C4): dispatched through the REAL router,
 * the REAL `AdminRouteCatalog` mount and `require_scope`, into the controller's
 * own body reading (the draft DTOs are documentation only: the controller reads
 * the presence-sensitive raw body), never by calling the service or the
 * controller method directly.
 */
final class DraftLocationClaimTest extends CommerceRouterTestCase
{
    private const TENANT = '';
    private const KEY = 'finalize-key-0000001';

    private StockRepository $stock;
    private StockLocationResolver $resolver;
    private StockLocationService $locations;

    protected function setUp(): void
    {
        parent::setUp();
        $repository = new StockLocationRepository();
        $this->resolver = new StockLocationResolver($repository);
        $this->locations = new StockLocationService($repository, $this->resolver, new SentinelTenantResolver());
        $this->stock = new StockRepository(null, $this->resolver);
    }

    public function testDraftCreateAcceptsAndProjectsStockLocation(): void
    {
        $wh1 = $this->createLocation('WH1');
        $wh2 = $this->createLocation('WH2');

        $created = $this->json($this->call('POST', '/orders/drafts', ['stock_location_uuid' => $wh1]));
        self::assertSame($wh1, $created['data']['stock_location_uuid']);
        $uuid = (string) $created['data']['uuid'];

        $plain = $this->json($this->call('POST', '/orders/drafts', []));
        self::assertNull($plain['data']['stock_location_uuid']);

        // Omitted = unchanged; a value replaces; explicit null clears.
        $kept = $this->json($this->call('PATCH', '/orders/drafts/' . $uuid, ['customer_name' => 'Ann']));
        self::assertSame($wh1, $kept['data']['stock_location_uuid']);
        $moved = $this->json($this->call('PATCH', '/orders/drafts/' . $uuid, ['stock_location_uuid' => $wh2]));
        self::assertSame($wh2, $moved['data']['stock_location_uuid']);
        $cleared = $this->json($this->call('PATCH', '/orders/drafts/' . $uuid, ['stock_location_uuid' => null]));
        self::assertNull($cleared['data']['stock_location_uuid']);
    }

    public function testDraftRejectsArchivedOrForeignLocation(): void
    {
        $archived = $this->createLocation('OLD');
        $this->locations->archive($this->context, $archived);

        $response = $this->call('POST', '/orders/drafts', ['stock_location_uuid' => $archived]);
        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('stock_location_uuid', $this->json($response)['error']['details']);

        $foreign = 'foreignloc01';
        $this->connection->table('commerce_stock_locations')->insert([
            'uuid' => $foreign,
            'tenant_uuid' => 'othertenant',
            'name' => 'Elsewhere',
            'code' => 'ELS',
            'kind' => 'store',
            'status' => 'active',
            'revision' => 0,
        ]);
        // Ruling R12: an unknown or foreign body reference is a field-level 422, not a 404.
        foreach ([$foreign, 'nosuchlocat1'] as $bad) {
            $response = $this->call('POST', '/orders/drafts', ['stock_location_uuid' => $bad]);
            self::assertSame(422, $response->getStatusCode(), $bad);
            self::assertArrayHasKey('stock_location_uuid', $this->json($response)['error']['details'], $bad);
            self::assertSame(0, $this->connection->table('commerce_orders')->count());
        }

        $wh1 = $this->createLocation('WH1');
        $uuid = $this->draft($wh1);
        foreach ([$archived, $foreign, 'nosuchlocat1'] as $bad) {
            $update = $this->call('PATCH', '/orders/drafts/' . $uuid, ['stock_location_uuid' => $bad]);
            self::assertSame(422, $update->getStatusCode(), $bad);
            self::assertArrayHasKey('stock_location_uuid', $this->json($update)['error']['details'], $bad);
            self::assertSame(
                $wh1,
                $this->orderRow($uuid)['stock_location_uuid'],
                'a refused update leaves the stored location unchanged'
            );
        }
    }

    public function testFinalizeClaimsFromTheDraftLocationAndStampsLines(): void
    {
        $wh1 = $this->createLocation('WH1');
        $variant = $this->seedVariant('SKU-LOC-1');
        $untracked = $this->seedVariant('SKU-LOC-U', tracked: false);
        $this->stock->increment($this->context, self::TENANT, $variant, 5, $wh1);

        $uuid = $this->draft($wh1);
        $this->addLine($uuid, $variant, 2);
        $this->addLine($uuid, $untracked, 1);

        $response = $this->finalize($uuid);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame(3, $this->stock->quantity($this->context, self::TENANT, $variant, $wh1));
        self::assertSame(0, $this->stock->quantity($this->context, self::TENANT, $variant, $this->main()));
        self::assertSame(3, $this->stock->quantity($this->context, self::TENANT, $variant));
        self::assertSame($wh1, $this->orderRow($uuid)['stock_location_uuid']);

        $stamps = [];
        foreach ($this->lines($uuid) as $line) {
            $stamps[(string) $line['variant_uuid']] = $line['stock_location_uuid'];
        }
        self::assertSame([$variant => $wh1, $untracked => null], $stamps);

        $movements = $this->connection->table('commerce_stock_movements')
            ->where('reference_uuid', '=', $uuid)->get();
        self::assertCount(1, $movements);
        self::assertSame($wh1, $movements[0]['location_uuid']);
        self::assertSame(-2, (int) $movements[0]['delta']);
    }

    public function testFinalizeShortAtLocationReportsLocationAvailable(): void
    {
        $wh1 = $this->createLocation('WH1');
        $variant = $this->seedVariant('SKU-LOC-2');
        $this->stock->increment($this->context, self::TENANT, $variant, 10);
        $this->stock->increment($this->context, self::TENANT, $variant, 1, $wh1);

        $uuid = $this->draft($wh1);
        $this->addLine($uuid, $variant, 2);

        $response = $this->finalize($uuid);

        self::assertSame(409, $response->getStatusCode());
        $details = $this->json($response)['error']['details'];
        self::assertSame(DraftConflictException::LINE_CONFLICTS, $details['conflict']);
        self::assertSame(1, $details['lines'][0]['available']);
        self::assertSame(11, $this->stock->quantity($this->context, self::TENANT, $variant));
        self::assertSame(10, $this->stock->quantity($this->context, self::TENANT, $variant, $this->main()));
        self::assertSame(1, $this->stock->quantity($this->context, self::TENANT, $variant, $wh1));
        self::assertSame('draft', (string) $this->orderRow($uuid)['status']);
        self::assertSame(0, $this->connection->table('commerce_stock_movements')
            ->where('reference_uuid', '=', $uuid)->count());
    }

    /**
     * A21: finalize refusals (a line short after an earlier line was claimed, an
     * archived location, a stale revision) are business outcomes: each still answers
     * with its status, nothing is claimed, and the TransactionManager logs nothing at
     * error level.
     */
    public function testFinalizeRefusalsAreNotLoggedAsTransactionFailures(): void
    {
        $wh1 = $this->createLocation('WH1');
        $plenty = $this->seedVariant('SKU-LOG-1');
        $short = $this->seedVariant('SKU-LOG-2');
        $this->stock->increment($this->context, self::TENANT, $plenty, 5, $wh1);
        $this->stock->increment($this->context, self::TENANT, $short, 1, $wh1);
        $uuid = $this->draft($wh1);
        $this->addLine($uuid, $plenty, 2);
        $this->addLine($uuid, $short, 2);
        $log = TransactionLogSpy::attach($this->connection);

        self::assertSame(409, $this->finalize($uuid)->getStatusCode());

        $stale = $this->call(
            'POST',
            '/orders/drafts/' . $uuid . '/finalize',
            ['expected_revision' => 999],
            'finalize-key-stale01'
        );
        self::assertSame(409, $stale->getStatusCode());

        $wh2 = $this->createLocation('WH2');
        $archived = $this->draft($wh2);
        $this->addLine($archived, $plenty, 1);
        $this->locations->archive($this->context, $wh2);
        self::assertSame(422, $this->finalize($archived)->getStatusCode());

        self::assertSame([], $log->errors());
        self::assertSame(5, $this->stock->quantity($this->context, self::TENANT, $plenty, $wh1));
        self::assertSame('draft', (string) $this->orderRow($uuid)['status']);
        self::assertSame(0, $this->connection->table('commerce_stock_movements')
            ->where('reference_uuid', '=', $uuid)->count());
    }

    public function testFinalizeRefusesLocationArchivedAfterDraftCreation(): void
    {
        $wh1 = $this->createLocation('WH1');
        $variant = $this->seedVariant('SKU-LOC-3');
        $this->stock->increment($this->context, self::TENANT, $variant, 5);

        $uuid = $this->draft($wh1);
        $this->addLine($uuid, $variant, 1);
        $this->locations->archive($this->context, $wh1);

        $response = $this->finalize($uuid);

        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('stock_location_uuid', $this->json($response)['error']['details']);
        self::assertSame(5, $this->stock->quantity($this->context, self::TENANT, $variant));
        self::assertSame(5, $this->stock->quantity($this->context, self::TENANT, $variant, $this->main()));
        self::assertSame('draft', (string) $this->orderRow($uuid)['status']);
        self::assertSame(0, $this->connection->table('commerce_stock_movements')
            ->where('reference_uuid', '=', $uuid)->count());
    }

    /**
     * A8: the draft's stored location no longer exists (a purge removed the row).
     * The request never sent a location, so this is a 409 conflict with the
     * draft's state, not a 422 on a field; nothing is claimed.
     */
    public function testFinalizeWithAVanishedDraftLocationIsAConflict(): void
    {
        $wh1 = $this->createLocation('WH1');
        $variant = $this->seedVariant('SKU-LOC-5');
        $this->stock->increment($this->context, self::TENANT, $variant, 5);

        $uuid = $this->draft($wh1);
        $this->addLine($uuid, $variant, 1);
        $this->connection->table('commerce_stock_locations')->where('uuid', '=', $wh1)->delete();

        $response = $this->finalize($uuid);

        self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $body = $this->json($response);
        self::assertSame(
            "The draft's stock location no longer exists; set a new stock location on the draft.",
            $body['message']
        );
        self::assertSame(5, $this->stock->quantity($this->context, self::TENANT, $variant));
        self::assertSame('draft', (string) $this->orderRow($uuid)['status']);
        self::assertSame(0, $this->connection->table('commerce_stock_movements')
            ->where('reference_uuid', '=', $uuid)->count());
    }

    /** A19: finalize reads the draft's stored location row once (existence and status together). */
    public function testFinalizeReadsTheStoredLocationOnce(): void
    {
        $wh1 = $this->createLocation('WH1');
        $variant = $this->seedVariant('SKU-LOC-6');
        $this->stock->increment($this->context, self::TENANT, $variant, 5, $wh1);
        $uuid = $this->draft($wh1);
        $this->addLine($uuid, $variant, 2);

        $lookups = [];
        $counting = new class ($lookups) extends StockLocationRepository {
            /** @param list<string> $lookups */
            public function __construct(private array &$lookups)
            {
            }

            public function find(ApplicationContext $context, string $tenant, string $uuid): ?array
            {
                $this->lookups[] = $uuid;

                return parent::find($context, $tenant, $uuid);
            }

            public function findForShare(ApplicationContext $context, string $tenant, string $uuid): ?array
            {
                $this->lookups[] = $uuid;

                return parent::findForShare($context, $tenant, $uuid);
            }
        };
        $this->resolver = new StockLocationResolver($counting);
        $this->stock = new StockRepository(null, $this->resolver);

        self::assertSame(200, $this->finalize($uuid)->getStatusCode());

        self::assertSame([$wh1], $lookups, 'one read of the stored location');
        self::assertSame(3, $this->stock->quantity($this->context, self::TENANT, $variant, $wh1));
    }

    public function testDraftWithoutLocationClaimsFromDefault(): void
    {
        $variant = $this->seedVariant('SKU-LOC-4');
        $this->stock->increment($this->context, self::TENANT, $variant, 5);

        $uuid = $this->draft(null);
        $this->addLine($uuid, $variant, 2);
        self::assertNull($this->orderRow($uuid)['stock_location_uuid']);

        self::assertSame(200, $this->finalize($uuid)->getStatusCode());

        $main = $this->main();
        self::assertSame(3, $this->stock->quantity($this->context, self::TENANT, $variant, $main));
        self::assertSame($main, $this->orderRow($uuid)['stock_location_uuid']);
        self::assertSame($main, $this->lines($uuid)[0]['stock_location_uuid']);
    }

    // --- helpers ---------------------------------------------------------

    private function createLocation(string $code): string
    {
        return (string) $this->locations->create($this->context, ['name' => $code, 'code' => $code])['uuid'];
    }

    private function main(): string
    {
        return $this->resolver->defaultFor($this->context, self::TENANT);
    }

    private function seedVariant(string $sku, bool $tracked = true): string
    {
        $product = (new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            $this->stock,
            null,
            new ShippingClassRepository()
        ))->createProduct($this->context, [
            'slug' => strtolower($sku),
            'name' => $sku,
            'type' => 'physical',
            'status' => 'active',
            'variants' => [['sku' => $sku, 'option_values' => [], 'price' => 1000, 'currency' => 'USD']],
        ]);
        $variant = (string) $product['variants'][0]['uuid'];
        if (!$tracked) {
            $this->connection->table('commerce_stock')
                ->where('variant_uuid', '=', $variant)
                ->update(['tracked' => false]);
        }

        return $variant;
    }

    private function draft(?string $location): string
    {
        $body = $location === null ? [] : ['stock_location_uuid' => $location];
        $response = $this->call('POST', '/orders/drafts', $body);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return (string) $this->json($response)['data']['uuid'];
    }

    private function addLine(string $uuid, string $variant, int $quantity): void
    {
        $response = $this->call(
            'POST',
            '/orders/drafts/' . $uuid . '/lines',
            ['variant_uuid' => $variant, 'quantity' => $quantity]
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    }

    private function finalize(string $uuid): Response
    {
        $revision = (int) $this->orderRow($uuid)['draft_revision'];

        return $this->call(
            'POST',
            '/orders/drafts/' . $uuid . '/finalize',
            ['expected_revision' => $revision],
            self::KEY
        );
    }

    /**
     * One admin request through the real router, authenticated as an operator
     * holding the commerce read/write scopes, with an optional idempotency key.
     *
     * @param array<string,mixed> $body
     */
    private function call(string $method, string $path, array $body, ?string $idempotencyKey = null): Response
    {
        $request = Request::create(
            '/commerce/admin' . $path,
            $method,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode((object) $body, JSON_THROW_ON_ERROR)
        );
        $request->headers->set('X-Test-User', 'operatorDRL01');
        if ($idempotencyKey !== null) {
            $request->headers->set('X-Idempotency-Key', $idempotencyKey);
        }

        // A fresh router per request: the controller is built from this test's current
        // collaborators (a test may swap the resolver mid-way).
        return $this->dispatch($this->freshRouter(), $request);
    }

    protected function freshRouter(): Router
    {
        $this->bind('auth', new class implements RouteMiddleware {
            public function handle(Request $request, callable $next, mixed ...$params): mixed
            {
                $userUuid = (string) $request->headers->get('X-Test-User');
                if ($userUuid === '') {
                    return Response::unauthorized('Authentication required');
                }
                $request->attributes->set('user', ['uuid' => $userUuid]);
                $request->attributes->set('auth.user', new UserIdentity($userUuid));
                $request->attributes->set('api_key_scopes', ['commerce:write', 'commerce:read']);

                return $next($request);
            }
        });
        $this->bind('require_scope', new RequireScopeMiddleware());
        $this->bind(AdminOrderDraftController::class, $this->controller());

        return parent::freshRouter();
    }

    private function controller(): AdminOrderDraftController
    {
        $tenants = new SentinelTenantResolver();
        $discounts = new DiscountRepository();
        $lines = new PurchasableLineResolver(
            new VariantRepository(),
            new ProductRepository(),
            new AddonRepository(),
            new ShippingClassRepository()
        );
        $shipping = new class implements ShippingRateProvider {
            public function quote(ApplicationContext $context, array $lines, array $shippingAddress): array
            {
                return [];
            }
        };
        $tax = new class implements TaxCalculator {
            public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
            {
                return new TaxQuote(0);
            }
        };

        return new AdminOrderDraftController(
            $this->context,
            new DraftOrderService(
                new OrderRepository(),
                $lines,
                new PricingEngine(),
                $shipping,
                $tax,
                $discounts,
                new DiscountService($discounts, $tenants),
                new DraftCleanupService(new OrderRepository(), $tenants),
                $tenants,
                new MarketplaceMode(),
                null,
                $this->resolver
            ),
            new DraftFinalizationService(
                new OrderRepository(),
                new DraftAttemptRepository(),
                $lines,
                new PricingEngine(),
                $shipping,
                $tax,
                $discounts,
                new DiscountService($discounts, $tenants),
                $this->stock,
                new OrderNumberGenerator(),
                $tenants,
                new MarketplaceMode(),
                $this->resolver
            )
        );
    }

    /** @return array<string,mixed> */
    private function orderRow(string $uuid): array
    {
        $row = $this->connection->table('commerce_orders')->where('uuid', '=', $uuid)->first();
        self::assertIsArray($row);

        return $row;
    }

    /** @return list<array<string,mixed>> */
    private function lines(string $uuid): array
    {
        return $this->connection->table('commerce_order_lines')
            ->where('order_uuid', '=', $uuid)
            ->orderBy('id', 'ASC')
            ->get();
    }
}
