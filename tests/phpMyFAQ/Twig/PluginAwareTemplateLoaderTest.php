<?php

declare(strict_types=1);

namespace phpMyFAQ\Twig;

use phpMyFAQ\Plugin\PluginTemplateLoader;
use phpMyFAQ\Plugin\PluginTemplateRefused;
use phpMyFAQ\Plugin\SealedPluginFixtures;
use phpMyFAQ\Plugin\PluginManifest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Twig\Loader\ArrayLoader;

#[CoversClass(PluginAwareTemplateLoader::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginAwareTemplateLoaderTest extends TestCase
{
    use SealedPluginFixtures;

    private function loader(): PluginAwareTemplateLoader
    {
        $directory = $this->writeSealedPlugin('Themed', ['templates/hello.twig' => 'Hello'], ['capabilities' => ['templates']]);
        $manifest = PluginManifest::fromFile($directory . '/plugin.json');
        $pluginLoader = new PluginTemplateLoader();
        $pluginLoader->addDirectory($manifest, $manifest->directory . '/templates');

        return new PluginAwareTemplateLoader(new ArrayLoader(['core.twig' => 'core']), [$pluginLoader]);
    }

    public function testCoreNamesGoToTheCoreLoaderAndPluginNamesToThePluginLoader(): void
    {
        $loader = $this->loader();

        $this->assertSame('core', $loader->getSourceContext('core.twig')->getCode());
        $this->assertSame('Hello', $loader->getSourceContext('@plugin_themed/hello.twig')->getCode());
        $this->assertStringStartsWith('plugin:sha256:', $loader->getCacheKey('@plugin_themed/hello.twig'));
    }

    public function testFreshnessIsAskedOfTheLoaderThatServesTheName(): void
    {
        $loader = $this->loader();

        $this->assertTrue($loader->isFresh('core.twig', 0));
        $this->assertTrue($loader->isFresh('@plugin_themed/hello.twig', 0));

        file_put_contents($this->pluginRoot . '/Themed/templates/hello.twig', 'Edited');

        $this->assertFalse($loader->isFresh('@plugin_themed/hello.twig', 0));
    }

    public function testATemplateExistsOnlyWhereItIsServedAndAnUnknownPluginNamespaceIsNoError(): void
    {
        $loader = $this->loader();

        $this->assertTrue($loader->exists('core.twig'));
        $this->assertFalse($loader->exists('missing.twig'));
        $this->assertTrue($loader->exists('@plugin_themed/hello.twig'));
        $this->assertFalse($loader->exists('@plugin_themed/missing.twig'));
        $this->assertFalse($loader->exists('@plugin_nobody/hello.twig'));
    }

    public function testAPluginNameNoLoaderServesIsRefusedAsNotFoundAndNeverTriedAtTheCore(): void
    {
        $this->expectException(PluginTemplateRefused::class);

        $this->loader()->getSourceContext('@plugin_nobody/core.twig');
    }
}
