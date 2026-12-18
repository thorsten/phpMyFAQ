<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginDiscovery::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginDiscoveryTest extends TestCase
{
    use PluginFixtures;

    public function testItReadsTheManifestOfEveryPluginDirectoryByName(): void
    {
        $second = $this->uniquePluginName('Zeta');
        $first = $this->uniquePluginName('Alpha');
        $this->writePlugin($second);
        $this->writePlugin($first, ['version' => '2.3.4']);

        $manifests = new PluginDiscovery($this->pluginRoot . '/')->manifests();

        $this->assertSame([$first, $second], array_keys($manifests));
        $this->assertInstanceOf(PluginManifest::class, $manifests[$first]);
        $this->assertSame('2.3.4', $manifests[$first]->version);
    }

    public function testADirectoryWithoutAManifestNeedsMigration(): void
    {
        mkdir($this->pluginRoot . '/HelloWorld');
        file_put_contents(
            $this->pluginRoot . '/HelloWorld/HelloWorldPlugin.php',
            "<?php\n\nexit('v1 plugin code must never be included');\n",
        );

        $this->assertSame(['HelloWorld' => null], new PluginDiscovery($this->pluginRoot)->manifests());
    }

    public function testAnInvalidManifestIsReportedInsteadOfThrown(): void
    {
        mkdir($this->pluginRoot . '/Broken');
        file_put_contents($this->pluginRoot . '/Broken/plugin.json', '{"name": "SomethingElse"}');

        $manifests = new PluginDiscovery($this->pluginRoot)->manifests();

        $this->assertInstanceOf(InvalidManifest::class, $manifests['Broken']);
        $this->assertStringContainsString('SomethingElse', $manifests['Broken']->getMessage());
    }

    public function testFilesInThePluginRootAreIgnored(): void
    {
        file_put_contents($this->pluginRoot . '/README.md', 'Plugins live here.');
        file_put_contents($this->pluginRoot . '/plugin.json', '{}');

        $this->assertSame([], new PluginDiscovery($this->pluginRoot)->manifests());
    }

    public function testAMissingPluginRootHasNoPlugins(): void
    {
        $this->assertSame([], new PluginDiscovery($this->pluginRoot . '/does-not-exist')->manifests());
    }

    public function testNoPluginCodeIsIncluded(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);

        new PluginDiscovery($this->pluginRoot)->manifests();

        $this->assertFalse(class_exists($manifest->entry, false));
    }

    /**
     * Ruling of Task 2.1: two names with the same slug would share settings, rights and routes, so
     * neither of them is offered.
     */
    public function testPluginsWhoseNamesShareASlugAreBothInvalid(): void
    {
        $this->skipUnlessCaseSensitive();
        $suffix = bin2hex(random_bytes(4));
        $upper = 'ABc' . $suffix;
        $lower = 'Abc' . $suffix;
        $other = $this->uniquePluginName('Other');
        $this->writePlugin($upper);
        $this->writePlugin($lower);
        $this->writePlugin($other);

        $manifests = new PluginDiscovery($this->pluginRoot)->manifests();

        $this->assertInstanceOf(PluginManifest::class, $manifests[$other]);
        foreach ([$upper, $lower] as $name) {
            $this->assertInstanceOf(InvalidManifest::class, $manifests[$name]);
            $this->assertStringContainsString(PluginManifest::slugOf($name), $manifests[$name]->getMessage());
        }
    }

    public function testASymbolicLinkInThePluginRootIsInvalid(): void
    {
        $target = $this->uniquePluginName('Target');
        $manifest = $this->writePlugin($target);
        $outside = sys_get_temp_dir() . '/pmf-plugin-outside-' . bin2hex(random_bytes(6));
        rename($manifest->directory, $outside);
        symlink($outside, $this->pluginRoot . '/' . $target);

        try {
            $manifests = new PluginDiscovery($this->pluginRoot)->manifests();
        } finally {
            unlink($this->pluginRoot . '/' . $target);
            new \Symfony\Component\Filesystem\Filesystem()->remove($outside);
        }

        $this->assertInstanceOf(InvalidManifest::class, $manifests[$target]);
        $this->assertStringContainsString('symbolic link', $manifests[$target]->getMessage());
    }
}
