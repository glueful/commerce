<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Http\Storefront;

use Glueful\Extensions\Commerce\Http\Storefront\StorefrontCartProjection;
use PHPUnit\Framework\TestCase;

final class StorefrontCartProjectionTest extends TestCase
{
    public function testALineKeepsItsPublicFieldsAndCleansItsAddons(): void
    {
        $line = StorefrontCartProjection::line([
            'line_uuid' => 'line00000001',
            'unit_price' => 1150,
            'quantity' => 2,
            'addons' => [[
                'addon_uuid' => 'addon0000001',
                'name' => 'Colour',
                'field_type' => 'select',
                'choice_key' => 'red',
                'choice_label' => 'Red',
                'price_delta' => 150,
            ]],
            'commission_kind' => 'percent',
            'commission_bps' => 1000,
            'commission_fixed' => null,
        ]);

        self::assertSame(['line_uuid', 'unit_price', 'quantity', 'addons'], array_keys($line));
        self::assertSame(
            [['name' => 'Colour', 'field_type' => 'select', 'choice_label' => 'Red', 'price_delta' => 150]],
            $line['addons']
        );
    }

    public function testAnUnknownLineKeyIsNeverPassedThrough(): void
    {
        $line = StorefrontCartProjection::line(['sku' => 'SKU-1', 'unit_cost' => 400, 'seller_uuid' => 'seller000001']);

        self::assertSame(['sku' => 'SKU-1'], $line);
    }

    public function testCostFieldsAreNeverPassedThrough(): void
    {
        // Forward guard: if cost data ever rides the priced-line snapshot, the storefront must
        // never see it, whichever name it arrives under.
        $line = StorefrontCartProjection::line([
            'sku' => 'SKU-1',
            'unit_price' => 1000,
            'unit_cost' => 400,
            'cost_price' => 400,
            'barcode' => '012345678905',
        ]);

        self::assertSame(['sku' => 'SKU-1', 'unit_price' => 1000], $line);
        self::assertNotContains('unit_cost', StorefrontCartProjection::LINE_FIELDS);
        self::assertNotContains('cost_price', StorefrontCartProjection::LINE_FIELDS);
    }

    public function testTheCartDropsItsInternalColumns(): void
    {
        $cart = StorefrontCartProjection::cart([
            'id' => 7,
            'uuid' => 'cart00000001',
            'tenant_uuid' => 'tenant000001',
            'token_hash' => str_repeat('a', 64),
            'status' => 'active',
        ]);

        self::assertSame(['uuid' => 'cart00000001', 'status' => 'active'], $cart);
    }
}
