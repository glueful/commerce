<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Orders;

use Glueful\Database\Exceptions\ConstraintViolationException;
use Glueful\Extensions\Commerce\Orders\DraftOperationRepository;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;
use Glueful\Extensions\Commerce\Tests\Support\ServerLane;

/**
 * {@see DraftOperationRepository} at the SQL level. Runs on SQLite by default; with
 * `COMMERCE_TEST_DB_DRIVER=pgsql` or `mysql` against that engine, which proves the unique key
 * surfaces as the {@see ConstraintViolationException} that DraftOrderService's one-time retry
 * relies on there too.
 */
final class DraftOperationRepositoryTest extends CommerceTestCase
{
    private const TENANT = 'draftops0001';

    private bool $external = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (ServerLane::driver() !== null) {
            $this->external = true;
            $this->connection = ServerLane::migratedConnection();
            $this->context = ServerLane::context($this->connection);
            $this->cleanup();
        }
    }

    protected function tearDown(): void
    {
        if ($this->external) {
            $this->cleanup();
        }
        parent::tearDown();
    }

    public function testRecordsFindsAndRefusesADuplicate(): void
    {
        $operations = new DraftOperationRepository();
        $fingerprint = DraftOperationRepository::fingerprint('add_line', null, ['quantity' => 1]);

        self::assertNull($operations->find($this->context, self::TENANT, 'draftop00001', 'op-1'));
        $operations->record($this->context, self::TENANT, 'draftop00001', 'op-1', 'add_line', 'lineop000001', $fingerprint);

        $found = $operations->find($this->context, self::TENANT, 'draftop00001', 'op-1');
        self::assertIsArray($found);
        self::assertSame('lineop000001', (string) $found['line_uuid']);
        self::assertSame($fingerprint, (string) $found['request_fingerprint']);
        self::assertNull($operations->find($this->context, self::TENANT, 'draftop00002', 'op-1'));

        try {
            $operations->record($this->context, self::TENANT, 'draftop00001', 'op-1', 'add_line', 'lineop000002', $fingerprint);
            self::fail('a second record for the same draft and operation_id must be refused by the database');
        } catch (ConstraintViolationException) {
            self::addToAssertionCount(1);
        }

        $operations->deleteForOrder($this->context, self::TENANT, 'draftop00001');
        self::assertNull($operations->find($this->context, self::TENANT, 'draftop00001', 'op-1'));
    }

    public function testTheFingerprintIgnoresTheRevisionAndKeyOrderButNotTheChange(): void
    {
        $a = DraftOperationRepository::fingerprint('update_line', 'line1', [
            'quantity' => 2, 'addons' => [['value' => true, 'addon_uuid' => 'x']], 'expected_revision' => 3,
        ]);
        $b = DraftOperationRepository::fingerprint('update_line', 'line1', [
            'addons' => [['addon_uuid' => 'x', 'value' => true]], 'quantity' => 2, 'operation_id' => 'op',
        ]);

        self::assertSame($a, $b);
        self::assertNotSame($a, DraftOperationRepository::fingerprint('update_line', 'line2', ['quantity' => 2]));
        self::assertNotSame(
            DraftOperationRepository::fingerprint('update_line', 'line1', ['quantity' => 2]),
            DraftOperationRepository::fingerprint('update_line', 'line1', ['quantity' => 3])
        );
    }

    private function cleanup(): void
    {
        $this->connection->table('commerce_order_draft_operations')->where('tenant_uuid', '=', self::TENANT)->delete();
    }
}
