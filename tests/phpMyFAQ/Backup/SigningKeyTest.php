<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SigningKey::class)]
#[UsesClass(BackupException::class)]
final class SigningKeyTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/pmf-key-' . bin2hex(random_bytes(4)) . '/backup.key';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }

        if (is_dir(dirname($this->file))) {
            rmdir(dirname($this->file));
        }
    }

    public function testTheKeyIsCreatedOnceForTheOwnerOnly(): void
    {
        $signingKey = new SigningKey($this->file);
        $this->assertFalse($signingKey->exists());

        $key = $signingKey->loadOrCreate();

        $this->assertSame(32, strlen($key));
        $this->assertTrue($signingKey->exists());
        $this->assertSame(0o600, fileperms($this->file) & 0o777);
        $this->assertSame($key, $signingKey->loadOrCreate());
        $this->assertSame($key, $signingKey->load());
        // The temporary file the key was written to is gone.
        $this->assertSame([$this->file], glob(dirname($this->file) . '/*'));
    }

    public function testAKeyThatAnotherProcessPublishedIsNotReplaced(): void
    {
        mkdir(dirname($this->file));
        file_put_contents($this->file, str_repeat('ab', 32));

        $this->assertSame(str_repeat("\xab", 32), new SigningKey($this->file)->loadOrCreate());
        $this->assertSame([$this->file], glob(dirname($this->file) . '/*'));
    }

    public function testAKeyThatCannotBeWrittenLeavesNothingBehind(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root writes to a read-only directory.');
        }

        mkdir(dirname($this->file), 0o500);

        try {
            new SigningKey($this->file)->loadOrCreate();
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString($this->file, $exception->getMessage());
        }

        $this->assertSame([], glob(dirname($this->file) . '/*'));
    }

    public function testLoadingAMissingKeyNamesTheFileAndTheWayOut(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage($this->file);
        $this->expectExceptionMessage('--skip-signature');
        new SigningKey($this->file)->load();
    }

    public function testAKeyFileWithOtherContentIsRejected(): void
    {
        mkdir(dirname($this->file));
        file_put_contents($this->file, 'not a key');

        $this->expectException(BackupException::class);
        new SigningKey($this->file)->load();
    }
}
