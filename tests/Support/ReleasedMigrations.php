<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

/**
 * The migrations Commerce has released (v1.0.0 through v1.17.0), with the SHA-256 of each file
 * exactly as it shipped (001–023 taken from commit d63212f, identical to tag v1.14.0; 024 from
 * tag v1.15.0; 025 as shipped in v1.17.0).
 *
 * The framework's schema readiness compares the checksum in each install's `migrations` receipt
 * with the SHA-256 of the shipped file; any difference makes Commerce Divergent (migrate:verify
 * exits 1, extensions:enable fails at verify-readiness) and there is no supported repair. So a
 * released migration file must never change by a single byte: a schema fix goes into a new
 * migration. 024 shipped in v1.15.0 (hash verified against that tag); 025 shipped in v1.17.0.
 */
final class ReleasedMigrations
{
    /** @var array<string, string> basename => SHA-256 of the released file */
    public const SHA256 = [
        '001_CreateCommerceCatalogTables.php'
            => '7bbaf95d15e00e6a98defc1fb677af77fc7cde1c71cb3ec9437d05b5a68dd323',
        '002_CreateCommerceInventoryTables.php'
            => 'b8fad03c79b91ea8ddd396581da3eaff875db5d1c9ab14adb9a6cafbf560d897',
        '003_CreateCommerceCartTables.php'
            => '91448e9dfc3129f5a1ecc39458a60fa3efc99d2ceb251ddde61d0dd8c349d06d',
        '004_CreateCommerceOrderTables.php'
            => 'b62225da13ba0f6cae6396b7c21e81954101f1883432378ce639191239238276',
        '005_CreateCommerceDiscountTables.php'
            => '41a487a00d00531d60bbdcd94f4e54cbf9e71ffa6077fffd6d0e1eab4ee7d834',
        '006_CreateCommerceRefundTables.php'
            => '83c5e62dd1debbcb1162cd404a9b2e8fc034a80b71cf8ddbc9e90ea15521d90c',
        '007_CreateCommerceCatalogBreadthTables.php'
            => '1db0523ec854b6c0637e0145b057dd4cc0c2a8f5e393c9c6377faa0f147d0064',
        '008_CreateCommerceCustomerDeliveryTables.php'
            => '6368ea939d51ec3120534125643d6a3835fb4a7eae39d382acb3b58147f99984',
        '009_CreateCommerceShippingTaxTables.php'
            => 'fe8f33398c7e5d8fdf6bfca9e34e794ee13aec221c1436b52d73e108d33724e6',
        '010_CreateMarketplaceSellerTables.php'
            => 'cc31cc7bc6ae8b0bb47182968c864046562717feba72c642d2c52a684457f04c',
        '011_CreateSellerOrderTables.php'
            => 'e2a4c27ea76efc7ce23acab2f907176a0727cdc62cfed1c421a4764395a1b2c7',
        '012_CreateMarketplaceLedgerTables.php'
            => 'b5e157c0cc7c62b42928427e23331af2e85beb15682727158fbcb2ffc484761e',
        '013_CreatePayoutTable.php'
            => '4388f632ffb1b5ace6547f34abfd97cc3cf2911ec923f7595ec1a24ae8fed822',
        '014_CreateSellerPayoutAccountsTable.php'
            => 'a42f4e1df321c8a689dd2ea38aece982651818f16433201a32c6559fa935378f',
        '015_CreateSellerReservesTable.php'
            => '4b9866b2771f9636349320d4f0d77f66376ad74946e082f59c91b8733dea146b',
        '016_CreateChargebacksTable.php'
            => '91e774ead77dcaa9a0466c51e49c67cfbfd56c2b6fbc0e533bfff8b8325e1360',
        '017_CreateSellerLifecycleEventsTable.php'
            => '71ab911ddc6ff9a173c3ef8a6ed21be41877f792c650ada599a062d9d3ff4bf1',
        '018_CreateSellerApiKeysTables.php'
            => 'bb3a8c92284d91f1759739505dd275c63390801bdad9ccf053b2e6103d774be4',
        '019_CreateSellerWebhookTables.php'
            => 'a2a5420fe98764740a59a499fe48e61acba4f74b629f2689a6b20d3363bdb5f0',
        '020_CreateWishlistTables.php'
            => '231f856c8e573e6d941d36d32fc6b11c3e4fed9f8621c020f407f197e4fd2259',
        '021_EnforceStockQuantityTrackedNotNull.php'
            => 'c37a1672e6497d98791fbf57264be7892139bcffe0bfc49b4cb0bbe32c788099',
        '022_AddWalkInOrderFieldsAndDraftAttemptLedger.php'
            => '48773bf7b557627abcaedb33daa1d1415c192b560874820cf8cdcd23655dd15c',
        '023_CreatePaymentLinksTable.php'
            => '6546ce84ca35146924c5feaee61ef2f4c60057753b97f27e054392dcfef61a32',
        '024_CreateStockLocations.php'
            => '6817427935947607bf8144140d1bbc429bcad245bc76c7e1956abe682115b0c8',
        '025_AddCostBarcodeAndMovementDetail.php'
            => '60d9e359a7784ebf68e92df6a57aaa80575c0938a03cf6b19366a71c5004c809',
    ];

    /** The extension's `migrations/` directory. */
    public static function directory(): string
    {
        return dirname(__DIR__, 2) . '/migrations';
    }
}
