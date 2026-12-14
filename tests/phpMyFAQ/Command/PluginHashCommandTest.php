<?php

declare(strict_types=1);

namespace phpMyFAQ\Command;

use phpMyFAQ\Plugin\PluginException;
use phpMyFAQ\Plugin\PluginFileHashes;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\SealedPluginFixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(PluginHashCommand::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginHashCommandTest extends TestCase
{
    use SealedPluginFixtures;

    public function testTheFilesBlockIsRewrittenAndEveryOtherKeyIsKept(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['assets/style.css' => 'body{}']);
        file_put_contents($directory . '/assets/new.js', 'alert(1)');
        unlink($directory . '/assets/style.css');

        $tester = new CommandTester(new PluginHashCommand());
        $exitCode = $tester->execute(['directory' => $directory . '/']);

        $manifest = json_decode(
            (string) file_get_contents($directory . '/plugin.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(['SamplePlugin.php', 'assets/new.js'], array_keys($manifest['files']));
        self::assertSame('sha256:' . hash('sha256', 'alert(1)'), $manifest['files']['assets/new.js']);
        self::assertSame('Sample', $manifest['name']);
        self::assertSame('>=4.0', $manifest['phpmyfaq']);
        self::assertStringContainsString(
            '2 file hashes written',
            (string) preg_replace('/\s+/', ' ', $tester->getDisplay()),
        );
        self::assertStringEndsWith("}\n", (string) file_get_contents($directory . '/plugin.json'));
    }

    public function testADirectoryWithoutManifestFails(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        unlink($directory . '/plugin.json');

        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::FAILURE, $tester->execute(['directory' => $directory]));
        self::assertStringContainsString('plugin.json', $tester->getDisplay());
    }

    public function testAManifestThatIsNotAJsonObjectFails(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        file_put_contents($directory . '/plugin.json', '[1, 2');

        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::FAILURE, $tester->execute(['directory' => $directory]));
        self::assertSame('[1, 2', file_get_contents($directory . '/plugin.json'));
    }

    public function testASymbolicLinkFailsAndLeavesTheManifestUntouched(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $before = file_get_contents($directory . '/plugin.json');
        symlink('/etc/hostname', $directory . '/link.txt');

        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::FAILURE, $tester->execute(['directory' => $directory]));
        self::assertStringContainsString('link.txt', $tester->getDisplay());
        self::assertSame($before, file_get_contents($directory . '/plugin.json'));
    }

    public function testThePrintedBlockIsTheWrittenOne(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['a.txt' => 'a']);

        $tester = new CommandTester(new PluginHashCommand());
        $tester->execute(['directory' => $directory]);

        self::assertStringContainsString(
            '"a.txt": "' . PluginFileHashes::of($directory . '/a.txt') . '"',
            $tester->getDisplay(),
        );
    }

    public function testAPathThatIsNoDirectoryFails(): void
    {
        $directory = $this->writeSealedPlugin('Sample');

        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::FAILURE, $tester->execute(['directory' => $directory . '/plugin.json']));
        self::assertStringContainsString(
            'is not a directory',
            (string) preg_replace('/\s+/', ' ', $tester->getDisplay()),
        );
    }

    public function testALinkedManifestIsNeitherReadNorReplaced(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $target = $this->pluginRoot . '/elsewhere.json';
        rename($directory . '/plugin.json', $target);
        $before = file_get_contents($target);
        symlink($target, $directory . '/plugin.json');

        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::FAILURE, $tester->execute(['directory' => $directory]));
        self::assertStringContainsString('symbolic link', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertTrue(is_link($directory . '/plugin.json'));
        self::assertSame($before, file_get_contents($target));
    }

    public function testAManifestThatWouldBeInvalidIsNotWritten(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $this->writeManifest('Sample', ['name' => 'Other']);
        $before = file_get_contents($directory . '/plugin.json');

        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::FAILURE, $tester->execute(['directory' => $directory]));
        self::assertStringContainsString(
            'plugin.json was not changed',
            (string) preg_replace('/\s+/', ' ', $tester->getDisplay()),
        );
        self::assertSame($before, file_get_contents($directory . '/plugin.json'));
    }

    public function testTheWrittenManifestIsValidAndKeepsItsPermissionsAndNoTemporaryFileIsLeft(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        chmod($directory . '/plugin.json', 0o640);

        $tester = new CommandTester(new PluginHashCommand());
        $tester->execute(['directory' => $directory]);

        clearstatcache();
        self::assertSame(0o640, fileperms($directory . '/plugin.json') & 0o777);
        self::assertSame(
            PluginFileHashes::compute($directory),
            PluginManifest::fromFile($directory . '/plugin.json')->files,
        );
        self::assertSame(
            ['SamplePlugin.php', 'plugin.json'],
            array_values(array_diff(scandir($directory), ['.', '..'])),
        );
    }

    public function testNumbersAndEmptyObjectsAreWrittenAsTheyWereRead(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $manifest = json_decode(
            (string) file_get_contents($directory . '/plugin.json'),
            false,
            512,
            JSON_THROW_ON_ERROR,
        );
        $manifest->requires = new \stdClass();
        $manifest->extra = (object) ['ratio' => 1.0, 'options' => new \stdClass(), 'list' => []];
        file_put_contents($directory . '/plugin.json', json_encode(
            $manifest,
            JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION,
        ));

        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::SUCCESS, $tester->execute(['directory' => $directory]));
        $written = (string) file_get_contents($directory . '/plugin.json');
        self::assertStringContainsString('"requires": {}', $written);
        self::assertStringContainsString('"ratio": 1.0', $written);
        self::assertStringContainsString('"options": {}', $written);
        self::assertStringContainsString('"list": []', $written);
    }

    public function testAnEmptyDirectoryGetsAnEmptyObjectAsFilesBlock(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        unlink($directory . '/SamplePlugin.php');

        $tester = new CommandTester(new PluginHashCommand());
        $tester->execute(['directory' => $directory]);

        self::assertStringContainsString('"files": {}', (string) file_get_contents($directory . '/plugin.json'));
    }

    public function testATemporaryFileLeftByAnEarlierRunIsRemovedAndNotListed(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        file_put_contents($directory . '/.plugin.json.0123456789abcdef.tmp', '{}');

        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::SUCCESS, $tester->execute(['directory' => $directory]));
        self::assertFileDoesNotExist($directory . '/.plugin.json.0123456789abcdef.tmp');
        self::assertSame(
            ['SamplePlugin.php'],
            array_keys(PluginManifest::fromFile($directory . '/plugin.json')->files),
        );
    }

    /**
     * Only the exact name of this command's temporary files is cleaned up; anything else stays and
     * is listed, so the integrity check has nothing to leave out.
     */
    public function testAFileThatOnlyResemblesATemporaryFileIsListed(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['.plugin.json.evil.tmp' => '<?php']);

        $tester = new CommandTester(new PluginHashCommand());
        $tester->execute(['directory' => $directory]);

        self::assertArrayHasKey('.plugin.json.evil.tmp', PluginManifest::fromFile($directory . '/plugin.json')->files);
    }

    public function testPathsAreNotReadAsConsoleTags(): void
    {
        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::FAILURE, $tester->execute(['directory' => '/nonexistent/<fg=red>x']));
        self::assertStringContainsString('<fg=red>x', $tester->getDisplay());
    }

    public function testALinkedDirectoryIsRefusedBeforeAnythingInItsTargetIsTouched(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $temporary = $directory . '/.plugin.json.0123456789abcdef.tmp';
        file_put_contents($temporary, '{}');
        $before = file_get_contents($directory . '/plugin.json');
        mkdir($this->pluginRoot . '/linked');
        symlink($directory, $this->pluginRoot . '/linked/Sample');

        $tester = new CommandTester(new PluginHashCommand());

        self::assertSame(Command::FAILURE, $tester->execute(['directory' => $this->pluginRoot . '/linked/Sample/']));
        self::assertStringContainsString('symbolic link', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertFileExists($temporary);
        self::assertSame($before, file_get_contents($directory . '/plugin.json'));
    }

    public function testATemporaryFileThatCannotBeRemovedFailsTheRunAndChangesNothing(): void
    {
        $this->skipAsRoot();
        $directory = $this->writeSealedPlugin('Sample');
        $before = (string) file_get_contents($directory . '/plugin.json');
        file_put_contents($directory . '/.plugin.json.0123456789abcdef.tmp', '{}');
        chmod($directory, 0o555);

        try {
            $tester = new CommandTester(new PluginHashCommand());
            $exitCode = $tester->execute(['directory' => $directory]);
        } finally {
            chmod($directory, 0o755);
        }

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('is left from an earlier run and cannot be removed', preg_replace(
            '/\s+/',
            ' ',
            $tester->getDisplay(),
        ));
        self::assertSame($before, (string) file_get_contents($directory . '/plugin.json'));
    }

    public function testADirectoryThatCannotBeWrittenFailsWithoutChangingTheManifest(): void
    {
        $this->skipAsRoot();
        $directory = $this->writeSealedPlugin('Sample');
        $before = (string) file_get_contents($directory . '/plugin.json');
        chmod($directory, 0o555);

        try {
            $tester = new CommandTester(new PluginHashCommand());
            $exitCode = $tester->execute(['directory' => $directory]);
        } finally {
            chmod($directory, 0o755);
        }

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('could not be written', preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame($before, (string) file_get_contents($directory . '/plugin.json'));
    }

    /** The write is the last step: a failed rename leaves no temporary file behind. */
    public function testAReplacementThatCannotBeRenamedIntoPlaceLeavesNoTemporaryFile(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        mkdir($directory . '/target');
        file_put_contents($directory . '/target/inside', 'x');

        try {
            $this->callPrivate('replace', $directory . '/target', "{}\n");
            self::fail('A PluginException was expected.');
        } catch (PluginException $pluginException) {
            self::assertStringContainsString('could not be written', $pluginException->getMessage());
        }

        self::assertSame([], glob($directory . '/.plugin.json.*.tmp'));
    }

    /**
     * A manifest that is changed after the walk is read once more: it is never followed through a
     * link and never accepted when it is too big or no object.
     */
    public function testTheManifestIsReadOnlyAsAPlainSmallJsonObject(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $manifest = $directory . '/plugin.json';
        $original = (string) file_get_contents($manifest);

        self::assertSame($original, $this->callPrivate('read', $manifest));

        file_put_contents($directory . '/real.json', $original);
        unlink($manifest);
        symlink($directory . '/real.json', $manifest);
        self::assertStringContainsString('is a symbolic link', $this->messageOf('read', $manifest));
        unlink($manifest);

        file_put_contents($manifest, '[1, 2]');
        self::assertStringContainsString('has to contain a JSON object', $this->messageOf('read', $manifest));

        file_put_contents($manifest, str_repeat(' ', PluginManifest::MAX_FILE_BYTES + 1));
        self::assertStringContainsString('holds more than', $this->messageOf('read', $manifest));
    }

    private function skipAsRoot(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root changes every directory.');
        }
    }

    private function callPrivate(string $method, mixed ...$arguments): mixed
    {
        // The command runs under a handler that swallows warnings: a failing call returns false
        set_error_handler(static fn(): bool => true);

        try {
            return new \ReflectionMethod(PluginHashCommand::class, $method)->invoke(
                new PluginHashCommand(),
                ...$arguments,
            );
        } finally {
            restore_error_handler();
        }
    }

    private function messageOf(string $method, mixed ...$arguments): string
    {
        try {
            $this->callPrivate($method, ...$arguments);
        } catch (PluginException $pluginException) {
            return $pluginException->getMessage();
        }

        self::fail('A PluginException was expected.');
    }
}
