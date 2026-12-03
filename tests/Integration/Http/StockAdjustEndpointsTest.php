<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Auth\UserIdentity;
use Glueful\Extensions\Commerce\Http\Admin\AdminStockController;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceRouterTestCase;
use Glueful\Extensions\Commerce\Tests\Support\StockAdjustmentCases;
use Glueful\Http\Response;
use Glueful\Routing\Middleware\RequireScopeMiddleware;
use Glueful\Routing\RouteMiddleware;
use Glueful\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cost/barcode/write-off plan, Task 8 (design spec §5.3/§5.4): the admin and seller
 * stock-adjust endpoints accept `note`, and `unit_cost` with `received`; an invalid
 * reason, direction, receipt cost or note is a 422 naming the field and writes
 * nothing. The seller endpoint keeps its ownership check: another seller's variant
 * is the existing 404, before any validation, with nothing written.
 */
final class StockAdjustEndpointsTest extends CommerceRouterTestCase
{
    use StockAdjustmentCases;

    private const OWNER = 'ownerUserAdj1';

    /** @var array<string,mixed> */
    private array $seller = [];
    private string $variant = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableMarketplace();
        $this->activateWorkspace();
        $this->context->mergeConfigDefaults('commerce', [
            'stock' => ['adjustment_reasons' => self::CONFIGURED_REASONS],
        ]);

        $this->seller = $this->seedSeller('adjust-endpoints', self::OWNER);
        $product = $this->seedProduct((string) $this->seller['uuid'], 'adjust-endpoints-p');
        $this->variant = (string) $product['variants'][0]['uuid'];
        $this->connection->table('commerce_variants')
            ->where('uuid', '=', $this->variant)
            ->update(['cost_price' => self::VARIANT_COST]);
        $this->buildInventoryService()->adjust($this->context, $this->variant, 20, 'received');
    }

    /** @return iterable<string, array{string, int, string, ?string, ?int, ?string}> */
    public static function endpointCases(): iterable
    {
        foreach (['admin', 'seller'] as $entryPoint) {
            foreach (self::adjustmentCases() as $name => $case) {
                yield "{$entryPoint}: {$name}" => [$entryPoint, ...$case];
            }
        }
    }

    #[DataProvider('endpointCases')]
    public function testAdjustmentRules(
        string $entryPoint,
        int $delta,
        string $reason,
        ?string $note,
        ?int $unitCost,
        ?string $rejectedField
    ): void {
        $movementsBefore = $this->movementCount($this->variant);
        $quantityBefore = $this->quantity($this->variant);

        $body = ['delta' => $delta, 'reason' => $reason];
        if ($note !== null) {
            $body['note'] = $note;
        }
        if ($unitCost !== null) {
            $body['unit_cost'] = $unitCost;
        }
        $response = $entryPoint === 'admin'
            ? $this->adminAdjust($this->variant, $body)
            : $this->sellerAdjust((string) $this->seller['uuid'], $this->variant, $body);

        if ($rejectedField !== null) {
            self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            self::assertArrayHasKey($rejectedField, $this->validationErrors($response));
            self::assertSame($movementsBefore, $this->movementCount($this->variant), 'no movement is written');
            self::assertSame($quantityBefore, $this->quantity($this->variant), 'the level is unchanged');

            return;
        }

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($quantityBefore + $delta, $this->json($response)['data']['quantity']);
        self::assertSame($movementsBefore + 1, $this->movementCount($this->variant));
        $this->assertAcceptedMovement($this->latestMovement($this->variant), $delta, $reason, $note, $unitCost);
        self::assertSame(self::VARIANT_COST, $this->costPrice($this->variant), 'cost_price is never written');
    }

    public function testSellerReceiptCostOnAnotherSellersVariantIs404AndWritesNothing(): void
    {
        $other = $this->seedSeller('adjust-other', 'ownerUserAdj2');
        $otherVariant = (string) $this->seedProduct((string) $other['uuid'], 'adjust-other-p')['variants'][0]['uuid'];
        $this->connection->table('commerce_variants')
            ->where('uuid', '=', $otherVariant)
            ->update(['cost_price' => 300]);
        $movementsBefore = $this->movementCount($otherVariant);

        $response = $this->sellerAdjust(
            (string) $this->seller['uuid'],
            $otherVariant,
            ['delta' => 10, 'reason' => 'received', 'unit_cost' => 250]
        );

        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame($movementsBefore, $this->movementCount($otherVariant));
        self::assertSame(0, $this->quantity($otherVariant));
        self::assertSame(300, $this->costPrice($otherVariant));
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

    /** @param array<string,mixed> $body */
    private function adminAdjust(string $variant, array $body): Response
    {
        $request = $this->jsonRequest('POST', "/commerce/admin/stock/{$variant}/adjust", $body);
        $request->headers->set('X-Test-Scopes', 'commerce:write,commerce:read');

        return $this->dispatch($this->freshRouter(), $request);
    }

    /** @param array<string,mixed> $body */
    private function sellerAdjust(string $seller, string $variant, array $body): Response
    {
        return $this->dispatch(
            $this->freshRouter(),
            $this->jsonRequest('POST', "/commerce/seller/{$seller}/variants/{$variant}/stock/adjust", $body)
        );
    }

    /** @param array<string,mixed> $body */
    private function jsonRequest(string $method, string $uri, array $body): Request
    {
        $request = Request::create($uri, $method, [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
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

    /**
     * The field errors of a 422: the controller's `Response::validation()` puts them in
     * `error.details`; the router's DTO validation (max lengths) in `errors`.
     *
     * @return array<string,mixed>
     */
    private function validationErrors(Response $response): array
    {
        $body = $this->json($response);
        $errors = $body['error']['details'] ?? $body['errors'] ?? null;
        self::assertIsArray($errors, (string) $response->getContent());

        return $errors;
    }

    private function movementCount(string $variant): int
    {
        return $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', $variant)
            ->count();
    }

    /** @return array<string,mixed> */
    private function latestMovement(string $variant): array
    {
        $row = $this->connection->table('commerce_stock_movements')
            ->where('variant_uuid', '=', $variant)
            ->orderBy('id', 'DESC')
            ->first();
        self::assertIsArray($row);

        return $row;
    }

    private function quantity(string $variant): int
    {
        return (new StockRepository())->quantity($this->context, $this->tenant, $variant);
    }

    private function costPrice(string $variant): int
    {
        $row = $this->connection->table('commerce_variants')->where('uuid', '=', $variant)->first();
        self::assertIsArray($row);

        return (int) $row['cost_price'];
    }
}
