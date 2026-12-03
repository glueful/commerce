<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Security;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Catalog\AddonRepository;
use Glueful\Extensions\Commerce\Catalog\AddonService;
use Glueful\Extensions\Commerce\Catalog\AttributeRepository;
use Glueful\Extensions\Commerce\Catalog\AttributeService;
use Glueful\Extensions\Commerce\Catalog\CategoryRepository;
use Glueful\Extensions\Commerce\Catalog\CategoryService;
use Glueful\Extensions\Commerce\Catalog\DownloadRepository;
use Glueful\Extensions\Commerce\Catalog\DownloadService;
use Glueful\Extensions\Commerce\Catalog\ProductMediaRepository;
use Glueful\Extensions\Commerce\Catalog\ProductMediaService;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\TagRepository;
use Glueful\Extensions\Commerce\Catalog\TagService;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Contracts\ShippingRateProvider;
use Glueful\Extensions\Commerce\Contracts\TaxCalculator;
use Glueful\Extensions\Commerce\Customers\AddressBookRepository;
use Glueful\Extensions\Commerce\Customers\AddressBookService;
use Glueful\Extensions\Commerce\Discounts\DiscountRepository;
use Glueful\Extensions\Commerce\Discounts\DiscountService;
use Glueful\Extensions\Commerce\Http\Admin\AdminAddonController;
use Glueful\Extensions\Commerce\Http\Admin\AdminAttributeController;
use Glueful\Extensions\Commerce\Http\Admin\AdminCategoryController;
use Glueful\Extensions\Commerce\Http\Admin\AdminDiscountController;
use Glueful\Extensions\Commerce\Http\Admin\AdminDownloadController;
use Glueful\Extensions\Commerce\Http\Admin\AdminMediaController;
use Glueful\Extensions\Commerce\Http\Admin\AdminOrderDraftController;
use Glueful\Extensions\Commerce\Http\Admin\AdminShippingClassController;
use Glueful\Extensions\Commerce\Http\Admin\AdminShippingZoneController;
use Glueful\Extensions\Commerce\Http\Admin\AdminStockLocationController;
use Glueful\Extensions\Commerce\Http\Admin\AdminTagController;
use Glueful\Extensions\Commerce\Http\Admin\AdminTaxRateController;
use Glueful\Extensions\Commerce\Http\Storefront\AccountAddressController;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationRepository;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationResolver;
use Glueful\Extensions\Commerce\Inventory\Locations\StockLocationService;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Marketplace\SellerLifecycleEventRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerMembershipRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerRepository;
use Glueful\Extensions\Commerce\Marketplace\SellerService;
use Glueful\Extensions\Commerce\Orders\DraftCleanupService;
use Glueful\Extensions\Commerce\Orders\DraftOrderService;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Orders\PurchasableLineResolver;
use Glueful\Extensions\Commerce\Pricing\PricingEngine;
use Glueful\Extensions\Commerce\Pricing\TaxQuote;
use Glueful\Extensions\Commerce\Shipping\ShippingClassRepository;
use Glueful\Extensions\Commerce\Shipping\ShippingClassService;
use Glueful\Extensions\Commerce\Shipping\ShippingZoneRepository;
use Glueful\Extensions\Commerce\Shipping\ShippingZoneService;
use Glueful\Extensions\Commerce\Tax\TaxRateRepository;
use Glueful\Extensions\Commerce\Tax\TaxRateService;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Mass-assignment guard for every admin/storefront write that receives the RAW
 * JSON body (`$this->input($request)`): a body carrying the row's identity
 * (`id`, `uuid`, `tenant_uuid`), its owning-resource key, or bookkeeping columns
 * must never move, re-key, or re-own the stored row, and an unknown key must be
 * ignored rather than reaching the database as a 500. Supported relationship
 * edits (e.g. category re-parenting) must keep working with their validation.
 */
final class RawBodyIdentityColumnsTest extends CommerceTestCase
{
    private const OTHER_TENANT = 'tenantOTHER1';
    private const HOSTILE_UUID = 'hostile00001';

    // -----------------------------------------------------------------
    // Tags
    // -----------------------------------------------------------------

