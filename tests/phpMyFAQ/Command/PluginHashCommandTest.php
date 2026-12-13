<?php

declare(strict_types=1);

namespace phpMyFAQ\Command;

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
        self::assertStringContainsString('2 file hashes written', $tester->getDisplay());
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
        self::assertStringContainsString('is not a directory', $tester->getDisplay());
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
        self::assertStringContainsString('symbolic link', $tester->getDisplay());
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
        self::assertStringContainsString('plugin.json was not changed', $tester->getDisplay());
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
        $manifest = json_decode((string) file_get_contents($directory . '/plugin.json'), false, 512, JSON_THROW_ON_ERROR);
        $manifest->requires = new \stdClass();
        $manifest->extra = (object) ['ratio' => 1.0, 'options' => new \stdClass(), 'list' => []];
        file_put_contents($directory . '/plugin.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION));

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
        self::assertSame(['SamplePlugin.php'], array_keys(PluginManifest::fromFile($directory . '/plugin.json')->files));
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
        self::assertStringContainsString('symbolic link', $tester->getDisplay());
        self::assertFileExists($temporary);
        self::assertSame($before, file_get_contents($directory . '/plugin.json'));
    }
}
