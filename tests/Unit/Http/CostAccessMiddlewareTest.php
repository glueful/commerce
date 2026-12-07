<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Http;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Contracts\CostAccessPolicy;
use Glueful\Extensions\Commerce\Http\Middleware\CostAccessMiddleware;
use Glueful\Extensions\Commerce\Support\AllowAllCostAccess;
use Glueful\Http\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CostAccessMiddlewareTest extends TestCase
{
    private ApplicationContext $context;

    protected function setUp(): void
    {
        $this->context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
    }

    public function testDefaultPolicyPassesEverythingThrough(): void
    {
        $middleware = new CostAccessMiddleware($this->context, new AllowAllCostAccess());
        $response = Response::success(['cost_price' => 1]);

        $result = $middleware->handle($this->json('PATCH', ['cost_price' => 5]), static fn () => $response);

        self::assertSame($response, $result);
        self::assertStringContainsString('"cost_price":1', (string) $response->getContent());
    }

    public function testStripsCostKeysAtAnyDepthAndKeepsTheEnvelopeShape(): void
    {
        $payload = [
            'cost_price' => 1,
            'empty_object' => new \stdClass(),
            'empty_list' => [],
            'items' => [
                ['uuid' => 'a', 'unit_cost' => 2, 'lines' => [['unit_cost' => 3, 'sku' => 'X']]],
                ['uuid' => 'b', 'variants' => [['cost_price' => 4, 'price' => 10]]],
            ],
            'report' => ['cost_minor' => 5, 'gross_margin_minor' => 6, 'revenue_minor' => 7],
        ];
        $result = $this->middleware(view: false)->handle(
            Request::create('/x', 'GET'),
            static fn () => Response::success($payload)
        );

        self::assertInstanceOf(HttpResponse::class, $result);
        $raw = (string) $result->getContent();
        foreach (['cost_price', 'unit_cost', 'cost_minor', 'gross_margin_minor'] as $key) {
            self::assertStringNotContainsString("\"{$key}\"", $raw);
        }
        $decoded = json_decode($raw);
        self::assertTrue($decoded->success);
        self::assertInstanceOf(\stdClass::class, $decoded->data->empty_object, '{} must stay an object');
        self::assertSame([], $decoded->data->empty_list, '[] must stay a list');
        self::assertSame('X', $decoded->data->items[0]->lines[0]->sku);
        self::assertSame(10, $decoded->data->items[1]->variants[0]->price);
        self::assertSame(7, $decoded->data->report->revenue_minor);
    }

    public function testNonJsonAndStreamedResponsesAreLeftAlone(): void
    {
        $csv = new HttpResponse("sku,cost_price\nX,1\n", 200, ['Content-Type' => 'text/csv']);
        $streamed = new StreamedResponse(static function (): void {
        });

        self::assertSame($csv, $this->middleware(view: false)->handle(Request::create('/x'), static fn () => $csv));
        self::assertSame("sku,cost_price\nX,1\n", $csv->getContent());
        self::assertSame(
            $streamed,
            $this->middleware(view: false)->handle(Request::create('/x'), static fn () => $streamed)
        );
    }

    public function testArrayResultsAreStrippedAndUninspectableResultsFailClosed(): void
    {
        $array = $this->middleware(view: false)->handle(
            Request::create('/x'),
            static fn () => ['data' => ['cost_price' => 1, 'sku' => 'X']]
        );
        self::assertSame(['data' => ['sku' => 'X']], $array);

        $object = $this->middleware(view: false)->handle(
            Request::create('/x'),
            static fn () => new \ArrayObject(['cost_price' => 1])
        );
        self::assertInstanceOf(HttpResponse::class, $object);
        self::assertSame(500, $object->getStatusCode());
    }

    public function testWriteWithCostAnywhereIsRefusedBeforeTheController(): void
    {
        $cases = [
            'top-level json' => $this->json('PATCH', ['cost_price' => 1]),
            'nested json list' => $this->json('POST', ['variants' => [['sku' => 'A'], ['unit_cost' => 2]]]),
            'explicit null' => $this->json('PUT', ['cost_price' => null]),
            'form body' => Request::create('/x', 'POST', ['items' => [['cost_price' => '1']]]),
            'query string' => Request::create('/x?unit_cost=1', 'DELETE'),
        ];

        foreach ($cases as $name => $request) {
            $reached = false;
            $result = $this->middleware(edit: false)->handle($request, static function () use (&$reached) {
                $reached = true;

                return Response::success([]);
            });

            self::assertFalse($reached, "{$name}: controller must not run");
            self::assertInstanceOf(HttpResponse::class, $result);
            self::assertSame(403, $result->getStatusCode(), $name);
        }
    }

    public function testWritesWithoutCostAndReadsWithCostPassUnderDenyEdit(): void
    {
        $cases = [
            'write without cost' => $this->json('PATCH', ['price' => 1, 'note' => 'cost_price in a value']),
            'read with cost query' => Request::create('/x?cost_price=1', 'GET'),
            'invalid json' => Request::create('/x', 'POST', [], [], [], [], '{"cost_price":'),
        ];

        foreach ($cases as $name => $request) {
            $result = $this->middleware(edit: false)->handle($request, static fn () => Response::success([]));
            self::assertInstanceOf(HttpResponse::class, $result);
            self::assertSame(200, $result->getStatusCode(), $name);
        }
    }

    private function middleware(bool $view = true, bool $edit = true): CostAccessMiddleware
    {
        return new CostAccessMiddleware($this->context, new class ($view, $edit) implements CostAccessPolicy {
            public function __construct(private bool $view, private bool $edit)
            {
            }

            public function canViewCost(ApplicationContext $context, Request $request): bool
            {
                return $this->view;
            }

            public function canEditCost(ApplicationContext $context, Request $request): bool
            {
                return $this->edit;
            }
        });
    }

    /** @param array<string,mixed> $body */
    private function json(string $method, array $body): Request
    {
        $request = Request::create('/x', $method, [], [], [], [], json_encode($body, JSON_THROW_ON_ERROR));
        $request->headers->set('Content-Type', 'application/json');

        return $request;
    }
}
