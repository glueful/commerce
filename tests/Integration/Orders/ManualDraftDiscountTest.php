<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Orders;

use Glueful\Auth\UserIdentity;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Events\EventDispatcher;
use Glueful\Events\EventService;
use Glueful\Events\ListenerProvider;
use Glueful\Extensions\Commerce\Catalog\AddonRepository;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Http\Admin\AdminOrderDraftController;
use Glueful\Extensions\Commerce\Http\Storefront\StorefrontOrderProjection;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Invoices\InvoiceData;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Orders\DraftAttemptRepository;
use Glueful\Extensions\Commerce\Orders\DraftCleanupService;
use Glueful\Extensions\Commerce\Orders\DraftFinalizationService;
use Glueful\Extensions\Commerce\Orders\DraftOrderService;
use Glueful\Extensions\Commerce\Orders\Events\DraftOrderEvents;
use Glueful\Extensions\Commerce\Orders\OrderNumberGenerator;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\PurchasableLineResolver;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\ShippingQuote;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Tax\DbTaxCalculator;
use Glueful\Extensions\Commerce\Tax\DelegatingTaxCalculator;
use Glueful\Extensions\Commerce\Tax\FlatRateTaxCalculator;
use Glueful\Extensions\Commerce\Tax\TaxRateRepository;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Manual draft discounts end to end through the admin draft controller (design §3-§7, §9):
 * line and order discounts with a reason and the actor, stacked with a code, kept through
 * quantity changes, audited on every set and clear, capped, frozen at finalize, and taxed on
 * the discounted amounts. Delivery drafts to GB at 20% VAT with taxable shipping of 600.
 */
final class ManualDraftDiscountTest extends CommerceTestCase
{
    private const KEY = 'manual-discount-key-01';
    private const ACTOR = 'operator0001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->insertRate(['rate_bps' => 2000, 'label' => 'VAT', 'shipping_taxable' => true]);

