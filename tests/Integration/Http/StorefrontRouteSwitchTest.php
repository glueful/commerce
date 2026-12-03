<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Extensions\Commerce\CommerceServiceProvider;
use Glueful\Extensions\Commerce\Tests\Support\CommerceRouterTestCase;
use Glueful\Routing\RouteSwitches;

/**
 * `commerce.storefront.enabled` (default on) is a framework route switch: off, the
 * shopper-facing routes (catalog, cart, checkout, the customer's order and download routes,
 * /commerce/account/*) are not registered, and the admin routes are untouched. The marketplace
 * install switch is a route switch too, so both values are part of the cached route table's
 * signature.
 */
final class StorefrontRouteSwitchTest extends CommerceRouterTestCase
{
    private const STOREFRONT_ROUTES = [
        'GET /commerce/products',
        'GET /commerce/products/{slug}',
        'GET /commerce/categories',
        'POST /commerce/products/{slug}/reviews',
        'GET /commerce/products/{slug}/reviews',
        'POST /commerce/cart',
        'GET /commerce/cart',
        'POST /commerce/cart/lines',
        'PATCH /commerce/cart/lines/{uuid}',
        'DELETE /commerce/cart/lines/{uuid}',
        'POST /commerce/cart/discount',
        'DELETE /commerce/cart/discount',
        'POST /commerce/checkout/quote',
        'POST /commerce/checkout',
        'GET /commerce/orders/{number}',
        'POST /commerce/orders/{number}/payment',
        'GET /commerce/orders',
        'GET /commerce/orders/{number}/downloads',
        'POST /commerce/orders/{number}/downloads/{grantUuid}/url',
        'GET /commerce/downloads/{token}',
        'GET /commerce/account/addresses',
        'POST /commerce/account/addresses',
        'PATCH /commerce/account/addresses/{uuid}',
        'DELETE /commerce/account/addresses/{uuid}',
        'GET /commerce/account/wishlist',
        'POST /commerce/account/wishlist',
        'POST /commerce/account/wishlist/import',
        'DELETE /commerce/account/wishlist/{productUuid}',
    ];

    public function testTheStorefrontRoutesRegisterByDefault(): void
    {
        $routes = $this->routes();

        foreach (self::STOREFRONT_ROUTES as $route) {
            self::assertContains($route, $routes);
        }
    }

    public function testSwitchedOffTheStorefrontRoutesAreNotRegisteredAndAdminIsUntouched(): void
    {
        $before = $this->routes();
        $this->context->overrideConfig('commerce.storefront.enabled', false);

        $after = $this->routes();

        self::assertSame([], array_values(array_intersect(self::STOREFRONT_ROUTES, $after)));
        self::assertSame(
            array_values(array_diff($before, self::STOREFRONT_ROUTES)),
            $after,
            'only the storefront routes go; every other route stays'
        );
        self::assertContains('GET /commerce/admin/products', $after);
    }

    public function testTheEnvStringFalseSwitchesItOffToo(): void
    {
        $this->context->overrideConfig('commerce.storefront.enabled', 'false');

        self::assertNotContains('GET /commerce/products', $this->routes());
    }

    public function testBothCommerceSwitchesArePartOfTheRouteSignature(): void
    {
        $this->context->overrideConfig('commerce.storefront.enabled', false);
        $this->freshRouter();

        $inputs = $this->context->routeSignatureInputs();

        self::assertSame('0', $inputs[RouteSwitches::SIGNATURE_PREFIX . 'commerce.storefront.enabled'] ?? null);
        self::assertSame('0', $inputs[RouteSwitches::SIGNATURE_PREFIX . 'commerce.marketplace.enabled'] ?? null);
    }

    public function testTheProviderDeclaresBothSwitchesWithTheConfigDefaults(): void
    {
        $defaults = require __DIR__ . '/../../../config/commerce.php';

        self::assertSame(
            [
                'commerce.storefront.enabled' => $defaults['storefront']['enabled'],
                'commerce.marketplace.enabled' => $defaults['marketplace']['enabled'],
            ],
            CommerceServiceProvider::ROUTE_SWITCHES
        );

        $switches = new RouteSwitches($this->context);
        $this->bind(RouteSwitches::class, $switches);
        $this->bind(\Glueful\Bootstrap\ApplicationContext::class, $this->context);
        (new CommerceServiceProvider($this->contextContainer()))->register($this->context);

        foreach (array_keys(CommerceServiceProvider::ROUTE_SWITCHES) as $key) {
            self::assertTrue($switches->isDeclared($key), $key);
        }
    }

    /** @return list<string> "METHOD /path" for every registered route, sorted */
    private function routes(): array
    {
        $routes = array_map(
            static fn (array $route): string => $route['method'] . ' ' . $route['path'],
            $this->freshRouter()->getAllRoutes()
        );
        sort($routes);

        return $routes;
    }
}
