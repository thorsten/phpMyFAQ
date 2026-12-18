<?php

declare(strict_types=1);

namespace phpMyFAQ\Command;

use phpMyFAQ\Core\Error;
use phpMyFAQ\Plugin\PluginCapability;
use phpMyFAQ\Plugin\PluginException;
use phpMyFAQ\Plugin\PluginFileHashes;
use phpMyFAQ\Plugin\PluginIntegrity;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginSkeleton;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PluginCreateCommand::class)]
#[CoversClass(PluginSkeleton::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginCreateCommandTest extends TestCase
{
    private string $pluginDirectory;

    /** Stands in for the plugin directory of the installation; created and removed by this test. */
    private string $installedRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pluginDirectory = sys_get_temp_dir() . '/pmf-plugin-create-' . bin2hex(random_bytes(6));
        mkdir($this->pluginDirectory, 0o777, true);
        $this->installedRoot = $this->pluginDirectory . '-installed';
        mkdir($this->installedRoot, 0o777, true);
    }

    protected function tearDown(): void
    {
        $outside = $this->pluginDirectory . '-outside';
        $filesystem = new Filesystem();
        $filesystem->remove([$this->pluginDirectory, $this->installedRoot, $outside, $this->pluginDirectory . '-link']);
        parent::tearDown();
    }

    public function testItWritesTheSkeleton(): void
    {
        [$exitCode, $output] = $this->create('FaqBadges');

        $this->assertSame(Command::SUCCESS, $exitCode, $output);
        foreach ([
            'plugin.json',
            'FaqBadgesPlugin.php',
            'FaqBadgesSubscriber.php',
            'tests/FaqBadgesPluginTest.php',
            'translations/language_en.php',
        ] as $file) {
            $this->assertFileExists($this->pluginDirectory . '/FaqBadges/' . $file);
        }
        $this->assertStringContainsString('phpmyfaq:plugin:install FaqBadges', $output);
    }

    public function testTheGeneratedManifestIsValid(): void
    {
        $this->create('FaqBadges', ['--author' => 'Jane Doe']);

        $manifest = PluginManifest::fromFile($this->pluginDirectory . '/FaqBadges/plugin.json');

        $this->assertSame('FaqBadges', $manifest->name);
        $this->assertSame('faq-badges', $manifest->slug());
        $this->assertSame('0.1.0', $manifest->version);
        $this->assertSame('Jane Doe', $manifest->author);
        $this->assertSame('phpMyFAQ\\Plugin\\FaqBadges\\FaqBadgesPlugin', $manifest->entry);
        $this->assertSame([PluginCapability::Subscribers, PluginCapability::Translations], $manifest->capabilities);
        $this->assertTrue($manifest->supports('4.3.0'));
    }

    public function testTheGeneratedPluginPassesTheIntegrityCheck(): void
    {
        $this->create('FaqBadges');
        $manifest = PluginManifest::fromFile($this->pluginDirectory . '/FaqBadges/plugin.json');

        $result = new PluginIntegrity()->verify($manifest);

        $this->assertSame([], $result->violations());
        $this->assertTrue($result->passed());
        $this->assertSame(
            [
                'FaqBadgesPlugin.php',
                'FaqBadgesSubscriber.php',
                'tests/FaqBadgesPluginTest.php',
                'translations/language_en.php',
            ],
            array_keys($manifest->files),
        );
        $this->assertSame(PluginFileHashes::compute($manifest->directory), $manifest->files);
    }

    public function testTheGeneratedPhpFilesHaveNoSyntaxError(): void
    {
        $this->create('FaqBadges');

        foreach ([
            'FaqBadgesPlugin.php',
            'FaqBadgesSubscriber.php',
            'tests/FaqBadgesPluginTest.php',
            'translations/language_en.php',
        ] as $file) {
            $this->assertSame(
                0,
                $this->execute([PHP_BINARY, '-l', $this->pluginDirectory . '/FaqBadges/' . $file], $lines),
                $lines,
            );
        }
    }

    /** The generated test file is valid PHP and passes when PHPUnit runs it. */
    public function testTheGeneratedTestPasses(): void
    {
        $this->create('FaqBadges');

        $this->assertGeneratedTestPasses('FaqBadges');
    }

    /** @return array<string, array{string}> */
    public static function namesThatAreReservedWordsOrAlmostSo(): array
    {
        return [
            'Class' => ['Class'],
            'Enum' => ['Enum'],
            'Static' => ['Static'],
            'Match' => ['Match'],
            'Abstract' => ['Abstract'],
            'digits' => ['Plugin2Go'],
            'name ends in Plugin' => ['MyPlugin'],
        ];
    }

    #[DataProvider('namesThatAreReservedWordsOrAlmostSo')]
    public function testANameThatIsAPhpKeywordStillGivesAWorkingPlugin(string $name): void
    {
        [$exitCode, $output] = $this->create($name);

        $this->assertSame(Command::SUCCESS, $exitCode, $output);
        $this->assertTrue(
            new PluginIntegrity()
                ->verify(PluginManifest::fromFile($this->pluginDirectory . '/' . $name . '/plugin.json'))
                ->passed(),
        );
        $this->assertGeneratedTestPasses($name);
    }

    public function testItRefusesAnExistingDirectoryAndLeavesItAlone(): void
    {
        mkdir($this->pluginDirectory . '/FaqBadges');
        file_put_contents($this->pluginDirectory . '/FaqBadges/keep.txt', 'mine');

        [$exitCode, $output] = $this->create('FaqBadges');

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('already exists', $output);
        $this->assertSame(
            ['keep.txt'],
            array_values(array_diff(scandir($this->pluginDirectory . '/FaqBadges'), ['.', '..'])),
        );
        $this->assertSame('mine', file_get_contents($this->pluginDirectory . '/FaqBadges/keep.txt'));
    }

    public function testItRefusesAnExistingFileOfThatName(): void
    {
        file_put_contents($this->pluginDirectory . '/FaqBadges', 'a file');

        [$exitCode, $output] = $this->create('FaqBadges');

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('already exists', $output);
        $this->assertSame('a file', file_get_contents($this->pluginDirectory . '/FaqBadges'));
    }

    public function testItRefusesADirectoryThatDiffersOnlyInCase(): void
    {
        mkdir($this->pluginDirectory . '/FaqBadges');

        [$exitCode, $output] = $this->create('Faqbadges');

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('already exists', $output);
        $this->assertSame(['FaqBadges'], array_values(array_diff(scandir($this->pluginDirectory), ['.', '..'])));
    }

    public function testItRefusesASymbolicLinkOfThatNameAndWritesNothingThroughIt(): void
    {
        $outside = $this->pluginDirectory . '-outside';
        mkdir($outside);
        symlink($outside, $this->pluginDirectory . '/FaqBadges');

        [$exitCode, $output] = $this->create('FaqBadges');

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('already exists', $output);
        $this->assertSame([], array_values(array_diff(scandir($outside), ['.', '..'])));
        $this->assertTrue(is_link($this->pluginDirectory . '/FaqBadges'));
    }

    public function testItRefusesADanglingSymbolicLinkOfThatName(): void
    {
        symlink($this->pluginDirectory . '-gone', $this->pluginDirectory . '/FaqBadges');

        [$exitCode] = $this->create('FaqBadges');

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertFalse(file_exists($this->pluginDirectory . '-gone'));
    }

    public function testASymbolicLinkAsPluginDirectoryIsFollowedToItsRealDirectory(): void
    {
        symlink($this->pluginDirectory, $this->pluginDirectory . '-link');

        $command = new PluginCreateCommand(new Filesystem(), $this->installedRoot);
        $exitCode = $command->run(new ArrayInput([
            'name' => 'FaqBadges',
            '--dir' => $this->pluginDirectory . '-link',
        ]), new BufferedOutput());

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertFileExists($this->pluginDirectory . '/FaqBadges/plugin.json');
        $this->assertTrue(
            new PluginIntegrity()
                ->verify(PluginManifest::fromFile($this->pluginDirectory . '/FaqBadges/plugin.json'))
                ->passed(),
        );
    }

    /** The plugin directory of this installation holds the bundled plugins; its names are taken, wherever --dir points. */
    public function testItRefusesTheNameOfAPluginOfThisInstallation(): void
    {
        $installed = $this->installedRoot . '/Collides';
        mkdir($installed, 0o777, true);

        try {
            [$exitCode, $output] = $this->create('Collides');
        } finally {
            rmdir($installed);
        }

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('already exists', $output);
        $this->assertSame([], array_values(array_diff(scandir($this->pluginDirectory), ['.', '..'])));
    }

    /** @return array<string, array{string}> */
    public static function invalidNames(): array
    {
        return [
            'lower case start' => ['faqBadges'],
            'path traversal' => ['../Evil'],
            'path traversal only' => ['..'],
            'dot' => ['.'],
            'slash' => ['Faq/Badges'],
            'backslash' => ['Faq\\Badges'],
            'absolute path' => ['/tmp/Evil'],
            'hyphen' => ['Faq-Badges'],
            'space' => ['Faq Badges'],
            'newline at the end' => ["FaqBadges\n"],
            'NUL byte' => ["Faq\0Badges"],
            'non ASCII letter' => ['FaqBädges'],
            'one character' => ['F'],
            'empty' => [''],
            'digit start' => ['1Badges'],
            'too long' => ['A' . str_repeat('b', 64)],
            // 45 characters pass the pattern, but "plugin.<slug>.0.1.0" must fit into 50 characters
            'slug too long for the migration key' => ['A' . str_repeat('Bc', 22)],
            'reserved name' => ['Testing'],
            'reserved name in other case' => ['CORE'],
        ];
    }

    #[DataProvider('invalidNames')]
    public function testItRefusesAnInvalidNameAndWritesNothing(string $name): void
    {
        [$exitCode, $output] = $this->create($name);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('is not a valid plugin name', $output);
        $this->assertSame([], array_values(array_diff(scandir($this->pluginDirectory), ['.', '..'])));
        $this->assertFileDoesNotExist(dirname($this->pluginDirectory) . '/Evil');
    }

    public function testItRefusesAMissingPluginDirectory(): void
    {
        [$exitCode, $output] = $this->create('FaqBadges', ['--dir' => $this->pluginDirectory . '/missing']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('does not exist', $output);
        $this->assertDirectoryDoesNotExist($this->pluginDirectory . '/missing');
    }

    public function testItRefusesAPluginDirectoryThatIsAFile(): void
    {
        file_put_contents($this->pluginDirectory . '/file', 'x');

        [$exitCode, $output] = $this->create('FaqBadges', ['--dir' => $this->pluginDirectory . '/file']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('does not exist', $output);
    }

    /** @return array<string, array{string}> */
    public static function hostileAuthors(): array
    {
        return [
            'comment end' => ['Eve */ ?> <?php system($_GET["c"]); /*'],
            'php tag' => ['<?php echo 1; ?>'],
            'quotes and backslashes' => ['Eve "the" \\ \'hacker\' \\u0022'],
            'json breakout' => ['Eve", "entry": "phpMyFAQ\\\\Plugin\\\\Other\\\\Evil'],
            'heredoc end' => ['PHP; PHP'],
            'html' => ['<script>alert(1)</script> & co'],
            'unicode' => ['Jörg Müller 日本語'],
            'dollar and braces' => ['${evil} {$evil}'],
        ];
    }

    #[DataProvider('hostileAuthors')]
    public function testAHostileAuthorStaysDataInTheManifestAndNeverReachesPhp(string $author): void
    {
        [$exitCode, $output] = $this->create('FaqBadges', ['--author' => $author]);

        $this->assertSame(Command::SUCCESS, $exitCode, $output);
        $manifestFile = $this->pluginDirectory . '/FaqBadges/plugin.json';
        $manifest = PluginManifest::fromFile($manifestFile);
        $this->assertSame($author, $manifest->author);
        $this->assertSame('phpMyFAQ\\Plugin\\FaqBadges\\FaqBadgesPlugin', $manifest->entry);
        $this->assertSame([PluginCapability::Subscribers, PluginCapability::Translations], $manifest->capabilities);
        $this->assertTrue(
            new PluginIntegrity()
                ->verify($manifest)
                ->passed(),
        );
        foreach ([
            'FaqBadgesPlugin.php',
            'FaqBadgesSubscriber.php',
            'tests/FaqBadgesPluginTest.php',
            'translations/language_en.php',
        ] as $file) {
            $contents = (string) file_get_contents($this->pluginDirectory . '/FaqBadges/' . $file);
            $this->assertStringNotContainsString($author, $contents);
        }
    }

    /** @return array<string, array{string}> */
    public static function authorsThatAreRefused(): array
    {
        return [
            'newline' => ["Eve\nBob"],
            'carriage return' => ["Eve\rBob"],
            'NUL' => ["Eve\0Bob"],
            'escape' => ["Eve\x1b[31m"],
            'invalid UTF-8' => ["Eve\xff"],
            'too long' => [str_repeat('a', 201)],
        ];
    }

    #[DataProvider('authorsThatAreRefused')]
    public function testItRefusesAnAuthorWithControlCharactersOrBadEncodingAndWritesNothing(string $author): void
    {
        [$exitCode, $output] = $this->create('FaqBadges', ['--author' => $author]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('author', $output);
        $this->assertSame([], array_values(array_diff(scandir($this->pluginDirectory), ['.', '..'])));
    }

    public function testAFailureMidwayRemovesWhatTheCommandCreated(): void
    {
        $filesystem = new class extends Filesystem {
            private int $written = 0;

            public function dumpFile(string $filename, $content): void
            {
                if (++$this->written === 3) {
                    throw new IOException('disk full: ' . $filename);
                }

                parent::dumpFile($filename, $content);
            }
        };

        $output = new BufferedOutput();
        $exitCode = new PluginCreateCommand($filesystem, $this->installedRoot)->run(new ArrayInput([
            'name' => 'FaqBadges',
            '--dir' => $this->pluginDirectory,
        ]), $output);

        $this->assertSame(Command::FAILURE, $exitCode);
        $text = (string) preg_replace('/\s+/', ' ', $output->fetch());
        $this->assertStringContainsString('could not be written', $text);
        $this->assertStringContainsString('disk full', $text);
        $this->assertSame([], array_values(array_diff(scandir($this->pluginDirectory), ['.', '..'])));
    }

    public function testAnIncompleteDirectoryThatCannotBeRemovedIsReported(): void
    {
        $filesystem = new class extends Filesystem {
            public function dumpFile(string $filename, $content): void
            {
                throw new IOException('disk full');
            }

            public function remove(string|iterable $files): void
            {
                throw new IOException('busy');
            }
        };

        $output = new BufferedOutput();
        $exitCode = new PluginCreateCommand($filesystem, $this->installedRoot)->run(new ArrayInput([
            'name' => 'FaqBadges',
            '--dir' => $this->pluginDirectory,
        ]), $output);

        $text = (string) preg_replace('/\s+/', ' ', $output->fetch());
        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('disk full', $text);
        $this->assertStringContainsString('could not be removed (busy); delete it by hand', $text);
    }

    public function testAnErrorExceptionOfTheErrorHandlerEndsAsFailureToo(): void
    {
        $filesystem = new class extends Filesystem {
            public function dumpFile(string $filename, $content): void
            {
                throw new \ErrorException('file_put_contents(): failed to open stream');
            }
        };

        $output = new BufferedOutput();
        $exitCode = new PluginCreateCommand($filesystem, $this->installedRoot)->run(new ArrayInput([
            'name' => 'FaqBadges',
            '--dir' => $this->pluginDirectory,
        ]), $output);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString(
            'failed to open stream',
            (string) preg_replace('/\s+/', ' ', $output->fetch()),
        );
        $this->assertSame([], array_values(array_diff(scandir($this->pluginDirectory), ['.', '..'])));
    }

    public function testAPluginDirectoryThatCannotBeWrittenEndsAsFailure(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root can write into a read-only directory.');
        }
        chmod($this->pluginDirectory, 0o555);

        try {
            [$exitCode, $output] = $this->create('FaqBadges');
        } finally {
            chmod($this->pluginDirectory, 0o755);
        }

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('could not be written', $output);
        $this->assertSame([], array_values(array_diff(scandir($this->pluginDirectory), ['.', '..'])));
    }

    public function testTheErrorHandlerOfTheCallerIsRestored(): void
    {
        $handler = static fn(): bool => false;
        set_error_handler($handler);
        try {
            $this->create('FaqBadges');
            $current = set_error_handler(static fn(): bool => false);
            restore_error_handler();
        } finally {
            restore_error_handler();
        }

        $this->assertSame($handler, $current);
    }

    /** @return array<string, array{bool}> */
    public static function errorHandlers(): array
    {
        return ['without the error handler of phpMyFAQ' => [false], 'with the error handler of phpMyFAQ' => [true]];
    }

    #[DataProvider('errorHandlers')]
    public function testAPluginDirectoryThatCannotBeReadEndsAsFailureAndWritesNothing(bool $withErrorHandler): void
    {
        $this->skipAsRoot();
        $unreadable = $this->pluginDirectory . '/unreadable';
        mkdir($unreadable, 0o300);

        try {
            [$exitCode, $output] = $this->createWith($withErrorHandler, 'FaqBadges', ['--dir' => $unreadable]);
        } finally {
            chmod($unreadable, 0o755);
        }

        $this->assertSame(Command::FAILURE, $exitCode);
        // The message is wrapped at 120 columns, also inside a long path: compare without white space.
        $this->assertStringContainsString(
            (string) preg_replace('/\s+/', '', 'The plugin directory "' . realpath($unreadable) . '" cannot be read.'),
            (string) preg_replace('/\s+/', '', $output),
        );
        $this->assertSame([], array_values(array_diff(scandir($unreadable), ['.', '..'])));
    }

    #[DataProvider('errorHandlers')]
    public function testAnInstalledPluginRootThatCannotBeReadEndsAsFailureAndWritesNothing(bool $withErrorHandler): void
    {
        $this->skipAsRoot();
        $installed = $this->installedRoot;
        chmod($installed, 0o300);

        try {
            [$exitCode, $output] = $this->createWith($withErrorHandler, 'FaqBadges');
        } finally {
            chmod($installed, 0o755);
        }

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('cannot be read.', $output);
        $this->assertSame([], array_values(array_diff(scandir($this->pluginDirectory), ['.', '..'])));
    }

    /** A fresh checkout has no plugin root of the installation yet: nothing there can collide. */
    public function testAMissingInstalledPluginRootIsNoError(): void
    {
        $installed = $this->installedRoot;
        $moved = $installed . '-moved';
        rename($installed, $moved);

        try {
            [$exitCode, $output] = $this->create('FaqBadges');
        } finally {
            rename($moved, $installed);
        }

        $this->assertSame(Command::SUCCESS, $exitCode, $output);
    }

    public function testMkdirReportsTheReasonAndAnExistingEntryAsAlreadyExisting(): void
    {
        $mkdir = new ReflectionMethod(PluginCreateCommand::class, 'createDirectory');
        $command = new PluginCreateCommand(new Filesystem(), $this->installedRoot);
        file_put_contents($this->pluginDirectory . '/file', 'x');

        $this->assertMessage('already exists', fn() => $mkdir->invoke($command, $this->pluginDirectory));
        $this->assertMessage('already exists', fn() => $mkdir->invoke($command, $this->pluginDirectory . '/file'));
        $this->assertMessage('Not a directory', fn() => $mkdir->invoke($command, $this->pluginDirectory . '/file/x'));
        $this->assertMessage('No such file or directory', fn() => $mkdir->invoke(
            $command,
            $this->pluginDirectory . '/a/b',
        ));
    }

    public function testTheGeneratedTranslationAndTheFallbackDiffer(): void
    {
        $this->create('FaqBadges');

        $this->assertStringContainsString(
            "'Hello'",
            (string) file_get_contents($this->pluginDirectory . '/FaqBadges/translations/language_en.php'),
        );
        $this->assertStringNotContainsString(
            "'Hello'",
            (string) file_get_contents($this->pluginDirectory . '/FaqBadges/FaqBadgesSubscriber.php'),
        );
    }

    public function testTheSkeletonRefusesAnInvalidName(): void
    {
        $this->expectException(PluginException::class);

        PluginSkeleton::forName('../Evil');
    }

    /**
     * @param array<string, string> $options
     * @return array{int, string}
     */
    private function create(string $name, array $options = []): array
    {
        $command = new PluginCreateCommand(new Filesystem(), $this->installedRoot);
        $output = new BufferedOutput();
        $exitCode = $command->run(new ArrayInput([
            'name' => $name,
            '--dir' => $this->pluginDirectory,
            ...$options,
        ]), $output);

        return [$exitCode, (string) preg_replace('/\s+/', ' ', $output->fetch())];
    }

    private function assertGeneratedTestPasses(string $name): void
    {
        $root = dirname(__DIR__, 3);
        $status = $this->execute([
            PHP_BINARY,
            $root . '/phpmyfaq/src/libs/bin/phpunit',
            '--no-configuration',
            '--no-coverage',
            '--bootstrap',
            $root . '/tests/bootstrap.php',
            $this->pluginDirectory . '/' . $name . '/tests',
        ], $lines);

        $this->assertSame(0, $status, $lines);
        $this->assertMatchesRegularExpression('/OK \(\d+ tests?, \d+ assertions?\)/', $lines);
    }

    private function skipAsRoot(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root reads every directory.');
        }
    }

    private function assertMessage(string $expected, callable $call): void
    {
        try {
            $call();
            $this->fail('A RuntimeException was expected.');
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString($expected, $runtimeException->getMessage());
        }
    }

    /**
     * @param array<string, string> $options
     * @return array{int, string}
     */
    private function createWith(bool $errorHandler, string $name, array $options = []): array
    {
        if (!$errorHandler) {
            return $this->create($name, $options);
        }

        set_error_handler(Error::errorHandler(...));
        try {
            return $this->create($name, $options);
        } finally {
            restore_error_handler();
        }
    }

    /** @param list<string> $command */
    private function execute(array $command, ?string &$lines = null): int
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        $this->assertIsResource($process);
        $lines = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process);
    }
}