    public function testTagRenameKeepsIdentity(): void
    {
        $tag = $this->tagService()->create($this->context, ['slug' => 'summer', 'name' => 'Summer']);
        $before = $this->row('commerce_tags', (string) $tag['uuid']);

        $response = (new AdminTagController($this->context, $this->tagService()))
            ->update($this->jsonRequest('PATCH', ['name' => 'Renamed'] + $this->hostile()), (string) $tag['uuid']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_tags', $before, ['name' => 'Renamed']);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => (new AdminTagController($this->context, $this->tagService()))
                ->update($r, (string) $tag['uuid']),
            ['name' => 'Again']
        );
    }

    // -----------------------------------------------------------------
    // Add-ons
    // -----------------------------------------------------------------

    public function testAddonUpdateKeepsIdentityAndProduct(): void
    {
        $this->seedProduct('prodaddon001');
        $this->seedProduct('prodaddon002');
        $addon = $this->addonService()->create($this->context, 'prodaddon001', [
            'name' => 'Gift wrap',
            'field_type' => 'checkbox',
            'price_delta' => 100,
        ]);
        $before = $this->row('commerce_product_addons', (string) $addon['uuid']);

        $response = (new AdminAddonController($this->context, $this->addonService()))->update(
            $this->jsonRequest('PATCH', ['name' => 'Wrap'] + $this->hostile(['product_uuid' => 'prodaddon002'])),
            (string) $addon['uuid']
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_product_addons', $before, ['name' => 'Wrap'], ['product_uuid']);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => (new AdminAddonController($this->context, $this->addonService()))
                ->update($r, (string) $addon['uuid']),
            ['name' => 'Wrap 2']
        );
    }

    // -----------------------------------------------------------------
    // Media
    // -----------------------------------------------------------------

    public function testMediaUpdateKeepsIdentityProductAndBlob(): void
    {
        $this->seedProduct('prodmedia001');
        $this->seedProduct('prodmedia002');
        $this->connection->table('commerce_product_media')->insert([
            'uuid' => 'media0000001',
            'tenant_uuid' => '',
            'product_uuid' => 'prodmedia001',
            'blob_uuid' => 'blob00000001',
            'role' => 'gallery',
            'position' => 0,
        ]);
        $before = $this->row('commerce_product_media', 'media0000001');

        $response = (new AdminMediaController($this->context, $this->mediaService()))->update(
            $this->jsonRequest('PATCH', ['alt' => 'A photo'] + $this->hostile([
                'product_uuid' => 'prodmedia002',
                'blob_uuid' => 'blob00000099',
                'variant_uuid' => 'variant00099',
            ])),
            'media0000001'
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld(
            'commerce_product_media',
            $before,
            ['alt' => 'A photo'],
            ['product_uuid', 'blob_uuid', 'variant_uuid']
        );
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => (new AdminMediaController($this->context, $this->mediaService()))
                ->update($r, 'media0000001'),
            ['alt' => 'Another']
        );
    }

    // -----------------------------------------------------------------
    // Tax rates
    // -----------------------------------------------------------------

    public function testTaxRateUpdateKeepsIdentity(): void
    {
        $rate = $this->taxRateService()->create($this->context, [
            'country' => 'US',
            'rate_bps' => 500,
            'label' => 'Sales tax',
        ]);
        $before = $this->row('commerce_tax_rates', (string) $rate['uuid']);

        $response = (new AdminTaxRateController($this->context, $this->taxRateService()))->update(
            $this->jsonRequest('PATCH', ['label' => 'State tax'] + $this->hostile()),
            (string) $rate['uuid']
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_tax_rates', $before, ['label' => 'State tax']);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => (new AdminTaxRateController($this->context, $this->taxRateService()))
                ->update($r, (string) $rate['uuid']),
            ['label' => 'Again']
        );
    }

    // -----------------------------------------------------------------
    // Downloads
    // -----------------------------------------------------------------

    public function testDownloadUpdateKeepsIdentityVariantAndBlob(): void
    {
        $this->seedProduct('proddl000001', 'digital');
        $this->seedVariant('vardl0000001', 'proddl000001');
        $this->seedVariant('vardl0000002', 'proddl000001');
        $this->connection->table('commerce_downloads')->insert([
            'uuid' => 'download0001',
            'tenant_uuid' => '',
            'variant_uuid' => 'vardl0000001',
            'blob_uuid' => 'blob00000001',
            'name' => 'File.zip',
            'position' => 0,
            'status' => 'active',
        ]);
        $before = $this->row('commerce_downloads', 'download0001');

        $response = (new AdminDownloadController($this->context, $this->downloadService()))->update(
            $this->jsonRequest('PATCH', ['name' => 'Renamed.zip'] + $this->hostile([
                'variant_uuid' => 'vardl0000002',
                'blob_uuid' => 'blob00000099',
            ])),
            'download0001'
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld(
            'commerce_downloads',
            $before,
            ['name' => 'Renamed.zip'],
            ['variant_uuid', 'blob_uuid']
        );
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => (new AdminDownloadController($this->context, $this->downloadService()))
                ->update($r, 'download0001'),
            ['name' => 'Again.zip']
        );
    }

