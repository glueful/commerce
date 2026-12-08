<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Extensions\Commerce\Database\Migrations\AddRefundLineRestock;
use Glueful\Extensions\Commerce\Schema\CommerceSchemaVerifier;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;

/**
 * Migration 029: `commerce_refund_lines.restock`, NOT NULL default false, backfilled from the
 * parent refund's `restocked` flag when the column is added.
 *
 * setUp() has already run every migration (029 included) against an empty SQLite database.
 */
final class RefundLineRestockMigrationTest extends CommerceTestCase
{
    private const BASENAME = '029_AddRefundLineRestock.php';

    public function testUpIsIdempotentAndDownConvergesBack(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        (new AddRefundLineRestock())->up($schema);
        self::assertTrue($schema->hasColumn('commerce_refund_lines', 'restock'));

        (new AddRefundLineRestock())->down($schema);
        (new AddRefundLineRestock())->down($schema);
        self::assertFalse($schema->hasColumn('commerce_refund_lines', 'restock'));

        (new AddRefundLineRestock())->up($schema);
        self::assertTrue($schema->hasColumn('commerce_refund_lines', 'restock'));
    }

    public function testUpBackfillsEachLineFromItsRefundAndARerunNeverOverwrites(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        (new AddRefundLineRestock())->down($schema);

        $this->seedRefund('refundrst001', true, ['linersta0001', 'linersta0002']);
        $this->seedRefund('refundrst002', false, ['linerstb0001']);

        (new AddRefundLineRestock())->up($schema);

        self::assertSame(
            ['linersta0001' => true, 'linersta0002' => true, 'linerstb0001' => false],
            $this->restockByLine()
        );

        // A line written after the upgrade keeps its own value through a re-run.
        $this->connection->table('commerce_refund_lines')
            ->where('order_line_uuid', '=', 'linersta0002')
            ->update(['restock' => false]);
        (new AddRefundLineRestock())->up($schema);

        self::assertFalse($this->restockByLine()['linersta0002']);
    }

    public function testNewLinesDefaultToNotRestocked(): void
    {
        $this->connection->table('commerce_refund_lines')->insert([
            'refund_uuid' => 'refundrst009',
            'order_line_uuid' => 'linerstd0001',
            'quantity' => 1,
            'amount' => 100,
        ]);

        self::assertSame(['linerstd0001' => false], $this->restockByLine());
    }

    public function testVerifierProofFlipsWithTheMigration(): void
    {
        $verifier = new CommerceSchemaVerifier();

        self::assertContains(self::BASENAME, $verifier->migrationBasenames());
        self::assertTrue($verifier->verify($this->connection, self::BASENAME));

        (new AddRefundLineRestock())->down($this->connection->getSchemaBuilder());
        self::assertFalse($verifier->verify($this->connection, self::BASENAME));
    }

    /** @param list<string> $lineUuids */
    private function seedRefund(string $uuid, bool $restocked, array $lineUuids): void
    {
        $this->connection->table('commerce_refunds')->insert([
            'uuid' => $uuid,
            'tenant_uuid' => '',
            'order_uuid' => 'orderrst0001',
            'idempotency_key' => 'idem-' . $uuid,
            'request_fingerprint' => md5($uuid),
            'amount' => 100 * count($lineUuids),
            'currency' => 'USD',
            'method' => 'manual',
            'status' => 'completed',
            'restocked' => $restocked,
        ]);
        foreach ($lineUuids as $lineUuid) {
            $this->connection->table('commerce_refund_lines')->insert([
                'refund_uuid' => $uuid,
                'order_line_uuid' => $lineUuid,
                'quantity' => 1,
                'amount' => 100,
            ]);
        }
    }

    /** @return array<string,bool> */
    private function restockByLine(): array
    {
        $byLine = [];
        foreach ($this->connection->table('commerce_refund_lines')->orderBy('order_line_uuid', 'ASC')->get() as $row) {
            $byLine[(string) $row['order_line_uuid']] = (bool) $row['restock'];
        }

        return $byLine;
    }
}
