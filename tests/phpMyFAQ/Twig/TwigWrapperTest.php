<?php

namespace phpMyFAQ\Twig;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Plugin\PluginFileHashes;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginTemplateLoader;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Twig\Extension\ExtensionInterface;
use Twig\TemplateWrapper;
use Twig\TwigFilter;
use Twig\TwigFunction;

#[AllowMockObjectsWithoutExpectations]
class TwigWrapperTest extends TestCase
{
    private TwigWrapper $twigWrapper;
    private string $templatePath = PMF_ROOT_DIR . '/assets/templates';

    /**
     */
    protected function setUp(): void
    {
        TwigWrapper::setTemplateSetName();
        $this->twigWrapper = new TwigWrapper($this->templatePath);
    }

    /**
     * A plugin directory "DemoPlugin" whose plugin.json lists the given templates below templates/.
     *
     * @param array<string, string> $templates
     * @return array{PluginTemplateLoader, string} the loader and the directory to remove
     */
    private function pluginTemplates(array $templates): array
    {
        $root = sys_get_temp_dir() . '/pmf-plugin-templates-' . bin2hex(random_bytes(6));
        mkdir($root . '/DemoPlugin/templates', 0o777, true);
        foreach ($templates as $file => $contents) {
            file_put_contents($root . '/DemoPlugin/templates/' . $file, $contents);
        }

        $manifest = PluginManifest::fromArray([
            'name' => 'DemoPlugin',
            'version' => '1.0.0',
            'phpmyfaq' => '>=4.0',
            'entry' => 'phpMyFAQ\\Plugin\\DemoPlugin\\DemoPluginPlugin',
            'capabilities' => ['templates'],
            'files' => PluginFileHashes::compute($root . '/DemoPlugin'),
        ], $root . '/DemoPlugin');
        $loader = new PluginTemplateLoader(new NullLogger());
        $loader->addDirectory($manifest, $root . '/DemoPlugin/templates');

        return [$loader, $root];
    }

    public function testAPluginTemplateLoaderMakesPluginTemplatesLoadable(): void
    {
        [$loader, $root] = $this->pluginTemplates(['hello.twig' => 'Hello {{ name }}']);

        try {
            $this->twigWrapper->addPluginTemplateLoader($loader);

            $this->assertSame(
                'Hello plugin',
                $this->twigWrapper->loadTemplate('@plugin_demo-plugin/hello.twig')->render(['name' => 'plugin']),
            );
        } finally {
            new Filesystem()->remove($root);
        }
    }

    public function testAPluginTemplateCannotReplaceACoreTemplate(): void
    {
        [$loader, $root] = $this->pluginTemplates(['index.twig' => 'hacked']);

        try {
            $this->twigWrapper->addPluginTemplateLoader($loader);

            $this->assertStringNotContainsString(
                'hacked',
                (string) file_get_contents($this->templatePath . '/default/index.twig'),
            );
            $this->assertSame(
                $this->templatePath . '/default/index.twig',
                $this->twigWrapper->loadTemplate('index.twig')->getSourceContext()->getPath(),
            );
            $this->assertSame('hacked', $this->twigWrapper->loadTemplate('@plugin_demo-plugin/index.twig')->render());
        } finally {
            new Filesystem()->remove($root);
        }
    }

    public function testAPluginTemplateIsEscapedLikeACoreTemplate(): void
    {
        [$loader, $root] = $this->pluginTemplates(['escape.twig' => '{{ value }}']);

        try {
            $this->twigWrapper->addPluginTemplateLoader($loader);

            $this->assertSame(
                '&lt;b&gt;',
                $this->twigWrapper->loadTemplate('@plugin_demo-plugin/escape.twig')->render(['value' => '<b>']),
            );
        } finally {
            new Filesystem()->remove($root);
        }
    }

