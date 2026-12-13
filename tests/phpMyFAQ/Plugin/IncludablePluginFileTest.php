<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(IncludablePluginFile::class)]
#[CoversClass(ExcludedFile::class)]
#[UsesNamespace('phpMyFAQ')]
final class IncludablePluginFileTest extends TestCase
{
    use SealedPluginFixtures;

    private function resolve(PluginManifest $manifest, string $relativePath): string|ExcludedFile
    {
        return IncludablePluginFile::resolve($manifest, (string) realpath($manifest->directory), $relativePath);
    }

    public function testAListedFileWithItsHashIsIncludable(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['Lib/Helper.php' => '<?php']);
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');

        self::assertSame(realpath($directory . '/Lib/Helper.php'), $this->resolve($manifest, 'Lib/Helper.php'));
    }

    /**
     * "new lib\helper" for the listed Lib/Helper.php: on a case-insensitive file system the file
     * exists under that spelling. That is a mistake in the plugin, not tampering: the class is not
     * loaded, and the reason is worth logging, but the plugin is not switched off for it. The same
     * decision holds on a case-sensitive file system for a second file of that spelling.
     */
    public function testAPathThatDiffersOnlyInCaseFromAListedFileIsDeclinedButIsNoViolation(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['Lib/Helper.php' => '<?php']);
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');
        if (!file_exists($directory . '/lib/helper.php')) {
            mkdir($directory . '/lib');
            file_put_contents($directory . '/lib/helper.php', '<?php');
        }

        $excluded = $this->resolve($manifest, 'lib/helper.php');

        self::assertInstanceOf(ExcludedFile::class, $excluded);
        self::assertFalse($excluded->isViolation());
        self::assertTrue($excluded->isNoteworthy());
        self::assertStringContainsString('Lib/Helper.php', $excluded->reason);
    }

    public function testAnUnlistedFileOfAnotherNameIsTampering(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');
        file_put_contents($directory . '/Shell.php', '<?php');

        $excluded = $this->resolve($manifest, 'Shell.php');

        self::assertInstanceOf(ExcludedFile::class, $excluded);
        self::assertSame(IntegrityViolationKind::Tampered, $excluded->kind);
    }

    public function testAClassWithoutFileIsNeitherAViolationNorWorthLogging(): void
    {
        $directory = $this->writeSealedPlugin('Sample');
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');

        $excluded = $this->resolve($manifest, 'Nothing.php');

        self::assertInstanceOf(ExcludedFile::class, $excluded);
        self::assertFalse($excluded->isViolation());
        self::assertFalse($excluded->isNoteworthy());
    }

    /**
     * The state cache serves only the stale-code check: whether a file may be included is decided
     * on its bytes every time, even when size and modification time were put back.
     */
    public function testAFileChangedAfterASuccessfulResolveIsRefusedEvenWithItsSizeAndTimeRestored(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['Helper.php' => '<?php // aaaa']);
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');
        $file = $directory . '/Helper.php';
        self::assertIsString($this->resolve($manifest, 'Helper.php'));
        $mtime = (int) filemtime($file);

        file_put_contents($file, '<?php // bbbb');
        touch($file, $mtime);
        clearstatcache();
        self::assertSame($mtime, filemtime($file));

        $excluded = $this->resolve($manifest, 'Helper.php');

        self::assertInstanceOf(ExcludedFile::class, $excluded);
        self::assertSame(IntegrityViolationKind::Tampered, $excluded->kind);
        self::assertStringContainsString('does not match its hash', $excluded->reason);
    }

    public function testTheCurrentHashFollowsAChangeOfTheFile(): void
    {
        $directory = $this->writeSealedPlugin('Sample', ['Helper.php' => '<?php // aaaa']);
        $file = (string) realpath($directory . '/Helper.php');
        $before = IncludablePluginFile::currentHash($file);

        file_put_contents($file, '<?php // bbbb');

        self::assertSame('sha256:' . hash('sha256', '<?php // aaaa'), $before);
        self::assertSame('sha256:' . hash('sha256', '<?php // bbbb'), IncludablePluginFile::currentHash($file));
    }
}
