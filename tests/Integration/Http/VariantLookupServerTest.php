<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Http;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Catalog\CatalogService;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Catalog\VariantRepository;
use Glueful\Extensions\Commerce\Http\Admin\AdminVariantLookupController;
use Glueful\Extensions\Commerce\Http\DTOs\VariantLookupQuery;
use Glueful\Extensions\Commerce\Inventory\StockRepository;
use Glueful\Extensions\Commerce\Marketplace\MarketplaceMode;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The scan lookup's exact-match rule on a real server. MySQL's default collations compare
 * case-insensitively, so without the explicit exact checks a scan of `ABC-123` would return
 * the variant whose barcode is `AbC-123` (and likewise for the SKU fallback). The SQLite lane
 * compares case-sensitively already, so only this lane proves the rule.
 */
final class VariantLookupServerTest extends TestCase
{
    private Connection $connection;
    private ApplicationContext $context;
    private string $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        ServerLane::requireDriver();
        $this->connection = ServerLane::migratedConnection();
        $this->context = ServerLane::context($this->connection);
        $this->tenant = bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            ServerLane::purgeStockTenant($this->connection, $this->tenant);
            $pdo = $this->connection->getPDO();
            foreach (['commerce_variants', 'commerce_products'] as $table) {
                $pdo->prepare("DELETE FROM {$table} WHERE tenant_uuid = ?")->execute([$this->tenant]);
            }
        }
        parent::tearDown();
    }

    public function testBarcodeAndSkuMatchesAreCaseSensitive(): void
    {
        $this->seedVariant('case-barcode', 'CASE-SKU-1', 'AbC-123');
        $this->seedVariant('case-sku', 'Shelf-Case', null);

        self::assertSame(
            [],
            (new VariantRepository())->findByBarcode($this->context, $this->tenant, 'ABC-123')
        );
        self::assertSame(['matched_on' => null, 'items' => []], $this->lookup('ABC-123'));
        self::assertSame(['matched_on' => null, 'items' => []], $this->lookup('SHELF-CASE'));
        self::assertSame('barcode', $this->lookup('AbC-123')['matched_on']);
        self::assertSame('sku', $this->lookup('Shelf-Case')['matched_on']);
    }

    /** @return array<string,mixed> the response `data` */
    private function lookup(string $code): array
    {
        $controller = new AdminVariantLookupController(
            $this->context,
            new VariantRepository(),
            new ProductRepository(),
            new StockRepository(),
            $this->tenants(),
            new MarketplaceMode()
        );
        $response = $controller->lookup(new VariantLookupQuery($code), Request::create('/'));
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);

        return $body['data'];
    }

    private function seedVariant(string $slug, string $sku, ?string $barcode): void
    {
        (new CatalogService(
            new ProductRepository(),
            new VariantRepository(),
            $this->tenants(),
            new StockRepository()
        ))->createProduct($this->context, [
            'slug' => $slug,
            'name' => $slug,
            'type' => 'physical',
            'status' => 'active',
            'variants' => [[
                'sku' => $sku,
                'option_values' => [],
                'price' => 1000,
                'currency' => 'USD',
                'barcode' => $barcode,
            ]],
        ]);
    }

    private function tenants(): CurrentTenantResolver
    {
        return new class ($this->tenant) implements CurrentTenantResolver {
            public function __construct(private string $tenant)
            {
            }

            public function tenantUuid(ApplicationContext $context): string
            {
                return $this->tenant;
            }
        };
    }
}