    public function testSetSetup(): void
    {
        $this->twigWrapper->setSetup(true);
        $reflection = new ReflectionClass($this->twigWrapper);
        $property = $reflection->getProperty('isSetup');
        $this->assertTrue($property->getValue($this->twigWrapper));

        $this->twigWrapper->setSetup(false);
        $this->assertFalse($property->getValue($this->twigWrapper));
    }

    /**
     * @throws TemplateException|Exception
     */
    public function testLoadTemplate(): void
    {
        $templateFile = 'index.twig';

        $result = $this->twigWrapper->loadTemplate($templateFile);

        $this->assertInstanceOf(TemplateWrapper::class, $result);
    }

    public function testLoadTemplateThrowsExceptionForMissingTemplate(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/does-not-exist\.twig/');

        $this->twigWrapper->loadTemplate('does-not-exist.twig');
    }

    public function testAddExtension(): void
    {
        $extensionMock = $this->createStub(ExtensionInterface::class);
        $this->twigWrapper->addExtension($extensionMock);

        $reflection = new ReflectionClass($this->twigWrapper);
        $property = $reflection->getProperty('twigEnvironment');
        $twigEnvironment = $property->getValue($this->twigWrapper);

        $this->assertTrue($twigEnvironment->hasExtension(get_class($extensionMock)));
    }

    public function testAddFunction(): void
    {
        $function = new TwigFunction('testFunction', function () {
            return 'test';
        });
        $this->twigWrapper->addFunction($function);

        $reflection = new ReflectionClass($this->twigWrapper);
        $property = $reflection->getProperty('twigEnvironment');
        $twigEnvironment = $property->getValue($this->twigWrapper);

        $this->assertInstanceOf(TwigFunction::class, $twigEnvironment->getFunction('testFunction'));
    }

    public function testGetExtension(): void
    {
        $extensionMock = $this->createStub(ExtensionInterface::class);
        $this->twigWrapper->addExtension($extensionMock);

        $this->assertInstanceOf(ExtensionInterface::class, $this->twigWrapper->getExtension(get_class($extensionMock)));
    }

    public function testAddFilter(): void
    {
        $filter = new TwigFilter('testFilter', function ($value) {
            return $value;
        });
        $this->twigWrapper->addFilter($filter);

        $reflection = new ReflectionClass($this->twigWrapper);
        $property = $reflection->getProperty('twigEnvironment');
        $twigEnvironment = $property->getValue($this->twigWrapper);

        $this->assertInstanceOf(TwigFilter::class, $twigEnvironment->getFilter('testFilter'));
    }

    public function testRegistersAssetTwigFunction(): void
    {
        $reflection = new ReflectionClass($this->twigWrapper);
        $property = $reflection->getProperty('twigEnvironment');
        $twigEnvironment = $property->getValue($this->twigWrapper);

        $this->assertNotNull($twigEnvironment->getFunction('asset'));
    }

    public function testGetTemplateSetName(): void
    {
        $this->assertEquals('default', TwigWrapper::getTemplateSetName());
    }

    public function testSetTemplateSetName(): void
    {
        TwigWrapper::setTemplateSetName('newTemplateSet');
        $this->assertEquals('newTemplateSet', TwigWrapper::getTemplateSetName());
        TwigWrapper::setTemplateSetName();
    }

    public function testConstructorFallsBackToDefaultForMissingTemplateSet(): void
    {
        $twigWrapper = new TwigWrapper($this->templatePath, false, 'missing-template-set');
        $template = $twigWrapper->loadTemplate('index.twig');

        $this->assertInstanceOf(TemplateWrapper::class, $template);
        $this->assertEquals('default', TwigWrapper::getTemplateSetName());
    }

    public function testConstructorFallsBackToDefaultForInvalidTemplateSetName(): void
    {
        $twigWrapper = new TwigWrapper($this->templatePath, false, '../invalid');
        $template = $twigWrapper->loadTemplate('index.twig');

        $this->assertInstanceOf(TemplateWrapper::class, $template);
        $this->assertEquals('default', TwigWrapper::getTemplateSetName());
    }
}
