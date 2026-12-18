<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use ErrorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

/**
 * The full check of install, activate and update: the plugin directory holds exactly the files
 * plugin.json lists, each with its hash, and no symbolic link and nothing but regular files and
 * directories. Every check runs under an error handler that throws, as Core\Error does in the
 * application, so a broken directory must yield a violation and never a warning.
 */
#[CoversClass(PluginIntegrity::class)]
#[CoversClass(IntegrityResult::class)]
#[CoversClass(IntegrityViolation::class)]
#[CoversClass(IntegrityViolationKind::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginIntegrityTest extends TestCase
{
    use SealedPluginFixtures;

    public function testAnUntouchedPluginPasses(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['assets/style.css' => 'body{}']);

        $result = $this->verify($directory);

        self::assertTrue($result->passed());
        self::assertSame([], $result->violations());
    }

    public function testAModifiedFileIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['assets/style.css' => 'body{}']);
        file_put_contents($directory . '/assets/style.css', 'body{color:red}');

        $result = $this->verify($directory);

        self::assertFalse($result->passed());
        self::assertSame(['The file "assets/style.css" does not match its hash.'], $result->violations());
    }

    public function testAListedButMissingFileIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['assets/style.css' => 'body{}']);
        unlink($directory . '/assets/style.css');

        self::assertSame(
            ['The file "assets/style.css" is listed but missing.'],
            $this->verify($directory)->violations(),
        );
    }

    /**
     * A file nobody listed is refused whatever its extension: a dropped shell.php is the obvious
     * case, but a .phar, a .inc or a file without extension can be included just as well.
     */
    #[DataProvider('unlistedFileProvider')]
    public function testAnUnlistedFileIsRefused(string $unlistedFile): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        if (!is_dir(dirname($directory . '/' . $unlistedFile))) {
            mkdir(dirname($directory . '/' . $unlistedFile), 0777, true);
        }

        file_put_contents($directory . '/' . $unlistedFile, '<?php echo 1;');

        self::assertSame(
            [sprintf('The file "%s" is not listed in plugin.json.', $unlistedFile)],
            $this->verify($directory)->violations(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unlistedFileProvider(): iterable
    {
        yield 'php' => ['shell.php'];
        yield 'phar' => ['tools/archive.phar'];
        yield 'text' => ['notes.txt'];
        yield 'no extension' => ['LICENSE'];
        yield 'hidden' => ['.hidden'];
        yield 'in a hidden directory' => ['.git/hooks/post-checkout'];
        yield 'plugin.json below the plugin directory' => ['nested/plugin.json'];
    }

    public function testASymbolicLinkIsRefusedEvenWhenItsTargetMatchesTheListedHash(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['assets/style.css' => 'body{}']);
        $outside = $this->pluginRoot . '/outside.css';
        file_put_contents($outside, 'body{}');
        unlink($directory . '/assets/style.css');
        symlink($outside, $directory . '/assets/style.css');

        self::assertSame(['The entry "assets/style.css" is a symbolic link.'], $this->verify($directory)->violations());
    }

    public function testALinkToAFileInsideThePluginIsRefusedEvenWhenItIsListed(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['Helper.php' => '<?php // helper']);
        $files = PluginFileHashes::compute($directory);
        symlink($directory . '/Helper.php', $directory . '/Alias.php');
        $this->writeManifest('Sample', ['files' => [...$files, 'Alias.php' => $files['Helper.php']]]);

        self::assertSame(['The entry "Alias.php" is a symbolic link.'], $this->verify($directory)->violations());
    }

    public function testALinkedDirectoryIsRefusedAndNotEntered(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $outside = $this->pluginRoot . '/outside';
        mkdir($outside);
        file_put_contents($outside . '/evil.php', '<?php');
        symlink($outside, $directory . '/vendor');

        self::assertSame(['The entry "vendor" is a symbolic link.'], $this->verify($directory)->violations());
    }

    public function testALinkedDirectoryThatPointsInsideThePluginIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['lib/Helper.php' => '<?php']);
        symlink($directory . '/lib', $directory . '/alias');

        self::assertSame(['The entry "alias" is a symbolic link.'], $this->verify($directory)->violations());
    }

    public function testALinkedPluginJsonIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');
        rename($directory . '/plugin.json', $this->pluginRoot . '/elsewhere.json');
        symlink($this->pluginRoot . '/elsewhere.json', $directory . '/plugin.json');

        self::assertSame(
            ['The entry "plugin.json" is a symbolic link.'],
            new PluginIntegrity()
                ->verify($manifest)
                ->violations(),
        );
    }

    public function testEveryViolationIsReported(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['a.css' => 'a', 'b.css' => 'b']);
        file_put_contents($directory . '/a.css', 'changed');
        unlink($directory . '/b.css');
        file_put_contents($directory . '/shell.php', '<?php');

        self::assertSame(
            [
                'The file "a.css" does not match its hash.',
                'The file "b.css" is listed but missing.',
                'The file "shell.php" is not listed in plugin.json.',
            ],
            $this->verify($directory)->violations(),
        );
    }

    public function testAPluginDirectoryThatWasDeletedIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');
        $this->removePluginRoot();

        self::assertSame(
            ['The plugin directory is missing.'],
            new PluginIntegrity()
                ->verify($manifest)
                ->violations(),
        );
    }

    public function testAPluginDirectoryThatIsASymbolicLinkIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        mkdir($this->pluginRoot . '/linked');
        symlink($directory, $this->pluginRoot . '/linked/Sample');
        $manifest = PluginManifest::fromFile($this->pluginRoot . '/linked/Sample/plugin.json');

        self::assertSame(
            ['The plugin directory is a symbolic link.'],
            new PluginIntegrity()
                ->verify($manifest)
                ->violations(),
        );
    }

    public function testAPluginJsonWithoutFilesIsRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $this->writeManifest('Sample', ['files' => []]);

        $result = $this->verify($directory);

        self::assertCount(1, $result->violations());
        self::assertStringContainsString('lists no files', $result->violations()[0]);
        self::assertStringContainsString('phpmyfaq:plugin:hash', $result->violations()[0]);
        self::assertFalse($result->onlyFilesUnavailable());
    }

    public function testAFifoIsRefusedWithoutBeingOpened(): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is not available.');
        }

        $directory = $this->writeSealedPlugin('Sample');
        posix_mkfifo($directory . '/pipe', 0o600);

        self::assertSame(['The entry "pipe" is not a regular file.'], $this->verify($directory)->violations());
    }

    public function testAListedFifoIsRefusedWithoutBeingOpened(): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is not available.');
        }

        $directory = $this->writeSealedPlugin('Sample', ['pipe' => 'x']);
        unlink($directory . '/pipe');
        posix_mkfifo($directory . '/pipe', 0o600);

        self::assertSame(['The entry "pipe" is not a regular file.'], $this->verify($directory)->violations());
    }

    /**
     * A listed file replaced by a directory did not vanish for a moment: somebody replaced it.
     */
    public function testAListedFileReplacedByADirectoryIsTampering(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['lib' => 'x']);
        unlink($directory . '/lib');
        mkdir($directory . '/lib');

        $result = $this->verify($directory);

        self::assertSame(['The file "lib" is listed, but it is a directory.'], $result->violations());
        self::assertFalse($result->onlyFilesUnavailable());
    }

    public function testAListedFileReplacedByAFifoIsTampering(): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo() is not available.');
        }

        $directory = $this->writeSealedPlugin('Sample', ['pipe' => 'x']);
        unlink($directory . '/pipe');
        posix_mkfifo($directory . '/pipe', 0o600);

        self::assertFalse($this->verify($directory)->onlyFilesUnavailable());
    }

    public function testMoreEntriesThanTheLimitAreRefused(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        mkdir($directory . '/many');
        for ($i = 0; $i < PluginFileHashes::MAX_ENTRIES; ++$i) {
            touch($directory . '/many/' . $i);
        }

        $result = $this->verify($directory);

        self::assertCount(1, $result->violations());
        self::assertStringContainsString(
            sprintf('more than %d', PluginFileHashes::MAX_ENTRIES),
            $result->violations()[0],
        );
        self::assertFalse($result->onlyFilesUnavailable());
    }

    public function testMoreBytesThanTheLimitAreRefusedBeforeTheyAreRead(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['huge.bin' => 'x']);
        $handle = fopen($directory . '/huge.bin', 'w');
        self::assertNotFalse($handle);
        // A sparse file: nothing is written, the size is only recorded
        ftruncate($handle, PluginFileHashes::MAX_BYTES);
        fclose($handle);

        $result = $this->verify($directory);

        self::assertCount(1, $result->violations());
        self::assertStringContainsString(
            sprintf('more than %d bytes', PluginFileHashes::MAX_BYTES),
            $result->violations()[0],
        );
    }

    public function testAnUnreadableListedFileIsOnlyUnavailable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $directory = $this->writeSealedPlugin('Sample', ['Helper.php' => '<?php']);
        chmod($directory . '/Helper.php', 0);

        try {
            $result = $this->verifyUnderThrowingErrorHandler($directory);
        } finally {
            chmod($directory . '/Helper.php', 0o644);
        }

        self::assertSame(['The file "Helper.php" cannot be read.'], $result->violations());
        self::assertTrue($result->onlyFilesUnavailable());
    }

    public function testAnUnreadableSubdirectoryIsOnlyUnavailable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $directory = $this->writeSealedPlugin('Sample', ['closed/Helper.php' => '<?php']);
        chmod($directory . '/closed', 0);

        try {
            $result = $this->verifyUnderThrowingErrorHandler($directory);
        } finally {
            chmod($directory . '/closed', 0o755);
        }

        self::assertSame(['The directory "closed" cannot be read.'], $result->violations());
        self::assertTrue($result->onlyFilesUnavailable(), implode('; ', $result->violations()));
    }

    /**
     * Mode r--: the names below the directory can be listed, but nothing below it can be stat'ed.
     * That is a permission problem, not tampering; an unlisted file elsewhere still is.
     */
    public function testADirectoryThatCanBeListedButNotSearchedIsOnlyUnavailable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $directory = $this->writeSealedPlugin('Sample', ['closed/Helper.php' => '<?php']);
        file_put_contents($directory . '/shell.php', '<?php');
        chmod($directory . '/closed', 0o444);

        try {
            $result = $this->verifyUnderThrowingErrorHandler($directory);
        } finally {
            chmod($directory . '/closed', 0o755);
        }

        self::assertSame(
            ['The directory "closed" cannot be read.', 'The file "shell.php" is not listed in plugin.json.'],
            $result->violations(),
        );

        unlink($directory . '/shell.php');
        chmod($directory . '/closed', 0o444);

        try {
            $result = $this->verifyUnderThrowingErrorHandler($directory);
        } finally {
            chmod($directory . '/closed', 0o755);
        }

        self::assertSame(['The directory "closed" cannot be read.'], $result->violations());
        self::assertTrue($result->onlyFilesUnavailable());
    }

    /**
     * A directory that cannot be read must not hide tampering next to it.
     */
    public function testAnUnreadableSubdirectoryDoesNotHideAnUnlistedFile(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $directory = $this->writeSealedPlugin('Sample', ['closed/Helper.php' => '<?php']);
        file_put_contents($directory . '/shell.php', '<?php');
        chmod($directory . '/closed', 0);

        try {
            $result = $this->verifyUnderThrowingErrorHandler($directory);
        } finally {
            chmod($directory . '/closed', 0o755);
        }

        self::assertSame(
            ['The directory "closed" cannot be read.', 'The file "shell.php" is not listed in plugin.json.'],
            $result->violations(),
        );
        self::assertFalse($result->onlyFilesUnavailable());
    }

    /**
     * A file that cannot be read now may be readable in the next request (a deploy in progress, a
     * network file system); everything else is more than unavailable.
     */
    public function testMissingFilesAndAMissingDirectoryAreOnlyUnavailable(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['Helper.php' => '<?php']);
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');
        unlink($directory . '/Helper.php');

        self::assertTrue(
            new PluginIntegrity()
                ->verify($manifest)
                ->onlyFilesUnavailable(),
        );

        $this->removePluginRoot();

        self::assertTrue(
            new PluginIntegrity()
                ->verify($manifest)
                ->onlyFilesUnavailable(),
        );
    }

    public function testModifiedLinkedAndUnlistedFilesAreMoreThanUnavailable(): void
    {
        $modified = $this->writeSealedPlugin('Modified', ['Helper.php' => '<?php']);
        file_put_contents($modified . '/Helper.php', '<?php // changed');
        $linked = $this->writeSealedPlugin('Linked');
        symlink($linked . '/LinkedPlugin.php', $linked . '/Alias.php');
        $unlisted = $this->writeSealedPlugin('Unlisted');
        file_put_contents($unlisted . '/shell.php', '<?php');

        foreach ([$modified, $linked, $unlisted] as $directory) {
            $result = $this->verify($directory);
            self::assertFalse($result->passed());
            self::assertFalse($result->onlyFilesUnavailable(), implode('; ', $result->violations()));
        }
    }

    public function testAViolationWithoutAKindCountsAsTampering(): void
    {
        self::assertFalse(IntegrityResult::violated('Entry.php was modified')->onlyFilesUnavailable());
        self::assertFalse(IntegrityResult::intact()->onlyFilesUnavailable());
        self::assertSame(
            ['a.php is missing', 'b.php was modified'],
            IntegrityResult::of(
                IntegrityViolation::unavailable('a.php is missing'),
                IntegrityViolation::tampered('b.php was modified'),
            )->violations(),
        );
    }

    public function testTheViolationsCanBeReadByKind(): void
    {
        $result = IntegrityResult::of(
            IntegrityViolation::unavailable('a.php is missing'),
            IntegrityViolation::tampered('b.php was modified'),
            IntegrityViolation::unavailable('c is unreadable'),
        );

        self::assertSame(['b.php was modified'], $result->violationsOf(IntegrityViolationKind::Tampered));
        self::assertSame(
            ['a.php is missing', 'c is unreadable'],
            $result->violationsOf(IntegrityViolationKind::Unavailable),
        );
        self::assertSame([], IntegrityResult::intact()->violationsOf(IntegrityViolationKind::Tampered));
    }

    public function testTheViolationsAreDescribedInOneSentence(): void
    {
        self::assertSame(
            'The file "a.css" is listed but missing; b.php was modified',
            IntegrityResult::of(
                IntegrityViolation::unavailable('The file "a.css" is listed but missing.'),
                IntegrityViolation::tampered('b.php was modified'),
            )->describe(),
        );
    }

    /**
     * Review Focus 3: a hostile "files" key never reaches the integrity check, because the
     * manifest cannot be built.
     */
    #[DataProvider('hostileFileKeyProvider')]
    public function testAManifestWithAHostileFileKeyCannotBeBuilt(string $hostileKey): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $this->seal('Sample', [
            'files' => [$hostileKey => 'sha256:' . str_repeat('0', 64)],
        ]);

        $this->expectException(InvalidManifest::class);
        PluginManifest::fromFile($directory . '/plugin.json');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileFileKeyProvider(): iterable
    {
        yield 'parent directory' => ['../outside.php'];
        yield 'parent in the middle' => ['assets/../../outside.php'];
        yield 'absolute' => ['/etc/passwd'];
        yield 'windows drive' => ['C:\\Windows\\win.ini'];
        yield 'backslash' => ['assets\\style.css'];
        yield 'empty' => [''];
    }

    /**
     * On a case-insensitive file system "Helper.php" and "helper.php" are one file, so a manifest
     * that lists both cannot be built anywhere.
     */
    public function testAManifestListingTwoPathsThatDifferOnlyInCaseCannotBeBuilt(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $this->seal('Sample', ['files' => [
            'lib/Helper.php' => 'sha256:' . str_repeat('0', 64),
            'LIB/helper.php' => 'sha256:' . str_repeat('1', 64),
        ]]);

        $this->expectException(InvalidManifest::class);
        $this->expectExceptionMessage('differ only in case');
        PluginManifest::fromFile($directory . '/plugin.json');
    }

    public function testNoWarningLeavesTheCheck(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['a.css' => 'a']);
        unlink($directory . '/a.css');
        file_put_contents($directory . '/b.css', 'b');
        symlink('/nonexistent', $directory . '/dangling');

        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $violations = $this->verify($directory)->violations();
        } finally {
            restore_error_handler();
        }

        self::assertSame(
            [
                'The file "a.css" is listed but missing.',
                'The file "b.css" is not listed in plugin.json.',
                'The entry "dangling" is a symbolic link.',
            ],
            $violations,
        );
    }

    private function verifyUnderThrowingErrorHandler(string $directory): IntegrityResult
    {
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            return new PluginIntegrity()->verify($manifest);
        } finally {
            restore_error_handler();
        }
    }

    private function verify(string $directory): IntegrityResult
    {
        return new PluginIntegrity()->verify(PluginManifest::fromFile($directory . '/plugin.json'));
    }

    public function testAManifestThatCannotBeReadIsReportedAsUnavailableAndNeverThrows(): void
    {
        $manifest = new \ReflectionClass(PluginManifest::class)->newInstanceWithoutConstructor();

        $result = new PluginIntegrity()->verify($manifest);

        self::assertFalse($result->passed());
        self::assertStringContainsString('The plugin directory cannot be read completely', $result->describe());
        self::assertTrue($result->onlyFilesUnavailable());
    }

    /**
     * Between the walk and the check a file can disappear. That is a file that cannot be read, never
     * tampering and never an exception.
     */
    public function testAnEntryThatVanishedAfterTheWalkIsUnavailable(): void
    {
        $violation = $this->callPrivate('entryViolation', 'Gone.php', new \SplFileInfo($this->pluginRoot . '/Gone.php'));

        self::assertInstanceOf(IntegrityViolation::class, $violation);
        self::assertSame(IntegrityViolationKind::Unavailable, $violation->kind);
        self::assertSame('The entry "Gone.php" cannot be read.', $violation->description);
    }

    public function testAFileThatVanishedBeforeItWasHashedIsUnavailableAndAWrongHashIsTampering(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['Helper.php' => '<?php']);

        $vanished = $this->callPrivate('hashViolation', 'Gone.php', $directory . '/Gone.php', 'sha256:' . str_repeat('a', 64), 1000);
        $changed = $this->callPrivate('hashViolation', 'Helper.php', $directory . '/Helper.php', 'sha256:' . str_repeat('a', 64), 1000);
        $intact = $this->callPrivate('hashViolation', 'Helper.php', $directory . '/Helper.php', 'sha256:' . hash('sha256', '<?php'), 1000);

        self::assertInstanceOf(IntegrityViolation::class, $vanished);
        self::assertSame(IntegrityViolationKind::Unavailable, $vanished->kind);
        self::assertInstanceOf(IntegrityViolation::class, $changed);
        self::assertSame(IntegrityViolationKind::Tampered, $changed->kind);
        self::assertNull($intact);
    }

    private function callPrivate(string $method, mixed ...$arguments): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return new \ReflectionMethod(PluginIntegrity::class, $method)->invoke(new PluginIntegrity(), ...$arguments);
        } finally {
            restore_error_handler();
        }
    }
}