    // -----------------------------------------------------------------
    // Categories (parent_uuid is a SUPPORTED relationship edit)
    // -----------------------------------------------------------------

    public function testCategoryUpdateKeepsIdentity(): void
    {
        $category = $this->categoryService()->create($this->context, ['slug' => 'shoes', 'name' => 'Shoes']);
        $before = $this->row('commerce_categories', (string) $category['uuid']);

        $response = $this->categoryController()->update(
            $this->jsonRequest('PATCH', ['name' => 'Footwear'] + $this->hostile()),
            (string) $category['uuid']
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_categories', $before, ['name' => 'Footwear']);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => $this->categoryController()->update($r, (string) $category['uuid']),
            ['name' => 'Again']
        );
    }

    public function testCategoryReparentingStillWorksAndIsStillValidated(): void
    {
        $parent = $this->categoryService()->create($this->context, ['slug' => 'apparel', 'name' => 'Apparel']);
        $child = $this->categoryService()->create($this->context, ['slug' => 'shirts', 'name' => 'Shirts']);
        $foreign = $this->categoryService(self::OTHER_TENANT)
            ->create($this->context, ['slug' => 'foreign', 'name' => 'Foreign']);

        $ok = $this->categoryController()->update(
            $this->jsonRequest('PATCH', ['parent_uuid' => (string) $parent['uuid']]),
            (string) $child['uuid']
        );
        self::assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
        self::assertSame(
            (string) $parent['uuid'],
            $this->row('commerce_categories', (string) $child['uuid'])['parent_uuid']
        );

        $missing = $this->categoryController()->update(
            $this->jsonRequest('PATCH', ['parent_uuid' => 'nosuchcat001']),
            (string) $child['uuid']
        );
        self::assertSame(422, $missing->getStatusCode());

        $crossTenant = $this->categoryController()->update(
            $this->jsonRequest('PATCH', ['parent_uuid' => (string) $foreign['uuid']]),
            (string) $child['uuid']
        );
        self::assertSame(422, $crossTenant->getStatusCode());

        $unparent = $this->categoryController()->update(
            $this->jsonRequest('PATCH', ['parent_uuid' => null]),
            (string) $child['uuid']
        );
        self::assertSame(200, $unparent->getStatusCode(), (string) $unparent->getContent());
        self::assertNull($this->row('commerce_categories', (string) $child['uuid'])['parent_uuid']);
    }

    // -----------------------------------------------------------------
    // Shipping classes, zones, zone methods
    // -----------------------------------------------------------------

