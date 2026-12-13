<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use ErrorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginFileHashes::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginFileHashesTest extends TestCase
{
    use SealedPluginFixtures;

    /**
     * Core\Error turns every warning into an ErrorException; so does this handler.
     *
     * @return array<string, string>
     */
    private function computeUnderThrowingErrorHandler(string $directory): array
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            return PluginFileHashes::compute($directory);
        } finally {
            restore_error_handler();
        }
    }

    public function testEveryFileExceptTheManifestIsHashedSortedByPath(): void
    {
        $directory = $this->writeSealedPlugin('Sample', [
            'assets/style.css' => 'body{}',
            'README.md' => 'hello',
        ]);

        $hashes = PluginFileHashes::compute($directory);

        self::assertSame(['README.md', 'SamplePlugin.php', 'assets/style.css'], array_keys($hashes));
        self::assertSame('sha256:' . hash('sha256', 'body{}'), $hashes['assets/style.css']);
        self::assertArrayNotHasKey('plugin.json', $hashes);
    }

    public function testASymbolicLinkIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        symlink('/etc/hostname', $directory . '/link.txt');

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('link.txt');
        PluginFileHashes::compute($directory);
    }

    public function testAMissingDirectoryIsRefused(): void
    {
        $this->expectException(PluginException::class);
        PluginFileHashes::compute(sys_get_temp_dir() . '/pmf-no-such-plugin-directory');
    }

    public function testHiddenFilesAndFilesInHiddenDirectoriesAreHashed(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['.htaccess' => 'Deny', '.git/config' => '[core]']);

        $hashes = PluginFileHashes::compute($directory);

        self::assertSame(['.git/config', '.htaccess', 'SamplePlugin.php'], array_keys($hashes));
    }

    public function testOnlyThePluginJsonOfThePluginDirectoryIsLeftOut(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['nested/plugin.json' => '{}']);

        self::assertArrayHasKey('nested/plugin.json', PluginFileHashes::compute($directory));
    }

    public function testALinkedDirectoryIsRefusedAndNotEntered(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        mkdir($this->pluginRoot . '/outside');
        symlink($this->pluginRoot . '/outside', $directory . '/vendor');

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('"vendor"');
        PluginFileHashes::compute($directory);
    }

    public function testALinkedDirectoryThatPointsIntoThePluginIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['lib/Helper.php' => '<?php']);
        symlink($directory . '/lib', $directory . '/alias');

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('"alias"');
        PluginFileHashes::compute($directory);
    }

    public function testAPluginDirectoryThatIsASymbolicLinkIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        symlink($directory, $this->pluginRoot . '/Linked');

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('symbolic link');
        PluginFileHashes::compute($this->pluginRoot . '/Linked');
    }

    public function testAFifoIsRefusedWithoutBeingOpened(): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is not available.');
        }

        $directory = $this->writeSealedPlugin('Sample');
        posix_mkfifo($directory . '/pipe', 0o600);

        // Opening the FIFO for reading would block this test forever
        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('"pipe" is not a regular file');
        PluginFileHashes::compute($directory);
    }

    public function testMoreEntriesThanTheLimitAreRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        mkdir($directory . '/many');
        for ($i = 0; $i < PluginFileHashes::MAX_ENTRIES; ++$i) {
            touch($directory . '/many/' . $i);
        }

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage(sprintf('more than %d', PluginFileHashes::MAX_ENTRIES));
        PluginFileHashes::compute($directory);
    }

    public function testMoreBytesThanTheLimitAreRefusedBeforeTheyAreRead(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $handle = fopen($directory . '/huge.bin', 'w');
        self::assertNotFalse($handle);
        // A sparse file: nothing is written, the size is only recorded
        ftruncate($handle, PluginFileHashes::MAX_BYTES);
        fclose($handle);

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage(sprintf('more than %d bytes', PluginFileHashes::MAX_BYTES));
        PluginFileHashes::compute($directory);
    }

    public function testAnUnreadableFileIsRefusedWithoutAWarning(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $directory = $this->writeSealedPlugin('Sample', ['secret.txt' => 'x']);
        chmod($directory . '/secret.txt', 0);

        try {
            $this->expectException(PluginException::class);
            $this->expectExceptionMessage('"secret.txt" cannot be read');
            $this->computeUnderThrowingErrorHandler($directory);
        } finally {
            chmod($directory . '/secret.txt', 0o644);
        }
    }

    public function testAnUnreadableSubdirectoryIsRefusedWithoutAWarning(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $directory = $this->writeSealedPlugin('Sample', ['closed/file.txt' => 'x']);
        chmod($directory . '/closed', 0);

        try {
            $this->expectException(PluginException::class);
            $this->expectExceptionMessage('cannot be read');
            $this->computeUnderThrowingErrorHandler($directory);
        } finally {
            chmod($directory . '/closed', 0o755);
        }
    }

    public function testTheHashOfAFileIsPrefixed(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['a.txt' => 'abc']);

        self::assertSame('sha256:' . hash('sha256', 'abc'), PluginFileHashes::of($directory . '/a.txt'));
        self::assertNull(PluginFileHashes::of($directory . '/missing.txt'));
    }

    // ---- a file is hashed through the handle that was checked, never through a link --------------

    public function testAFileIsHashedWithinTheGivenBudget(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['a.txt' => 'abcdef']);

        self::assertSame('sha256:' . hash('sha256', 'abcdef'), PluginFileHashes::ofPlainFile($directory . '/a.txt', 6));

        $refused = PluginFileHashes::ofPlainFile($directory . '/a.txt', 5);
        self::assertInstanceOf(ExcludedFile::class, $refused);
        self::assertSame(IntegrityViolationKind::Tampered, $refused->kind);
    }

    public function testALinkIsNeverHashed(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['a.txt' => 'abc']);
        symlink($directory . '/a.txt', $directory . '/link.txt');

        $refused = PluginFileHashes::ofPlainFile($directory . '/link.txt', 100);

        self::assertInstanceOf(ExcludedFile::class, $refused);
        self::assertSame(IntegrityViolationKind::Tampered, $refused->kind);
        self::assertStringContainsString('symbolic link', $refused->reason);
    }

    public function testAFifoIsNeverOpenedForHashing(): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is not available.');
        }

        $directory = $this->writeSealedPlugin('Sample');
        posix_mkfifo($directory . '/pipe', 0o600);

        $refused = PluginFileHashes::ofPlainFile($directory . '/pipe', 100);

        self::assertInstanceOf(ExcludedFile::class, $refused);
        self::assertSame(IntegrityViolationKind::Tampered, $refused->kind);
    }

    public function testAMissingOrUnreadableFileIsOnlyUnavailable(): void
    {
        $directory = $this->writeSealedPlugin('Sample');

        $refused = PluginFileHashes::ofPlainFile($directory . '/missing.txt', 100);

        self::assertInstanceOf(ExcludedFile::class, $refused);
        self::assertSame(IntegrityViolationKind::Unavailable, $refused->kind);
    }
}
