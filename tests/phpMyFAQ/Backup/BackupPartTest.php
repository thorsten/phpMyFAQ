<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BackupPart::class)]
#[UsesClass(BackupException::class)]
final class BackupPartTest extends TestCase
{
    public function testFromFileMeasuresAndHashesTheFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pmf-part-');
        file_put_contents($file, 'hello');

        $part = BackupPart::fromFile('database.sql.gz', $file);

        $this->assertSame('database.sql.gz', $part->name);
        $this->assertSame(5, $part->size);
        $this->assertSame(hash('sha256', 'hello'), $part->sha256);
        $this->assertTrue($part->matches($file));

        file_put_contents($file, 'hellO');
        $this->assertFalse($part->matches($file));
        unlink($file);
    }

    public function testInvalidValuesAreRejected(): void
    {
        foreach ([['../x', 1, str_repeat('a', 64)], ['x', -1, str_repeat('a', 64)], ['x', 1, 'short']] as $arguments) {
            try {
                new BackupPart(...$arguments);
                $this->fail('Expected a BackupException.');
            } catch (BackupException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