    public function testShippingClassUpdateKeepsIdentity(): void
    {
        $class = $this->shippingClassService()->create($this->context, ['slug' => 'bulky', 'name' => 'Bulky']);
        $before = $this->row('commerce_shipping_classes', (string) $class['uuid']);

        $response = (new AdminShippingClassController($this->context, $this->shippingClassService()))->update(
            $this->jsonRequest('PATCH', ['name' => 'Oversize'] + $this->hostile()),
            (string) $class['uuid']
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_shipping_classes', $before, ['name' => 'Oversize']);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => (new AdminShippingClassController(
                $this->context,
                $this->shippingClassService()
            ))->update($r, (string) $class['uuid']),
            ['name' => 'Again']
        );
    }

    public function testShippingZoneUpdateKeepsIdentity(): void
    {
        $zone = $this->zoneService()->create($this->context, ['name' => 'Domestic']);
        $before = $this->row('commerce_shipping_zones', (string) $zone['uuid']);

        $response = $this->zoneController()->update(
            $this->jsonRequest('PATCH', ['name' => 'Home'] + $this->hostile()),
            (string) $zone['uuid']
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_shipping_zones', $before, ['name' => 'Home']);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => $this->zoneController()->update($r, (string) $zone['uuid']),
            ['name' => 'Again']
        );
    }

    public function testShippingZoneMethodUpdateKeepsIdentityAndZone(): void
    {
        $zone = $this->zoneService()->create($this->context, ['name' => 'Domestic']);
        $otherZone = $this->zoneService()->create($this->context, ['name' => 'Abroad']);
        $method = $this->zoneService()->createMethod($this->context, (string) $zone['uuid'], [
            'kind' => 'flat',
            'label' => 'Standard',
            'config' => ['amount' => 500],
        ]);
        $before = $this->row('commerce_shipping_methods', (string) $method['uuid']);

        $response = $this->zoneController()->updateMethod(
            $this->jsonRequest('PATCH', ['label' => 'Express'] + $this->hostile([
                'zone_uuid' => (string) $otherZone['uuid'],
                'kind' => 'free_over',
            ])),
            (string) $method['uuid']
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_shipping_methods', $before, ['label' => 'Express'], ['zone_uuid', 'kind']);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => $this->zoneController()->updateMethod($r, (string) $method['uuid']),
            ['label' => 'Again']
        );
    }

    // -----------------------------------------------------------------
    // Attributes and attribute values
    // -----------------------------------------------------------------

    public function testAttributeUpdateKeepsIdentity(): void
    {
        $attribute = $this->attributeService()->create($this->context, ['slug' => 'color', 'name' => 'Color']);
        $before = $this->row('commerce_attributes', (string) $attribute['uuid']);

        $response = $this->attributeController()->update(
            $this->jsonRequest('PATCH', ['name' => 'Colour'] + $this->hostile()),
            (string) $attribute['uuid']
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_attributes', $before, ['name' => 'Colour']);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => $this->attributeController()->update($r, (string) $attribute['uuid']),
            ['name' => 'Again']
        );
    }

    public function testAttributeValueUpdateKeepsIdentityAndAttribute(): void
    {
        $attribute = $this->attributeService()->create($this->context, ['slug' => 'color', 'name' => 'Color']);
        $other = $this->attributeService()->create($this->context, ['slug' => 'size', 'name' => 'Size']);
        $value = $this->attributeService()->createValue(
            $this->context,
            (string) $attribute['uuid'],
            ['slug' => 'red', 'value' => 'Red']
        );
        $before = $this->row('commerce_attribute_values', (string) $value['uuid']);

        $response = $this->attributeController()->updateValue(
            $this->jsonRequest('PATCH', ['value' => 'Crimson'] + $this->hostile([
                'attribute_uuid' => (string) $other['uuid'],
            ])),
            (string) $value['uuid']
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_attribute_values', $before, ['value' => 'Crimson'], ['attribute_uuid']);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => $this->attributeController()->updateValue($r, (string) $value['uuid']),
            ['value' => 'Again']
        );
    }

    // -----------------------------------------------------------------
    // Discounts
    // -----------------------------------------------------------------

    public function testDiscountUpdateKeepsIdentityAndBookkeeping(): void
    {
        (new DiscountRepository())->insert($this->context, [
            'uuid' => 'discount0001',
            'tenant_uuid' => '',
            'code' => 'SAVE10',
            'type' => 'percentage',
            'value' => 1000,
            'usage_count' => 3,
            'status' => 'active',
        ]);
        $before = $this->row('commerce_discounts', 'discount0001');

        $response = $this->discountController()->update(
            $this->jsonRequest('PATCH', ['value' => 1500] + $this->hostile([
                'usage_count' => 0,
                'product_scope' => ['prodother001'],
            ], withDeletedAt: false)),
            'discount0001'
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld(
            'commerce_discounts',
            $before,
            ['value' => 1500],
            ['usage_count', 'product_scope']
        );
    }

    public function testDiscountUpdateIgnoresUnknownKey(): void
    {
        (new DiscountRepository())->insert($this->context, [
            'uuid' => 'discount0002',
            'tenant_uuid' => '',
            'code' => 'SAVE20',
            'type' => 'percentage',
            'value' => 2000,
            'status' => 'active',
        ]);

        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => $this->discountController()->update($r, 'discount0002'),
            ['value' => 2500]
        );
        self::assertSame(2500, (int) $this->row('commerce_discounts', 'discount0002')['value']);
    }

    public function testDiscountUpdateStillAcceptsEverySupportedField(): void
    {
        (new DiscountRepository())->insert($this->context, [
            'uuid' => 'discount0003',
            'tenant_uuid' => '',
            'code' => 'SAVE30',
            'type' => 'percentage',
            'value' => 3000,
            'status' => 'active',
        ]);

        $body = [
            'code' => 'FLAT5',
            'type' => 'fixed',
            'value' => 500,
            'min_subtotal' => 1000,
            'usage_limit' => 10,
            'once_per_buyer' => true,
            'status' => 'inactive',
            'starts_at' => '2026-01-01 00:00:00',
            'ends_at' => '2026-12-31 00:00:00',
        ];
        $response = $this->discountController()->update($this->jsonRequest('PATCH', $body), 'discount0003');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->row('commerce_discounts', 'discount0003');
        self::assertSame('FLAT5', $row['code']);
        self::assertSame('fixed', $row['type']);
        self::assertSame(500, (int) $row['value']);
        self::assertSame(1000, (int) $row['min_subtotal']);
        self::assertSame(10, (int) $row['usage_limit']);
        self::assertTrue((bool) $row['once_per_buyer']);
        self::assertSame('inactive', $row['status']);
        self::assertSame('2026-01-01 00:00:00', $row['starts_at']);
        self::assertSame('2026-12-31 00:00:00', $row['ends_at']);

        // Validation still runs on the supported fields.
        $invalid = $this->discountController()->update(
            $this->jsonRequest('PATCH', ['type' => 'bogus']),
            'discount0003'
        );
        self::assertSame(422, $invalid->getStatusCode());
    }

    // -----------------------------------------------------------------
    // Stock locations
    // -----------------------------------------------------------------

    public function testStockLocationUpdateKeepsIdentity(): void
    {
        $repository = new StockLocationRepository();
        $resolver = new StockLocationResolver($repository);
        $uuid = $resolver->defaultFor($this->context, '');
        $before = $this->row('commerce_stock_locations', $uuid);

        $controller = new AdminStockLocationController(
            $this->context,
            new StockLocationService($repository, $resolver, new SentinelTenantResolver()),
            $repository,
            new SentinelTenantResolver()
        );

        $hostile = $this->hostile([
            'status' => 'archived',
            'default_marker' => null,
            'revision' => (int) $before['revision'],
        ]);
        $response = $controller->update($this->jsonRequest('PATCH', ['name' => 'Front store'] + $hostile), $uuid);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld(
            'commerce_stock_locations',
            $before,
            ['name' => 'Front store'],
            ['status', 'default_marker'],
            checkRevision: false
        );

        $after = $this->row('commerce_stock_locations', $uuid);
        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => $controller->update($r, $uuid),
            ['name' => 'Back store', 'revision' => (int) $after['revision']]
        );
    }

    // -----------------------------------------------------------------
    // Draft orders
    // -----------------------------------------------------------------

    public function testDraftCreateIgnoresIdentityAndBookkeepingKeys(): void
    {
        $body = ['customer_name' => 'Ada'] + $this->hostile([
            'status' => 'paid',
            'order_number' => 'HACK-1',
            'grand_total' => 1,
            'draft_revision' => 77,
            'origin' => 'storefront',
            'no_such_column' => 'x',
        ]);
        $response = $this->draftController()->store($this->jsonRequest('POST', $body));

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $uuid = (string) $this->json($response)['data']['uuid'];
        self::assertNotSame(self::HOSTILE_UUID, $uuid);
        $row = $this->row('commerce_orders', $uuid);
        self::assertSame('', $row['tenant_uuid']);
        self::assertSame('draft', $row['status']);
        self::assertNull($row['order_number']);
        self::assertSame('admin', $row['origin']);
        self::assertSame(0, (int) $row['draft_revision']);
        self::assertSame('Ada', $row['customer_name']);
        $this->assertNoHostileRow('commerce_orders');
    }

    public function testDraftUpdateAndRecalculateKeepIdentity(): void
    {
        $uuid = $this->createDraft();
        $before = $this->row('commerce_orders', $uuid);
        $hostile = $this->hostile([
            'status' => 'paid',
            'order_number' => 'HACK-1',
            'grand_total' => 1,
            'draft_revision' => 77,
            'origin' => 'storefront',
        ]);

        $response = $this->draftController()->update(
            $this->jsonRequest('PATCH', ['customer_name' => 'Grace'] + $hostile),
            $uuid
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld(
            'commerce_orders',
            $before,
            ['customer_name' => 'Grace'],
            ['status', 'order_number', 'grand_total', 'origin'],
            checkRevision: false
        );

        $recalc = $this->draftController()->recalculate($this->jsonRequest('POST', $hostile), $uuid);
        self::assertSame(200, $recalc->getStatusCode(), (string) $recalc->getContent());
        $this->assertIdentityHeld(
            'commerce_orders',
            $before,
            [],
            ['status', 'order_number', 'grand_total', 'origin'],
            checkRevision: false
        );

        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => $this->draftController()->update($r, $uuid),
            ['customer_name' => 'Hopper']
        );
    }

    public function testDraftLineAddAndUpdateKeepIdentityAndOrder(): void
    {
        $this->seedProduct('proddraft001');
        $this->seedVariant('vardraft0001', 'proddraft001', 1000);
        $uuid = $this->createDraft();
        $otherDraft = $this->createDraft();

        $added = $this->draftController()->storeLine(
            $this->jsonRequest('POST', ['variant_uuid' => 'vardraft0001', 'quantity' => 1] + $this->hostile([
                'order_uuid' => $otherDraft,
                'unit_price' => 1,
                'line_total' => 1,
            ])),
            $uuid
        );
        self::assertSame(201, $added->getStatusCode(), (string) $added->getContent());
        $line = $this->connection->table('commerce_order_lines')->where('order_uuid', '=', $uuid)->first();
        self::assertNotNull($line);
        self::assertNotSame(self::HOSTILE_UUID, $line['uuid']);
        self::assertSame(1000, (int) $line['unit_price']);
        self::assertSame([], $this->connection->table('commerce_order_lines')
            ->where('order_uuid', '=', $otherDraft)->get());
        $before = $this->row('commerce_order_lines', (string) $line['uuid']);

        $updated = $this->draftController()->updateLine(
            $this->jsonRequest('PATCH', ['quantity' => 3] + $this->hostile([
                'order_uuid' => $otherDraft,
                'variant_uuid' => 'variant00099',
                'unit_price' => 1,
            ])),
            $uuid,
            (string) $line['uuid']
        );
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getContent());
        $this->assertIdentityHeld(
            'commerce_order_lines',
            $before,
            ['quantity' => 3, 'unit_price' => 1000],
            ['order_uuid', 'variant_uuid'],
            checkRevision: false
        );

        $this->assertUnknownKeyIgnored(
            fn (Request $r): HttpResponse => $this->draftController()->updateLine($r, $uuid, (string) $line['uuid']),
            ['quantity' => 2]
        );
    }

    // -----------------------------------------------------------------
    // Marketplace sellers
    // -----------------------------------------------------------------

    public function testSellerUpdateKeepsIdentity(): void
    {
        $sellers = new SellerService(
            new SellerRepository(),
            new SellerMembershipRepository(),
            new SellerLifecycleEventRepository()
        );
        $seller = $sellers->create($this->context, '', 'acme', 'Acme', null, 'owneruser001');
        $before = $this->row('commerce_sellers', (string) $seller['uuid']);

        $sellers->update(
            $this->context,
            '',
            (string) $seller['uuid'],
            ['name' => 'Acme Ltd'] + $this->hostile(['status' => 'closed'])
        );
        $this->assertIdentityHeld('commerce_sellers', $before, ['name' => 'Acme Ltd'], ['status']);

        $sellers->update($this->context, '', (string) $seller['uuid'], ['name' => 'Acme Inc', 'no_such_column' => 'x']);
        self::assertSame('Acme Inc', $this->row('commerce_sellers', (string) $seller['uuid'])['name']);
    }

    // -----------------------------------------------------------------
    // Storefront account addresses
    // -----------------------------------------------------------------

    public function testAccountAddressUpdateKeepsIdentityAndOwner(): void
    {
        $service = new AddressBookService(new AddressBookRepository(), new SentinelTenantResolver());
        $address = $service->create($this->context, 'customer0001', [
            'label' => 'Home',
            'address' => ['line1' => '1 Main St', 'country' => 'US'],
        ]);
        $before = $this->row('commerce_customer_addresses', (string) $address['uuid']);
        $controller = new AccountAddressController($this->context, $service);

        $request = $this->jsonRequest('PATCH', ['label' => 'Work'] + $this->hostile(['user_uuid' => 'customer0002']));
        $request->attributes->set('user', ['uuid' => 'customer0001']);
        $response = $controller->update($request, (string) $address['uuid']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertIdentityHeld('commerce_customer_addresses', $before, ['label' => 'Work'], ['user_uuid']);
        $this->assertUnknownKeyIgnored(
            function (Request $r) use ($controller, $address): HttpResponse {
                $r->attributes->set('user', ['uuid' => 'customer0001']);

                return $controller->update($r, (string) $address['uuid']);
            },
            ['label' => 'Cabin']
        );
    }

    // -----------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------

    /**
     * Identity, ownership and bookkeeping keys a hostile body tries to rewrite.
     *
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function hostile(array $extra = [], bool $withDeletedAt = true): array
    {
        $body = $extra + [
            'tenant_uuid' => self::OTHER_TENANT,
            'uuid' => self::HOSTILE_UUID,
            'id' => 999999,
            'created_at' => '2000-01-01 00:00:00',
            'updated_at' => '2000-01-01 00:00:00',
            'revision' => 4242,
        ];

        // Off where the table has no such column, so a still-vulnerable path shows
        // the identity rewrite itself rather than failing first on the unknown column.
        return $withDeletedAt ? $body + ['deleted_at' => '2000-01-01 00:00:00'] : $body;
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,mixed> $expectedChanges
     * @param list<string> $unchangedKeys extra columns (owning key, bookkeeping) that must not move
     */
    private function assertIdentityHeld(
        string $table,
        array $before,
        array $expectedChanges,
        array $unchangedKeys = [],
        bool $checkRevision = true
    ): void {
        $after = $this->connection->table($table)->where('uuid', '=', (string) $before['uuid'])->first();
        self::assertNotNull($after, "{$table} row was re-keyed away from its uuid");
        self::assertSame((string) $before['id'], (string) $after['id'], "{$table}.id moved");

        $keys = array_merge(['tenant_uuid', 'created_at'], $unchangedKeys);
        if ($checkRevision) {
            $keys[] = 'revision';
        }
        foreach ($keys as $key) {
            if (!array_key_exists($key, $before)) {
                continue;
            }
            if ($key === 'revision') {
                self::assertNotSame(4242, (int) $after[$key], "{$table}.revision was written from the body");
                continue;
            }
            self::assertSame($before[$key], $after[$key], "{$table}.{$key} was written from the body");
        }
        if (array_key_exists('tenant_uuid', $after)) {
            self::assertSame('', $after['tenant_uuid'], "{$table} row left tenant ''");
        }
        foreach ($expectedChanges as $key => $value) {
            self::assertSame(
                is_int($value) ? $value : (string) $value,
                is_int($value) ? (int) $after[$key] : (string) $after[$key],
                "{$table}.{$key} supported edit did not apply"
            );
        }

        $this->assertNoHostileRow($table);
    }

    private function assertNoHostileRow(string $table): void
    {
        self::assertNull(
            $this->connection->table($table)->where('uuid', '=', self::HOSTILE_UUID)->first(),
            "{$table} gained a row keyed by the body's uuid"
        );
        $columns = array_keys($this->connection->table($table)->first() ?? []);
        if (in_array('tenant_uuid', $columns, true)) {
            self::assertNull(
                $this->connection->table($table)->where('tenant_uuid', '=', self::OTHER_TENANT)->first(),
                "{$table} gained a row in the body's tenant"
            );
        }
    }

    /**
     * @param callable(Request): HttpResponse $call
     * @param array<string,mixed> $validBody
     */
    private function assertUnknownKeyIgnored(callable $call, array $validBody): void
    {
        $response = $call($this->jsonRequest('PATCH', $validBody + ['no_such_column' => 'x']));
        self::assertLessThan(
            300,
            $response->getStatusCode(),
            'unknown body key must be ignored: ' . (string) $response->getContent()
        );
    }

    /** @return array<string,mixed> */
    private function row(string $table, string $uuid): array
    {
        $row = $this->connection->table($table)->where('uuid', '=', $uuid)->first();
        self::assertNotNull($row, "{$table} row {$uuid} not found");

        return $row;
    }

    /** @param array<string,mixed> $body */
    private function jsonRequest(string $method, array $body): Request
    {
        return Request::create(
            '/x',
            $method,
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }

    /** @return array<string,mixed> */
    private function json(HttpResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function seedProduct(string $uuid, string $type = 'physical'): void
    {
        $this->connection->table('commerce_products')->insert([
            'uuid' => $uuid,
            'tenant_uuid' => '',
            'slug' => strtolower($uuid),
            'name' => $uuid,
            'type' => $type,
            'status' => 'active',
        ]);
    }

    private function seedVariant(string $uuid, string $productUuid, int $price = 500): void
    {
        $this->connection->table('commerce_variants')->insert([
            'uuid' => $uuid,
            'tenant_uuid' => '',
            'product_uuid' => $productUuid,
            'sku' => $uuid,
            'option_values' => '[]',
            'price' => $price,
            'currency' => 'USD',
            'status' => 'active',
        ]);
    }

    private function createDraft(): string
    {
        $response = $this->draftController()->store($this->jsonRequest('POST', []));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return (string) $this->json($response)['data']['uuid'];
    }

    private function tenant(string $tenant): CurrentTenantResolver
    {
        if ($tenant === '') {
            return new SentinelTenantResolver();
        }

        return new class ($tenant) implements CurrentTenantResolver {
            public function __construct(private string $tenant)
            {
            }

            public function tenantUuid(ApplicationContext $context): string
            {
                return $this->tenant;
            }
        };
    }

    private function tagService(): TagService
    {
        return new TagService(new TagRepository(), new ProductRepository(), new SentinelTenantResolver());
    }

    private function addonService(): AddonService
    {
        return new AddonService(new AddonRepository(), new ProductRepository(), new SentinelTenantResolver());
    }

    private function mediaService(): ProductMediaService
    {
        return new ProductMediaService(
            new ProductRepository(),
            new VariantRepository(),
            new ProductMediaRepository(),
            new SentinelTenantResolver()
        );
    }

    private function taxRateService(): TaxRateService
    {
        return new TaxRateService(new TaxRateRepository(), new SentinelTenantResolver());
    }

    private function downloadService(): DownloadService
    {
        return new DownloadService(
            new ProductRepository(),
            new VariantRepository(),
            new DownloadRepository(),
            new SentinelTenantResolver()
        );
    }

    private function categoryService(string $tenant = ''): CategoryService
    {
        return new CategoryService(new CategoryRepository(), new ProductRepository(), $this->tenant($tenant));
    }

    private function categoryController(): AdminCategoryController
    {
        return new AdminCategoryController($this->context, $this->categoryService());
    }

    private function shippingClassService(): ShippingClassService
    {
        return new ShippingClassService(new ShippingClassRepository(), new SentinelTenantResolver());
    }

    private function zoneService(): ShippingZoneService
    {
        return new ShippingZoneService(
            new ShippingZoneRepository(),
            new ShippingClassRepository(),
            new SentinelTenantResolver()
        );
    }

    private function zoneController(): AdminShippingZoneController
    {
        return new AdminShippingZoneController($this->context, $this->zoneService());
    }

    private function attributeService(): AttributeService
    {
        return new AttributeService(new AttributeRepository(), new ProductRepository(), new SentinelTenantResolver());
    }

    private function attributeController(): AdminAttributeController
    {
        return new AdminAttributeController($this->context, $this->attributeService());
    }

    private function discountController(): AdminDiscountController
    {
        $tenants = new SentinelTenantResolver();

        return new AdminDiscountController(
            $this->context,
            new DiscountRepository(),
            $tenants,
            new DiscountService(new DiscountRepository(), $tenants)
        );
    }

    private function draftController(): AdminOrderDraftController
    {
        $tenants = new SentinelTenantResolver();
        $discounts = new DiscountRepository();

        return new AdminOrderDraftController($this->context, new DraftOrderService(
            new OrderRepository(),
            new PurchasableLineResolver(
                new VariantRepository(),
                new ProductRepository(),
                new AddonRepository(),
                new ShippingClassRepository()
            ),
            new PricingEngine(),
            new class implements ShippingRateProvider {
                public function quote(ApplicationContext $context, array $lines, array $shippingAddress): array
                {
                    return [];
                }
            },
            new class implements TaxCalculator {
                public function quote(ApplicationContext $context, int $taxableAmount, array $shippingAddress): TaxQuote
                {
                    return new TaxQuote(0);
                }
            },
            $discounts,
            new DiscountService($discounts, $tenants),
            new DraftCleanupService(new OrderRepository(), $tenants),
            $tenants,
            new MarketplaceMode()
        ));
    }
}
