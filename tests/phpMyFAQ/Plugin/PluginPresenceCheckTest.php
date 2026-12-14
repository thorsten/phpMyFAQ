<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use ErrorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The check a request makes before it loads an active plugin: plugin.json and the entry file are
 * there as regular files inside the plugin directory, and no symbolic link is on the way. It hashes
 * nothing: the stored manifest hash covers plugin.json and the entry file, and the loader hashes
 * every other file right before it includes it. Every check runs under an error handler that
 * throws, as Core\Error does in the application, so a broken directory must yield a violation and
 * never a warning.
 */
#[CoversClass(PluginPresenceCheck::class)]
#[CoversClass(IntegrityResult::class)]
#[CoversClass(IntegrityViolation::class)]
#[CoversClass(IntegrityViolationKind::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginPresenceCheckTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/pmf-presence-' . bin2hex(random_bytes(6));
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
    private function manifest(array $files = [], string $directory = ''): PluginManifest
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

    /**
     * @return list<string>
     */
    private function violations(PluginManifest $manifest): array
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            return new PluginPresenceCheck()
                ->verify($manifest)
                ->violations();
        } finally {
            restore_error_handler();
        }
    }

    public function testThePresenceCheckOnlyAsksForTheManifestAndTheEntryFile(): void
    {
        $this->assertSame([], $this->violations($this->manifest()));

        unlink($this->root . '/ReadingTime/plugin.json');
        unlink($this->root . '/ReadingTime/ReadingTimePlugin.php');

        $this->assertSame(
            ['plugin.json is missing', 'ReadingTimePlugin.php is missing'],
            $this->violations($this->manifest()),
        );
    }

    /**
     * Hashing every listed file in every request is what the loader's hash-on-include replaces.
     */
    public function testListedFilesAreNeitherHashedNorRequired(): void
    {
        $manifest = $this->manifest([
            'Helper.php' => 'sha256:' . str_repeat('0', 64),
            'lib/Gone.php' => 'sha256:' . str_repeat('0', 64),
        ]);

        $this->assertSame([], $this->violations($manifest));
    }

    public function testAnEntryFileThatIsASymbolicLinkIsAViolation(): void
    {
        unlink($this->root . '/ReadingTime/ReadingTimePlugin.php');
        symlink($this->root . '/outside/Evil.php', $this->root . '/ReadingTime/ReadingTimePlugin.php');

        $this->assertSame(['ReadingTimePlugin.php is a symbolic link'], $this->violations($this->manifest()));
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

    public function testAnEntryFileThatIsADirectoryIsAViolation(): void
    {
        unlink($this->root . '/ReadingTime/ReadingTimePlugin.php');
        mkdir($this->root . '/ReadingTime/ReadingTimePlugin.php');

        $this->assertSame(['ReadingTimePlugin.php is not a regular file'], $this->violations($this->manifest()));
    }

    /**
     * A file that cannot be read now may be readable in the next request (a deploy in progress, a
     * network file system): a loader counts it as a failure instead of switching the plugin off.
     */
    public function testAMissingEntryFileOrDirectoryIsOnlyUnavailable(): void
    {
        $missingDirectory = $this->manifest([], $this->root . '/gone/ReadingTime');
        unlink($this->root . '/ReadingTime/ReadingTimePlugin.php');
        $missingEntry = $this->manifest();

        foreach ([$missingDirectory, $missingEntry] as $manifest) {
            $result = new PluginPresenceCheck()->verify($manifest);
            $this->assertFalse($result->passed());
            $this->assertTrue($result->onlyFilesUnavailable(), implode('; ', $result->violations()));
        }
    }

    public function testALinkedEntryFileIsMoreThanUnavailable(): void
    {
        unlink($this->root . '/ReadingTime/ReadingTimePlugin.php');
        symlink($this->root . '/outside/Evil.php', $this->root . '/ReadingTime/ReadingTimePlugin.php');

        $result = new PluginPresenceCheck()->verify($this->manifest());

        $this->assertFalse($result->passed());
        $this->assertFalse($result->onlyFilesUnavailable());
    }

    /**
     * A file that resolves outside the directory the check started from is tampering, whatever
     * moved it there while the check ran.
     */
    public function testAFileThatResolvesOutsideTheCheckedDirectoryIsTampering(): void
    {
        $violation = new \ReflectionMethod(PluginPresenceCheck::class, 'fileViolation')->invoke(
            new PluginPresenceCheck(),
            (string) realpath($this->root . '/outside'),
            $this->root . '/ReadingTime/plugin.json',
            'plugin.json',
        );

        $this->assertInstanceOf(IntegrityViolation::class, $violation);
        $this->assertSame(IntegrityViolationKind::Tampered, $violation->kind);
        $this->assertSame('plugin.json lies outside the plugin directory', $violation->description);
    }
}
