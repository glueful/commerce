<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Admin;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\DTOs\VariantLookupQuery;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Orders\DraftLineEligibility;
use Glueful\Extensions\Commerce\Tenancy\SentinelTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * Admin scan lookup (cost/barcode/write-off Task 10, design spec §5.6):
 * `GET /commerce/admin/variants/lookup?code=` resolves a scanned code for a walk-in sale.
 *
 *  1. exact, case-sensitive `barcode` match within the tenant (a list, at most
 *     {@see VariantRepository::BARCODE_LOOKUP_LIMIT}: barcodes are not unique, so two sellers
 *     sharing one GTIN both come back and the till chooses);
 *  2. only when no barcode matched, exact, case-sensitive `sku` match (a shelf label printing
 *     the SKU);
 *  3. `{matched_on: 'barcode'|'sku'|null, items: [...]}`; a miss is a 200 with no items.
 *
 * Variants of tombstoned (deleted) products are not matches, as on the admin product list.
 * Archived products and inactive variants ARE returned, marked ineligible, so the till says
 * "this item is archived" rather than "unknown code".
 *
 * Each item is a CLOSED projection: never `cost_price` (a till is not a margin screen), and
 * never the raw row. Eligibility comes from {@see DraftLineEligibility}, composed exactly as
 * the admin product list composes it (one order-level marketplace decision, one batched
 * buyer-availability read, and the shared {@see DraftLineEligibility::sellable()} rule), so an
 * archived product or a non-active variant is reported `unavailable` here, on the product list,
 * and by the draft line endpoint alike. The lookup differs only in seeing the variant, so it
 * also applies the variant half of that rule.
 */
final class AdminVariantLookupController
{
    public function __construct(
        private ApplicationContext $context,
        private ?VariantRepository $variants = null,
        private ?ProductRepository $products = null,
        private ?StockRepository $stock = null,
        private ?CurrentTenantResolver $tenants = null,
        private ?MarketplaceMode $marketplace = null,
    ) {
        $this->variants ??= app($context, VariantRepository::class);
        $this->products ??= app($context, ProductRepository::class);
        $this->stock ??= new StockRepository();
        $this->tenants ??= container($context)->has(CurrentTenantResolver::class)
            ? container($context)->get(CurrentTenantResolver::class)
            : new SentinelTenantResolver();
        $this->marketplace ??= new MarketplaceMode();
    }

    #[ApiOperation(
        summary: 'Look up variants by a scanned code',
        description: 'Exact, case-sensitive barcode match within the tenant (at most 50 items); when no '
            . 'barcode matches, exact, case-sensitive SKU match. '
            . 'Returns `matched_on` (`barcode`, `sku` or null) and `items`; a miss is 200 with no items. '
            . 'Each item is `{variant_uuid, product_uuid, product_name, product_status, sku, barcode, '
            . 'option_values, price, currency, status, quantity, admin_draft_eligible, '
            . 'admin_draft_ineligible_reason}`; `option_values` is the variant\'s option map (e.g. '
            . '`{"Size":"M","Colour":"Blue"}`), `{}` when it has none; `quantity` is null for untracked '
            . 'stock. Variants of deleted products are not matched. Archived products and '
            . 'inactive variants are included but ineligible (`unavailable`). Items never include cost.',
        tags: ['Commerce Admin']
    )]
    #[ApiResponse(200, description: 'Lookup result')]
    #[ApiResponse(422, description: 'Validation failed')]
    public function lookup(VariantLookupQuery $query, Request $request): Response
    {
        $tenant = $this->tenants->tenantUuid($this->context);

        $items = $this->project($tenant, $this->variants->findByBarcode($this->context, $tenant, $query->code));
        $matchedOn = $items === [] ? null : 'barcode';

        if ($items === []) {
            $bySku = $this->variants->findBySku($this->context, $tenant, $query->code);
            // Exact, like the barcode match: MySQL's collation would also find a SKU differing
            // only in case.
            if ($bySku !== null && (string) $bySku['sku'] !== $query->code) {
                $bySku = null;
            }
            $items = $bySku === null ? [] : $this->project($tenant, [$bySku]);
            $matchedOn = $items === [] ? null : 'sku';
        }

        return Response::success(['matched_on' => $matchedOn, 'items' => $items], 'Lookup complete');
    }

    /**
     * @param list<array<string,mixed>> $variants
     * @return list<array<string,mixed>>
     */
    private function project(string $tenant, array $variants): array
    {
        if ($variants === []) {
            return [];
        }

        $products = [];
        foreach ($variants as $variant) {
            $productUuid = (string) $variant['product_uuid'];
            if (!array_key_exists($productUuid, $products)) {
                $products[$productUuid] = $this->products->findLiveByUuid($this->context, $tenant, $productUuid);
            }
        }
        $products = array_filter($products, static fn (?array $row): bool => $row !== null);
        if ($products === []) {
            return [];
        }

        $installed = $this->marketplace->installEnabled($this->context);
        $partitioning = $installed && $this->marketplace->activeFor($this->context, $tenant);
        $available = $installed
            ? $this->products->buyerAvailableUuids($this->context, $tenant, array_keys($products))
            : null;

        $items = [];
        foreach ($variants as $variant) {
            $product = $products[(string) $variant['product_uuid']] ?? null;
            if ($product === null) {
                continue;
            }

            $items[] = $this->item($tenant, $variant, $product, $available, $partitioning);
        }

        return $items;
    }

    /**
     * @param array<string,mixed> $variant
     * @param array<string,mixed> $product
     * @param array<string,true>|null $available null = every live product is buyer-available
     * @return array<string,mixed>
     */
    private function item(string $tenant, array $variant, array $product, ?array $available, bool $partitioning): array
    {
        $variantUuid = (string) $variant['uuid'];
        $productUuid = (string) $product['uuid'];
        $productStatus = (string) ($product['status'] ?? '');
        $variantStatus = (string) ($variant['status'] ?? '');

        $buyerAvailable = $available === null || isset($available[$productUuid]);
        $reason = DraftLineEligibility::forVariantRow($variant, $product, $buyerAvailable, $partitioning);

        $tracked = $this->stock->trackedState($this->context, $tenant, $variantUuid);

        return [
            'variant_uuid' => $variantUuid,
            'product_uuid' => $productUuid,
            'product_name' => (string) ($product['name'] ?? ''),
            'product_status' => $productStatus,
            'sku' => (string) $variant['sku'],
            'barcode' => isset($variant['barcode']) ? (string) $variant['barcode'] : null,
            'option_values' => $this->optionValues($variant['option_values'] ?? null),
            'price' => (int) $variant['price'],
            'currency' => (string) $variant['currency'],
            'status' => $variantStatus,
            // Untracked (or no stock row): unknown, never a fabricated 0 that reads as "sold out".
            'quantity' => $tracked === true ? $this->stock->quantity($this->context, $tenant, $variantUuid) : null,
            'admin_draft_eligible' => $reason === null,
            'admin_draft_ineligible_reason' => $reason,
        ];
    }

    /**
     * The variant's option map, already JSON-decoded by {@see VariantRepository}. An empty map is
     * a `stdClass` so it serialises as `{}`, never `[]`: the field is always a JSON object.
     *
     * @return array<string,mixed>|stdClass
     */
    private function optionValues(mixed $raw): array|stdClass
    {
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
        }

        return is_array($raw) && $raw !== [] ? $raw : new stdClass();
    }
}
