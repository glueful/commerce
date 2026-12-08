<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Integration\Migrations;

use Glueful\Extensions\Commerce\Database\Migrations\CreateDraftOperationsTable;
use Glueful\Extensions\Commerce\Schema\CommerceSchemaVerifier;
use Glueful\Extensions\Commerce\Tests\Support\CommerceTestCase;

/**
 * Migration 030: `commerce_order_draft_operations`. setUp() has already run every migration
 * (030 included) against an empty SQLite database.
 */
final class DraftOperationsMigrationTest extends CommerceTestCase
{
    private const BASENAME = '030_CreateDraftOperationsTable.php';

    public function testUpIsIdempotentAndDownConvergesBack(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        (new CreateDraftOperationsTable())->up($schema);
        self::assertTrue($schema->hasTable('commerce_order_draft_operations'));

        (new CreateDraftOperationsTable())->down($schema);
        (new CreateDraftOperationsTable())->down($schema);
        self::assertFalse($schema->hasTable('commerce_order_draft_operations'));

        (new CreateDraftOperationsTable())->up($schema);
        self::assertTrue($schema->hasTable('commerce_order_draft_operations'));
    }

    public function testTheVerifierTracksTheTable(): void
    {
        $verifier = new CommerceSchemaVerifier();
        self::assertContains(self::BASENAME, $verifier->migrationBasenames());
        self::assertTrue($verifier->verify($this->connection, self::BASENAME));

        (new CreateDraftOperationsTable())->down($this->connection->getSchemaBuilder());
        self::assertFalse($verifier->verify($this->connection, self::BASENAME));
    }
}
