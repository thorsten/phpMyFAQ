<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginRootPath::class)]
#[UsesClass(PluginLoader::class)]
final class PluginRootPathTest extends TestCase
{
    use PluginFixtures;

    public function testThePluginDirectoryIsShownRelativeToTheInstallation(): void
    {
        $rootPath = new PluginRootPath($this->pluginRoot, '/nonexistent-root', '/nonexistent-content');

        self::assertSame(
            'Plugin manifest "content/plugins/Broken/plugin.json" must be a JSON object.',
            $rootPath->shorten(sprintf('Plugin manifest "%s/Broken/plugin.json" must be a JSON object.', $this->pluginRoot)),
        );
    }

    public function testTheRealPathOfThePluginDirectoryIsShortenedToo(): void
    {
        $link = sys_get_temp_dir() . '/pmf-plugin-root-link-' . bin2hex(random_bytes(4));
        symlink($this->pluginRoot, $link);

        try {
            $rootPath = new PluginRootPath($link, '/nonexistent-root', '/nonexistent-content');
            $real = (string) realpath($this->pluginRoot);

            self::assertSame('content/plugins/A and content/plugins/B', $rootPath->shorten($real . '/A and ' . $link . '/B'));
        } finally {
            unlink($link);
        }
    }

    public function testTextWithoutThePluginDirectoryStaysAsItIs(): void
    {
        self::assertSame('Requires phpMyFAQ >=9.0', new PluginRootPath($this->pluginRoot, '/nonexistent-root', '/nonexistent-content')->shorten('Requires phpMyFAQ >=9.0'));
        self::assertSame('/etc/passwd', new PluginRootPath('/nonexistent/plugins', '/nonexistent-root', '/nonexistent-content')->shorten('/etc/passwd'));
    }

    /**
     * A TypeError raised in plugin code names a core file: "called in /abs/.../src/... on line N".
     */
    public function testTheInstallationRootAndTheContentDirectoryAreShownRelativeToo(): void
    {
        $root = $this->pluginRoot . '/installation';
        $content = $this->pluginRoot . '/data';
        mkdir($root . '/src', 0o777, true);
        mkdir($content . '/plugins', 0o777, true);
        $rootPath = new PluginRootPath($content . '/plugins', $root, $content);

        self::assertSame(
            'Argument #1 must be of type string, called in src/Plugin/Loader.php on line 12; '
            . 'see content/plugins/Demo/plugin.json and content/core/config/x.php',
            $rootPath->shorten(sprintf(
                'Argument #1 must be of type string, called in %s/src/Plugin/Loader.php on line 12; '
                . 'see %s/plugins/Demo/plugin.json and %s/core/config/x.php',
                $root,
                $content,
                $content,
            )),
        );
    }

    public function testOnlyWholeDirectoryNamesAreReplaced(): void
    {
        $rootPath = new PluginRootPath($this->pluginRoot . '/plugins', $this->pluginRoot . '/root', '/nonexistent');

        self::assertSame(
            'content/plugins/A and ' . $this->pluginRoot . '/plugins2/B and ' . $this->pluginRoot . '/rootless/C',
            $rootPath->shorten(sprintf(
                '%1$s/plugins/A and %1$s/plugins2/B and %1$s/rootless/C',
                $this->pluginRoot,
            )),
        );
    }

    public function testAPathWithoutATrailingSeparatorIsShownAsTheBareDirectory(): void
    {
        $rootPath = new PluginRootPath($this->pluginRoot, '/nonexistent-root', '/nonexistent-content');

        self::assertSame('content/plugins', $rootPath->shorten($this->pluginRoot));
        self::assertSame('in content/plugins, not elsewhere', $rootPath->shorten('in ' . $this->pluginRoot . ', not elsewhere'));
    }

    public function testDirectoriesThatAreTheFileSystemRootShortenNothing(): void
    {
        $rootPath = new PluginRootPath('/', '/', '/');

        self::assertSame('/etc/passwd and /tmp/x', $rootPath->shorten('/etc/passwd and /tmp/x'));
    }
}
