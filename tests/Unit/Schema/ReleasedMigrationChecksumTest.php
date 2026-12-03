<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Unit\Schema;

use Glueful\Extensions\Commerce\Tests\Support\ReleasedMigrations;
use PHPUnit\Framework\TestCase;

/**
 * Every released migration still ships, byte for byte (see {@see ReleasedMigrations}). Editing
 * one turns every existing install's Commerce schema Divergent; put the change in a new file.
 */
final class ReleasedMigrationChecksumTest extends TestCase
{
    public function testEveryReleasedMigrationShipsByteForByte(): void
    {
        $changed = [];
        foreach (ReleasedMigrations::SHA256 as $basename => $released) {
            $file = ReleasedMigrations::directory() . '/' . $basename;
            self::assertFileExists($file, "released migration {$basename} must keep shipping under its name");
            if (hash_file('sha256', $file) !== $released) {
                $changed[] = $basename;
            }
        }

        self::assertSame([], $changed, 'released migrations must never change; add a new migration instead');
    }
}