        $listeners = new ListenerProvider();
        $this->bind(EventService::class, new EventService(new EventDispatcher($listeners), $listeners));
    }

    public function testALineDiscountIsRecordedWithItsReasonAndActorAndTaxedOnTheRest(): void
    {
        [$uuid, $lineUuid] = $this->draft('SKU-LINE', 1200, 2, $this->percent(1000, 'damaged box'));

        $order = $this->orderRow($uuid);
        // 2400 less 240; tax 20% of 2160 + 600 shipping.
        self::assertSame(240, (int) $order['discount_total']);
        self::assertSame(552, (int) $order['tax_total']);
        self::assertSame(3312, (int) $order['grand_total']);
        self::assertSame(240, (int) $this->lineRow($lineUuid)['discount_amount']);

        $draft = $this->json($this->controller()->show($this->request([]), $uuid))['data'];
        $line = $draft['lines'][0];
        self::assertSame(240, $line['discount_amount']);
        self::assertSame('percentage', $line['manual_discount']['type']);
        self::assertSame(1000, $line['manual_discount']['value']);
        self::assertSame('damaged box', $line['manual_discount']['reason']);
        self::assertSame(self::ACTOR, $line['manual_discount']['actor_uuid']);
        self::assertNotNull($line['manual_discount']['at']);
        self::assertNull($draft['manual_discount']);

        $events = $this->events($uuid, DraftOrderEvents::DISCOUNT_SET);
        self::assertCount(1, $events);
        self::assertSame(self::ACTOR, $events[0]['actor_uuid']);
        self::assertSame(
            [
                'scope' => $lineUuid,
                'type' => 'percentage',
                'value' => 1000,
                'reason' => 'damaged box',
                'amount' => 240,
                'actor_uuid' => self::ACTOR,
            ],
            $events[0]['payload']
        );
    }

    public function testLineCodeAndOrderDiscountsStackAndFreezeAtFinalize(): void
    {
        $this->seedDiscount('TENOFF', 'percentage', 1000);
        [$uuid, $lineUuid] = $this->draft('SKU-STACK', 1000, 3, $this->amount(500, 'price match'));
        $this->ok($this->controller()->update($this->request(['discount_code' => 'TENOFF']), $uuid));
        // 3000 - 500 = 2500; the code takes 250; "call it 2000" takes the last 250.
        $this->ok($this->controller()->update(
            $this->request(['manual_discount' => $this->amount(250, 'call it 2000')]),
            $uuid
        ));

        $draft = $this->orderRow($uuid);
        self::assertSame(1000, (int) $draft['discount_total']);
        self::assertSame(520, (int) $draft['tax_total']);
        self::assertSame(3120, (int) $draft['grand_total']);

        $order = $this->json($this->finalize($uuid))['data'];

        self::assertSame(1000, (int) $order['discount_total']);
        self::assertSame(520, (int) $order['tax_total']);
        self::assertSame(3120, (int) $order['grand_total']);
        self::assertSame('TENOFF', $order['discount_code']);
        self::assertSame('call it 2000', $order['manual_discount']['reason']);
        self::assertSame(1000, $order['lines'][0]['discount_amount']);
        self::assertSame('price match', $order['lines'][0]['manual_discount']['reason']);
        self::assertSame(1000, (int) $this->lineRow($lineUuid)['discount_amount'], 'frozen on the line');
        self::assertCount(2, $this->events($uuid, DraftOrderEvents::DISCOUNT_SET), 'kept on the order trail');

        $invoice = InvoiceData::build(
            $this->context,
            $this->orderRow($uuid),
            [$this->lineRow($lineUuid)],
            [],
            ['name' => null, 'address' => null, 'tax_id' => null]
        );
        self::assertSame(1000, $invoice['lines'][0]['discount_minor']);
    }

    public function testFinalizeRecomputesAPercentageOnTheAuthoritativePrice(): void
    {
        [$uuid] = $this->draft('SKU-FIN-PCT', 1000, 1, null);
        $this->ok($this->controller()->update(
            $this->request(['manual_discount' => $this->percent(2500, 'regular')]),
            $uuid
        ));
        self::assertSame(250, (int) $this->orderRow($uuid)['discount_total']);

        $order = $this->json($this->finalize($uuid))['data'];

        self::assertSame(250, (int) $order['discount_total']);
        self::assertSame(250, $order['lines'][0]['discount_amount'], 'the order discount is spread to the line');
        self::assertSame(1620, (int) $order['grand_total'], '750 + 600 + 20% of 1350');
    }

    public function testAQuantityChangeKeepsTheLineDiscount(): void
    {
        [$uuid, $percentLine] = $this->draft('SKU-QTY-PCT', 1000, 2, $this->percent(2500, 'bulk'));
        $amountLine = $this->addLine($uuid, 'SKU-QTY-AMT', 1000, 2, $this->amount(1500, 'goodwill'));

        $this->ok($this->controller()->updateLine($this->request(['quantity' => 4]), $uuid, $percentLine));
        $this->ok($this->controller()->updateLine($this->request(['quantity' => 1]), $uuid, $amountLine));

        self::assertSame(1000, (int) $this->lineRow($percentLine)['discount_amount'], 'a percentage follows');
        self::assertSame(1000, (int) $this->lineRow($amountLine)['discount_amount'], 'an amount is re-clamped');
        self::assertSame('bulk', $this->lineRow($percentLine)['manual_discount_reason']);
        self::assertSame(2000, (int) $this->orderRow($uuid)['discount_total']);
    }

    public function testRemovingALineOrClearingADiscountWritesAClearedRow(): void
    {
        [$uuid, $lineUuid] = $this->draft('SKU-CLEAR', 1000, 1, $this->amount(100, 'scuffed'));
        $other = $this->addLine($uuid, 'SKU-CLEAR-2', 500, 1, null);
        $this->ok($this->controller()->update($this->request(['manual_discount' => $this->amount(50, 'r')]), $uuid));

        $this->ok($this->controller()->update($this->request(['manual_discount' => null]), $uuid));
        $this->ok($this->controller()->destroyLine($this->request([]), $uuid, $lineUuid));
        $this->ok($this->controller()->updateLine($this->request(['manual_discount' => null]), $uuid, $other));

        $order = $this->orderRow($uuid);
        self::assertNull($order['manual_discount_type']);
        self::assertNull($order['manual_discount_actor_uuid']);
        self::assertSame(0, (int) $order['discount_total']);

        $cleared = $this->events($uuid, DraftOrderEvents::DISCOUNT_CLEARED);
        self::assertCount(2, $cleared, 'clearing a line that had none writes nothing');
        self::assertSame('order', $cleared[0]['payload']['scope']);
        self::assertSame($lineUuid, $cleared[1]['payload']['scope']);
        self::assertSame(
            ['type' => 'amount', 'value' => 100, 'reason' => 'scuffed'],
            $cleared[1]['payload']['previous']
        );
        self::assertSame(self::ACTOR, $cleared[1]['actor_uuid']);
    }

    public function testTheCapRefusesTooMuchAndFinalizeHoldsIt(): void
    {
        $this->cap(1000);
        [$uuid, $lineUuid] = $this->draft('SKU-CAP', 1000, 1, null);
        $revision = (int) $this->orderRow($uuid)['draft_revision'];

        $refused = $this->controller()->updateLine(
            $this->request(['manual_discount' => $this->percent(2000, 'too generous')]),
            $uuid,
            $lineUuid
        );
        self::assertSame(422, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertStringContainsString('10%', (string) $refused->getContent());
        self::assertSame($revision, (int) $this->orderRow($uuid)['draft_revision'], 'nothing was written');
        self::assertNull($this->lineRow($lineUuid)['manual_discount_type']);
        self::assertSame([], $this->events($uuid, DraftOrderEvents::DISCOUNT_SET));

        $this->ok($this->controller()->updateLine(
            $this->request(['manual_discount' => $this->percent(1000, 'within the cap')]),
            $uuid,
            $lineUuid
        ));

        $this->cap(500);
        $response = $this->controller()->finalize($this->finalizeRequest($uuid), $uuid);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertNull($this->orderRow($uuid)['order_number'], 'still a draft');
    }

    public function testInclusivePricesExtractTaxFromTheDiscountedAmounts(): void
    {
        $this->context->mergeConfigDefaults('commerce', ['tax' => ['prices_include_tax' => true]]);
        [$uuid] = $this->draft('SKU-INC', 1200, 1, $this->percent(5000, 'half off'));

        $order = $this->json($this->finalize($uuid))['data'];

        // 600 gross contains 100; shipping 600 contains 100.
        self::assertSame(600, (int) $order['discount_total']);
        self::assertSame(200, (int) $order['tax_total']);
        self::assertSame(1200, (int) $order['grand_total']);
    }

    public function testAMalformedDiscountIsA422AndChangesNothing(): void
    {
        [$uuid, $lineUuid] = $this->draft('SKU-BAD', 1000, 1, null);
        $revision = (int) $this->orderRow($uuid)['draft_revision'];

        $cases = [
            'manual_discount.reason' => ['type' => 'amount', 'value' => 100],
            'manual_discount.value' => ['type' => 'percentage', 'value' => 0, 'reason' => 'r'],
            'manual_discount.type' => ['type' => 'free', 'value' => 1, 'reason' => 'r'],
        ];
        foreach ($cases as $field => $discount) {
            $response = $this->controller()->updateLine(
                $this->request(['manual_discount' => $discount]),
                $uuid,
                $lineUuid
            );
            self::assertSame(422, $response->getStatusCode(), $field);
            self::assertArrayHasKey(
                $field,
                $this->json($response)['error']['details'] ?? [],
                (string) $response->getContent()
            );
        }

        self::assertSame($revision, (int) $this->orderRow($uuid)['draft_revision']);
    }

    public function testTheStorefrontWireCarriesNoManualDiscount(): void
    {
        [$uuid, $lineUuid] = $this->draft('SKU-SF', 1000, 1, $this->amount(100, 'internal note'));
        $this->ok($this->controller()->update($this->request(['manual_discount' => $this->amount(10, 'x')]), $uuid));
        $this->finalize($uuid);

        $projected = StorefrontOrderProjection::forStorefront($this->orderRow($uuid));
        self::assertArrayNotHasKey('manual_discount', $projected);
        foreach (array_keys($projected) as $key) {
            self::assertStringNotContainsString('manual', (string) $key);
        }
        self::assertSame(110, (int) $projected['discount_total']);
        self::assertSame(100 + 10, (int) $this->lineRow($lineUuid)['discount_amount']);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /** @return array{type: string, value: int, reason: string} */
    private function percent(int $bps, string $reason): array
    {
        return ['type' => 'percentage', 'value' => $bps, 'reason' => $reason];
    }

    /** @return array{type: string, value: int, reason: string} */
    private function amount(int $minor, string $reason): array
    {
        return ['type' => 'amount', 'value' => $minor, 'reason' => $reason];
    }

    private function cap(int $bps): void
    {
        $this->context->mergeConfigDefaults('commerce', ['orders' => ['draft_manual_discount_max_bps' => $bps]]);
    }

    /**
     * A GB delivery draft on the std method with one line.
     *
     * @param array<string,mixed>|null $lineDiscount
     * @return array{0: string, 1: string} draft uuid, line uuid
     */
    private function draft(string $sku, int $price, int $quantity, ?array $lineDiscount): array
    {
        $created = $this->controller()->store($this->request(['fulfillment_mode' => 'delivery']));
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $uuid = (string) $this->json($created)['data']['uuid'];

        $this->ok($this->controller()->update($this->request([
            'addresses' => ['shipping' => ['country' => 'GB', 'line1' => '1 High St']],
            'shipping_method' => 'std',
        ]), $uuid));

        return [$uuid, $this->addLine($uuid, $sku, $price, $quantity, $lineDiscount)];
    }

    /** @param array<string,mixed>|null $discount */
    private function addLine(string $uuid, string $sku, int $price, int $quantity, ?array $discount): string
    {
        $body = ['variant_uuid' => $this->seedProduct($sku, $price), 'quantity' => $quantity];
        if ($discount !== null) {
            $body['manual_discount'] = $discount;
        }
        $response = $this->controller()->storeLine($this->request($body), $uuid);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $lines = $this->json($response)['data']['lines'];

        return (string) $lines[count($lines) - 1]['uuid'];
    }

    private function ok(HttpResponse $response): void
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    private function finalize(string $uuid): HttpResponse
    {
        $response = $this->controller()->finalize($this->finalizeRequest($uuid), $uuid);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $response;
    }

    private function finalizeRequest(string $uuid): Request
    {
        return Request::create(
            '/commerce/admin/orders/drafts/' . $uuid . '/finalize',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_IDEMPOTENCY_KEY' => self::KEY],
            json_encode(['expected_revision' => (int) $this->orderRow($uuid)['draft_revision']], JSON_THROW_ON_ERROR)
        );
    }

    /** @return list<array{actor_uuid: ?string, payload: array<string,mixed>}> */
    private function events(string $uuid, string $type): array
    {
        $rows = $this->connection->table('commerce_order_events')
            ->where('order_uuid', '=', $uuid)
            ->where('type', '=', $type)
            ->orderBy('id', 'ASC')
            ->get();

        return array_map(static fn (array $row): array => [
            'actor_uuid' => isset($row['actor_uuid']) ? (string) $row['actor_uuid'] : null,
            'payload' => json_decode((string) $row['payload'], true),
        ], $rows);
    }

    /** @return array<string,mixed> */
    private function lineRow(string $lineUuid): array
    {
        $row = $this->connection->table('commerce_order_lines')->where('uuid', '=', $lineUuid)->first();
        self::assertIsArray($row);

        return $row;
    }

    private function taxCalculator(): TaxCalculator
    {
        return new DelegatingTaxCalculator(
            new DbTaxCalculator(new TaxRateRepository(), new SentinelTenantResolver()),
            new FlatRateTaxCalculator()
        );
    }

    private function shipping(): ShippingRateProvider
    {
        return new class implements ShippingRateProvider {
            public function quote(ApplicationContext $context, array $lines, array $shippingAddress): array
            {
                return [new ShippingQuote('std', 'Standard', 600)];
            }
        };
    }

    private function draftService(): DraftOrderService
    {
        $tenants = new SentinelTenantResolver();
        $discounts = new DiscountRepository();

        return new DraftOrderService(
            new OrderRepository(),
            $this->resolver(),
            new PricingEngine(),
            $this->shipping(),
            $this->taxCalculator(),
            $discounts,
            new DiscountService($discounts, $tenants),
            new DraftCleanupService(new OrderRepository(), $tenants),
            $tenants,
            new MarketplaceMode()
        );
    }

    private function finalizationService(): DraftFinalizationService
    {
        $tenants = new SentinelTenantResolver();
        $discounts = new DiscountRepository();

        return new DraftFinalizationService(
            new OrderRepository(),
            new DraftAttemptRepository(),
            $this->resolver(),
            new PricingEngine(),
            $this->shipping(),
            $this->taxCalculator(),
            $discounts,
            new DiscountService($discounts, $tenants),
            new StockRepository(),
            new OrderNumberGenerator(),
            $tenants,
            new MarketplaceMode()
        );
    }

    private function resolver(): PurchasableLineResolver
    {
        return new PurchasableLineResolver(
            new VariantRepository(),
            new ProductRepository(),
            new AddonRepository(),
            new ShippingClassRepository()
        );
    }

    private function controller(): AdminOrderDraftController
    {
        return new AdminOrderDraftController($this->context, $this->draftService(), $this->finalizationService());
    }

    /** @param array<string,mixed> $body */
    private function request(array $body): Request
    {
        $request = Request::create(
            '/commerce/admin/orders/drafts',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
        $request->attributes->set('auth.user', new UserIdentity(self::ACTOR));

        return $request;
    }

    private function seedProduct(string $sku, int $price): string
    {
        $catalog = new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            new SentinelTenantResolver(),
            new StockRepository()
        );
        $product = $catalog->createProduct($this->context, [
            'slug' => strtolower($sku),
            'name' => $sku,
            'type' => 'physical',
            'status' => 'active',
            'variants' => [[
                'sku' => $sku,
                'option_values' => [],
                'price' => $price,
                'currency' => 'USD',
            ]],
        ]);
        $variantUuid = (string) $product['variants'][0]['uuid'];
        (new StockRepository())->increment($this->context, '', $variantUuid, 5);

        return $variantUuid;
    }

    private function seedDiscount(string $code, string $type, int $value): void
    {
        $this->connection->table('commerce_discounts')->insert([
            'uuid' => 'disc' . substr(md5($code), 0, 8),
            'tenant_uuid' => '',
            'code' => $code,
            'type' => $type,
            'value' => $value,
            'usage_limit' => null,
            'once_per_buyer' => 0,
            'usage_count' => 0,
            'status' => 'active',
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function insertRate(array $overrides): void
    {
        $this->connection->table('commerce_tax_rates')->insert(array_merge([
            'uuid' => 'rate' . substr(md5((string) random_int(0, PHP_INT_MAX)), 0, 8),
            'tenant_uuid' => '',
            'country' => 'GB',
            'state' => null,
            'postcode_pattern' => null,
            'rate_bps' => 0,
            'label' => 'Tax',
            'priority' => 0,
            'shipping_taxable' => false,
            'class' => 'standard',
        ], $overrides));
    }

    /** @return array<string,mixed> */
    private function orderRow(string $uuid): array
    {
        $row = $this->connection->table('commerce_orders')->where('uuid', '=', $uuid)->first();
        self::assertIsArray($row);

        return $row;
    }

    /** @return array<string,mixed> */
    private function json(HttpResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
