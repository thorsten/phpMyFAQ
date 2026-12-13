<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use ErrorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The stand-in integrity check: besides the presence of plugin.json and the entry file it compares
 * every file listed in "files" with its SHA-256 hash and refuses symbolic links and files outside
 * the plugin directory. Every check runs under an error handler that throws, as Core\Error does in
 * the application, so a broken directory must yield a violation and never a warning.
 */
#[CoversClass(ManifestPresenceCheck::class)]
#[CoversClass(IntegrityResult::class)]
#[CoversClass(IntegrityViolation::class)]
#[CoversClass(IntegrityViolationKind::class)]
#[UsesNamespace('phpMyFAQ')]
final class ManifestPresenceCheckTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/pmf-integrity-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/ReadingTime', 0o777, true);
        mkdir($this->root . '/outside', 0o777, true);
        file_put_contents($this->root . '/ReadingTime/plugin.json', '{}');
        file_put_contents($this->root . '/ReadingTime/ReadingTimePlugin.php', '<?php');
        file_put_contents($this->root . '/ReadingTime/Helper.php', '<?php // helper');
        file_put_contents($this->root . '/outside/Evil.php', '<?php // evil');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);

        parent::tearDown();
    }

    /**
     * @param array<string, string> $files
     */
    private function manifest(array $files, string $directory = ''): PluginManifest
    {
        return PluginManifest::fromArray(
            [
                'name' => 'ReadingTime',
                'version' => '2.0.0',
                'phpmyfaq' => '>=4.3',
                'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
                'files' => $files,
            ],
            $directory !== '' ? $directory : $this->root . '/ReadingTime',
        );
    }

    private function hashOf(string $file): string
    {
        return 'sha256:' . hash_file('sha256', $file);
    }

    /**
     * @return list<string>
     */
    private function violations(PluginManifest $manifest): array
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            return new ManifestPresenceCheck()
                ->verify($manifest)
                ->violations();
        } finally {
            restore_error_handler();
        }
    }

    public function testListedFilesWithTheirHashesPass(): void
    {
        $manifest = $this->manifest([
            'ReadingTimePlugin.php' => $this->hashOf($this->root . '/ReadingTime/ReadingTimePlugin.php'),
            'Helper.php' => $this->hashOf($this->root . '/ReadingTime/Helper.php'),
        ]);

        $this->assertSame([], $this->violations($manifest));
    }

    public function testAModifiedListedFileIsAViolation(): void
    {
        $manifest = $this->manifest([
            'Helper.php' => $this->hashOf($this->root . '/ReadingTime/Helper.php'),
        ]);
        file_put_contents($this->root . '/ReadingTime/Helper.php', '<?php // changed');

        $this->assertSame(['Helper.php was modified'], $this->violations($manifest));
    }

    public function testAMissingListedFileIsAViolation(): void
    {
        $manifest = $this->manifest(['lib/Gone.php' => 'sha256:' . str_repeat('0', 64)]);

        $this->assertSame(['lib/Gone.php is missing'], $this->violations($manifest));
    }

    public function testAListedFileThatIsASymbolicLinkIsAViolationEvenInsideThePlugin(): void
    {
        symlink($this->root . '/ReadingTime/Helper.php', $this->root . '/ReadingTime/Alias.php');
        $manifest = $this->manifest([
            'Alias.php' => $this->hashOf($this->root . '/ReadingTime/Helper.php'),
        ]);

        $this->assertSame(['Alias.php is a symbolic link'], $this->violations($manifest));
    }

    public function testAListedFileBehindALinkedDirectoryOutsideThePluginIsAViolation(): void
    {
        symlink($this->root . '/outside', $this->root . '/ReadingTime/lib');
        $manifest = $this->manifest([
            'lib/Evil.php' => $this->hashOf($this->root . '/outside/Evil.php'),
        ]);

        $this->assertSame(['lib/Evil.php lies outside the plugin directory'], $this->violations($manifest));
    }

    public function testAnEntryFileThatIsASymbolicLinkIsAViolation(): void
    {
        unlink($this->root . '/ReadingTime/ReadingTimePlugin.php');
        symlink($this->root . '/outside/Evil.php', $this->root . '/ReadingTime/ReadingTimePlugin.php');

        $this->assertSame(['ReadingTimePlugin.php is a symbolic link'], $this->violations($this->manifest([])));
    }

    public function testAPluginDirectoryThatIsASymbolicLinkIsAViolation(): void
    {
        mkdir($this->root . '/elsewhere/ReadingTime', 0o777, true);
        file_put_contents($this->root . '/elsewhere/ReadingTime/plugin.json', '{}');
        file_put_contents($this->root . '/elsewhere/ReadingTime/ReadingTimePlugin.php', '<?php');
        mkdir($this->root . '/linked', 0o777, true);
        symlink($this->root . '/elsewhere/ReadingTime', $this->root . '/linked/ReadingTime');

        $this->assertSame(
            ['the plugin directory is a symbolic link'],
            $this->violations($this->manifest([], $this->root . '/linked/ReadingTime')),
        );
    }

    public function testAMissingPluginDirectoryIsAViolation(): void
    {
        $this->assertSame(
            ['the plugin directory is missing'],
            $this->violations($this->manifest([], $this->root . '/gone/ReadingTime')),
        );
    }

    public function testAnUnreadableListedFileIsAViolationWithoutAWarning(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $manifest = $this->manifest([
            'Helper.php' => $this->hashOf($this->root . '/ReadingTime/Helper.php'),
        ]);
        chmod($this->root . '/ReadingTime/Helper.php', 0);

        try {
            $this->assertSame(['Helper.php cannot be read'], $this->violations($manifest));
        } finally {
            chmod($this->root . '/ReadingTime/Helper.php', 0o644);
        }
    }

    /**
     * A file that cannot be read now may be readable in the next request (a deploy in progress, a
     * network file system): a loader counts it as a failure instead of switching the plugin off.
     */
    public function testMissingAndUnreadableFilesAreOnlyUnavailable(): void
    {
        $missingFile = $this->manifest(['lib/Gone.php' => 'sha256:' . str_repeat('0', 64)]);
        $missingDirectory = $this->manifest([], $this->root . '/gone/ReadingTime');
        unlink($this->root . '/ReadingTime/ReadingTimePlugin.php');
        $missingEntry = $this->manifest([]);

        foreach ([$missingFile, $missingDirectory, $missingEntry] as $manifest) {
            $result = new ManifestPresenceCheck()->verify($manifest);
            $this->assertFalse($result->passed());
            $this->assertTrue($result->onlyFilesUnavailable(), implode('; ', $result->violations()));
        }
    }

    public function testAnUnreadableListedFileIsOnlyUnavailable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $manifest = $this->manifest([
            'Helper.php' => $this->hashOf($this->root . '/ReadingTime/Helper.php'),
        ]);
        chmod($this->root . '/ReadingTime/Helper.php', 0);

        try {
            $this->assertTrue(new ManifestPresenceCheck()->verify($manifest)->onlyFilesUnavailable());
        } finally {
            chmod($this->root . '/ReadingTime/Helper.php', 0o644);
        }
    }

    public function testModifiedLinkedOrForeignFilesAreMoreThanUnavailable(): void
    {
        $modified = $this->manifest([
            'Helper.php' => 'sha256:' . str_repeat('0', 64),
            'lib/Gone.php' => 'sha256:' . str_repeat('0', 64),
        ]);
        symlink($this->root . '/outside/Evil.php', $this->root . '/ReadingTime/Linked.php');
        $linked = $this->manifest(['Linked.php' => $this->hashOf($this->root . '/outside/Evil.php')]);

        foreach ([$modified, $linked] as $manifest) {
            $result = new ManifestPresenceCheck()->verify($manifest);
            $this->assertFalse($result->passed());
            $this->assertFalse($result->onlyFilesUnavailable(), implode('; ', $result->violations()));
        }
    }

    public function testAViolationWithoutAKindCountsAsTampering(): void
    {
        $this->assertFalse(IntegrityResult::violated('Entry.php was modified')->onlyFilesUnavailable());
        $this->assertFalse(IntegrityResult::intact()->onlyFilesUnavailable());
        $this->assertSame(
            ['a.php is missing', 'b.php was modified'],
            IntegrityResult::of(
                IntegrityViolation::unavailable('a.php is missing'),
                IntegrityViolation::tampered('b.php was modified'),
            )->violations(),
        );
    }

    public function testAListedDirectoryIsAViolation(): void
    {
        mkdir($this->root . '/ReadingTime/lib');
        $manifest = $this->manifest(['lib' => 'sha256:' . str_repeat('0', 64)]);

        $this->assertSame(['lib is not a regular file'], $this->violations($manifest));
    }
}
