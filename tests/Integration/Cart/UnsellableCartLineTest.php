<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Cart;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Cart\CartRepository;
use Glueful\Extensions\Commerce\Cart\CartService;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\DownloadRepository;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Orders\CheckoutService;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Payments\ManualPaymentCollector;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\ShippingQuote;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Validation\ValidationException;

/**
 * The storefront cart and checkout refuse a variant of an `archived` product and a variant whose
 * own status is not `active` -- the same rule admin draft orders apply
 * ({@see \Glueful\Extensions\Commerce\Orders\DraftLineEligibility::sellable()}). The storefront
 * product pages already hide those products; this closes the direct-by-uuid path and a line
 * added before the product was archived. A `draft`-status product stays purchasable, as before.
 */
final class UnsellableCartLineTest extends CommerceTestCase
{
    private const TENANT = '';

    public function testAddingAVariantOfAnArchivedProductIsRefused(): void
    {
        [$product, $variant] = $this->seedVariant('UNS-ARCH');
        $this->setProductStatus($product, 'archived');

        $this->assertRefusedOn('variant_uuid', fn () => $this->addLine($variant));
        self::assertSame(0, $this->connection->table('commerce_cart_lines')->count());
    }

    public function testAddingAnInactiveVariantIsRefused(): void
    {
        [, $variant] = $this->seedVariant('UNS-INACT');
        $this->setVariantStatus($variant, 'inactive');

        $this->assertRefusedOn('variant_uuid', fn () => $this->addLine($variant));
        self::assertSame(0, $this->connection->table('commerce_cart_lines')->count());
    }

    public function testADraftStatusProductStaysPurchasable(): void
    {
        [$product, $variant] = $this->seedVariant('UNS-DRAFT');
        $this->setProductStatus($product, 'draft');

        $cart = $this->addLine($variant);

        self::assertCount(1, $this->cart()->pricedLines($this->context, $cart));
    }

    public function testChangingTheQuantityOfALineWhoseProductWasArchivedIsRefused(): void
    {
        [$product, $variant] = $this->seedVariant('UNS-QTY');
        $cart = $this->addLine($variant);
        $line = $this->connection->table('commerce_cart_lines')->first();
        self::assertIsArray($line);
        $this->setProductStatus($product, 'archived');

        $this->assertRefusedOn(
            'variant_uuid',
            fn () => $this->cart()->setLineQuantity($this->context, $cart, (string) $line['uuid'], 2)
        );
        self::assertSame(1, (int) $this->connection->table('commerce_cart_lines')->first()['quantity']);
    }

    public function testACartLineArchivedAfterItWasAddedIsRefusedOnViewQuoteAndCheckout(): void
    {
        [$product, $variant] = $this->seedVariant('UNS-LATE');
        ['cart' => $cart, 'token' => $token] = $this->cart()->create($this->context);
        $cart = $this->cart()->addLine($this->context, $cart, $variant, 1);
        $this->setProductStatus($product, 'archived');

        $this->assertRefusedOn('lines.0', fn () => $this->cart()->view($this->context, $cart));
        $this->assertRefusedOn(
            'lines.0',
            fn () => $this->checkout()->quote($this->context, $cart, ['country' => 'US'], 'std')
        );
        $this->assertRefusedOn('lines.0', fn () => $this->checkout()->placeOrder(
            $this->context,
            $token,
            ['email' => 'buyer@example.com'],
            ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
            'std'
        ));
        self::assertSame(0, $this->connection->table('commerce_orders')->count());
    }

    public function testACartLineWhoseVariantWasDeactivatedIsRefusedAtCheckout(): void
    {
        [, $variant] = $this->seedVariant('UNS-DEACT');
        ['cart' => $cart, 'token' => $token] = $this->cart()->create($this->context);
        $this->cart()->addLine($this->context, $cart, $variant, 1);
        $this->setVariantStatus($variant, 'inactive');

        $this->assertRefusedOn('lines.0', fn () => $this->checkout()->placeOrder(
            $this->context,
            $token,
            ['email' => 'buyer@example.com'],
            ['shipping' => ['country' => 'US'], 'billing' => ['country' => 'US']],
            'std'
        ));
        self::assertSame(0, $this->connection->table('commerce_orders')->count());
    }

    private function assertRefusedOn(string $field, callable $action): void
    {
        try {
            $action();
            self::fail("expected a 422 on {$field}");
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->errors(), json_encode($e->errors()) ?: '');
        }
    }

    /** @return array<string,mixed> the cart */
    private function addLine(string $variant): array
    {
        ['cart' => $cart] = $this->cart()->create($this->context);

        return $this->cart()->addLine($this->context, $cart, $variant, 1);
    }

    /** @return array{0: string, 1: string} product uuid, variant uuid */
    private function seedVariant(string $sku): array
    {
        $product = (new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new StockRepository()
        ))->createProduct($this->context, [
            'slug' => strtolower($sku),
            'name' => $sku,
            'type' => 'physical',
            'status' => 'active',
            'variants' => [['sku' => $sku, 'option_values' => [], 'price' => 1000, 'currency' => 'USD']],
        ]);
        $variant = (string) $product['variants'][0]['uuid'];
        (new StockRepository())->increment($this->context, self::TENANT, $variant, 50);

        return [(string) $product['uuid'], $variant];
    }

    private function setProductStatus(string $product, string $status): void
    {
        $this->connection->table('commerce_products')->where('uuid', '=', $product)->update(['status' => $status]);
    }

    private function setVariantStatus(string $variant, string $status): void
    {
        $this->connection->table('commerce_variants')->where('uuid', '=', $variant)->update(['status' => $status]);
    }

    private function cart(): CartService
    {
        return new CartService(
            new CartRepository(),
            new VariantRepository(),
            new ProductRepository(),
            new StockRepository(),
            new DiscountRepository(),
            new PricingEngine(),
            new SentinelTenantResolver()
        );
    }

    private function checkout(): CheckoutService
    {
        return new CheckoutService(
            $this->cart(),
            new DiscountRepository(),
            new DiscountService(new DiscountRepository(), new SentinelTenantResolver()),
            new StockRepository(),
            new PricingEngine(),
            new class implements ShippingRateProvider {
                public function quote(ApplicationContext $context, array $lines, array $shippingAddress): array
                {
                    return [new ShippingQuote('std', 'Standard', 500)];
                }
            },
            new class implements TaxCalculator {
                public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
                {
                    return new TaxQuote(0);
                }
            },
            new OrderNumberGenerator(),
            new OrderRepository(),
            new DownloadRepository(),
            new ManualPaymentCollector(),
            new SentinelTenantResolver()
        );
    }
}
