<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Marketplace;

use Glueful\Database\Connection;
use Glueful\Extensions\Commerce\Catalog\ProductRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;
use Glueful\Extensions\Commerce\Tests\Support\ServerRaceLane;
use Glueful\Http\Exceptions\Client\NotFoundException;

/**
 * A seller variant patch racing a seller reassignment, on a real server (PostgreSQL or MySQL;
 * skipped on SQLite). The parent moves the product from seller A to seller B inside an open
 * transaction holding the product-row lock, as SellerAttributionService does. A child process
 * runs seller A's patch, which must block on that lock. When the parent commits, the child sees
 * seller B on its post-lock re-read and answers 404, writing nothing.
 *
 * An ownership check made before the lock would read seller A (the move is not committed yet),
 * wait for the lock, then write: this test fails if the check moves before the lock.
 */
final class SellerVariantReassignmentRaceTest extends CommerceTestCase
{
    use ServerRaceLane;

    private const FIXTURE = __DIR__ . '/fixtures/seller_variant_patch_child.php';
    private const TENANT = 'svrace000001';
    private const SELLER_A = 'svraceSellA1';
    private const SELLER_B = 'svraceSellB1';
    private const PRODUCT = 'svraceProd01';
    private const VARIANT = 'svraceVar001';

    public function testAPatchWaitingOnAReassignmentSeesTheNewOwnerAndWritesNothing(): void
    {
        $server = ServerLane::migratedConnection();
        $this->purge($server);

        try {
            $this->seed($server);
            $context = $this->laneContext($server);
            $parentSession = ServerLane::sessionId($server);

            $manager = $server->getTransactionManager();
            $manager->begin();
            try {
                $claimed = (new ProductRepository())->claimCatalogRevision($context, self::TENANT, self::PRODUCT);
                self::assertTrue($claimed);
                $server->table('commerce_products')
                    ->where('uuid', '=', self::PRODUCT)
                    ->update(['seller_uuid' => self::SELLER_B]);

                $child = $this->launchRaceChild(self::FIXTURE, $this->laneConfig(), 'patch', [
                    'tenant' => self::TENANT,
                    'seller' => self::SELLER_A,
                    'variant' => self::VARIANT,
                    'changes' => ['cost_price' => 999, 'barcode' => 'RACE-1'],
                ]);
                $this->awaitRaceChildSignal($child, static fn (array $report): bool => true);
                self::assertSame(
                    1,
                    ServerLane::awaitSessionsBlockedBy($server, [$parentSession], 1),
                    "seller A's patch must be waiting on the product-row lock the reassignment holds"
                );

                $manager->commit();
            } catch (\Throwable $e) {
                if ($manager->getTransactionLevel() > 0) {
                    $manager->rollback();
                }
                throw $e;
            }

            $result = $this->collectRaceChild($child);
            self::assertFalse($result['ok'], 'the patch must not succeed: ' . json_encode($result));
            self::assertSame(NotFoundException::class, $result['exceptionClass']);

            $variant = $server->table('commerce_variants')->where('uuid', '=', self::VARIANT)->first();
            self::assertIsArray($variant);
            self::assertNull($variant['cost_price']);
            self::assertNull($variant['barcode']);
        } finally {
            $this->purge($server);
        }
    }

    private function seed(Connection $server): void
    {
        $server->table('commerce_products')->insert([
            'uuid' => self::PRODUCT,
            'tenant_uuid' => self::TENANT,
            'seller_uuid' => self::SELLER_A,
            'slug' => 'svrace-product',
            'name' => 'Race product',
            'type' => 'physical',
            'status' => 'active',
        ]);
        $server->table('commerce_variants')->insert([
            'uuid' => self::VARIANT,
            'tenant_uuid' => self::TENANT,
            'product_uuid' => self::PRODUCT,
            'sku' => 'SVRACE-1',
            'option_values' => '{}',
            'price' => 1000,
            'currency' => 'USD',
        ]);
    }

    /** Hard delete: the query builder soft-deletes tables with a `deleted_at` column. */
    private function purge(Connection $server): void
    {
        foreach (['commerce_variants', 'commerce_products'] as $table) {
            $server->getPDO()->prepare("DELETE FROM {$table} WHERE tenant_uuid = ?")->execute([self::TENANT]);
        }
    }
}
