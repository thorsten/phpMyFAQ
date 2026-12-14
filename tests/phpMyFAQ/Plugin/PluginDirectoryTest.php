<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PluginDirectory::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginDirectoryTest extends TestCase
{
    use PluginFixtures;

    private function directory(): PluginDirectory
    {
        return new PluginDirectory($this->pluginRoot, new Filesystem());
    }

    #[TestWith(['../x'])]
    #[TestWith([''])]
    #[TestWith(['lower'])]
    public function testRemovingAnInvalidNameIsRefused(string $name): void
    {
        $problem = $this->directory()->remove($name);

        $this->assertIsString($problem);
        $this->assertStringContainsString('not a valid plugin name', $problem);
    }

    public function testAMissingDirectoryCountsAsRemoved(): void
    {
        $this->assertNull($this->directory()->remove('Gone'));
    }

    public function testTheDirectoryOfThePluginIsRemoved(): void
    {
        mkdir($this->pluginRoot . '/FaqTools');
        file_put_contents($this->pluginRoot . '/FaqTools/plugin.json', '{}');

        $this->assertNull($this->directory()->remove('FaqTools'));

        $this->assertDirectoryDoesNotExist($this->pluginRoot . '/FaqTools');
    }

    /**
     * On a case-insensitive file system "Faqtools" would open the directory "FaqTools": an orphan
     * row of another name must never delete it.
     */
    public function testADirectoryWhoseNameDiffersInCaseIsNeverRemoved(): void
    {
        mkdir($this->pluginRoot . '/FaqTools');
        file_put_contents($this->pluginRoot . '/FaqTools/plugin.json', '{}');

        $this->assertNull($this->directory()->remove('Faqtools'));

        $this->assertFileExists($this->pluginRoot . '/FaqTools/plugin.json');
    }

    public function testAMissingPluginRootMeansNothingIsLeftToRemove(): void
    {
        $this->assertNull(new PluginDirectory($this->pluginRoot . '/gone', new Filesystem())->remove('FaqTools'));
    }

    public function testAPluginRootThatCannotBeReadIsARefusal(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        mkdir($this->pluginRoot . '/locked/FaqTools', 0o777, true);
        chmod($this->pluginRoot . '/locked', 0o311);

        try {
            $problem = new PluginDirectory($this->pluginRoot . '/locked', new Filesystem())->remove('FaqTools');
        } finally {
            chmod($this->pluginRoot . '/locked', 0o755);
        }

        $this->assertIsString($problem);
        $this->assertStringContainsString('cannot be read', $problem);
        $this->assertDirectoryExists($this->pluginRoot . '/locked/FaqTools');
    }

    /**
     * Behind a directory without search permission the root cannot be told apart from a missing
     * one: that is a refusal, not "nothing to remove".
     */
    public function testAPluginRootBehindADirectoryThatCannotBeSearchedIsARefusal(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        mkdir($this->pluginRoot . '/closed/plugins/FaqTools', 0o777, true);
        chmod($this->pluginRoot . '/closed', 0o600);

        try {
            $problem = new PluginDirectory($this->pluginRoot . '/closed/plugins', new Filesystem())->remove('FaqTools');
        } finally {
            chmod($this->pluginRoot . '/closed', 0o755);
        }

        $this->assertIsString($problem);
        $this->assertStringContainsString('cannot be checked', $problem);
        $this->assertDirectoryExists($this->pluginRoot . '/closed/plugins/FaqTools');
    }

    public function testTheManifestOfAnInstalledDirectoryIsReturned(): void
    {
        $manifest = $this->writePlugin('FaqTools');

        $found = $this->directory()->manifest('FaqTools');

        $this->assertInstanceOf(PluginManifest::class, $found);
        $this->assertSame('FaqTools', $found->name);
        $this->assertSame($manifest->version, $found->version);
    }

    public function testTheManifestOfAnInvalidNameIsNeverLookedUp(): void
    {
        $this->assertSame('"../x" is not a valid plugin name.', $this->directory()->manifest('../x'));
    }

    public function testAMissingManifestIsReportedAsText(): void
    {
        $problem = $this->directory()->manifest('FaqTools');

        $this->assertIsString($problem);
        $this->assertStringContainsString('plugin.json', $problem);
    }

    public function testARootWhoseParentsAreMissingToo(): void
    {
        $this->assertNull(new PluginDirectory($this->pluginRoot . '/a/b/c', new Filesystem())->remove('FaqTools'));
    }

    public function testASymbolicLinkIsNotFollowedAndLeftForTheAdministrator(): void
    {
        mkdir($this->pluginRoot . '/elsewhere');
        file_put_contents($this->pluginRoot . '/elsewhere/keep.txt', 'x');
        symlink($this->pluginRoot . '/elsewhere', $this->pluginRoot . '/FaqTools');

        $problem = $this->directory()->remove('FaqTools');

        $this->assertIsString($problem);
        $this->assertStringContainsString('is a symbolic link and was not followed', $problem);
        $this->assertFileExists($this->pluginRoot . '/elsewhere/keep.txt');
        $this->assertTrue(is_link($this->pluginRoot . '/FaqTools'));
    }

    public function testADirectoryThatCannotBeDeletedIsReportedWithTheReason(): void
    {
        mkdir($this->pluginRoot . '/FaqTools');
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('remove')->willThrowException(new \Symfony\Component\Filesystem\Exception\IOException('Permission denied.'));

        $problem = new PluginDirectory($this->pluginRoot, $filesystem)->remove('FaqTools');

        $this->assertIsString($problem);
        $this->assertStringContainsString('could not be removed: Permission denied. Remove it by hand.', $problem);
    }
}
