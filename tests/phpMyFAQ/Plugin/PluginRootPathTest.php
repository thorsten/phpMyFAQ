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
        $rootPath = new PluginRootPath($this->pluginRoot);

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
            $rootPath = new PluginRootPath($link);
            $real = (string) realpath($this->pluginRoot);

            self::assertSame('content/plugins/A and content/plugins/B', $rootPath->shorten($real . '/A and ' . $link . '/B'));
        } finally {
            unlink($link);
        }
    }

    public function testTextWithoutThePluginDirectoryStaysAsItIs(): void
    {
        self::assertSame('Requires phpMyFAQ >=9.0', new PluginRootPath($this->pluginRoot)->shorten('Requires phpMyFAQ >=9.0'));
        self::assertSame('/etc/passwd', new PluginRootPath('/nonexistent/plugins')->shorten('/etc/passwd'));
    }
}
