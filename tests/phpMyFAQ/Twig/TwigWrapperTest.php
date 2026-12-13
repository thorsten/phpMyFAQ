<?php

namespace phpMyFAQ\Twig;

use phpMyFAQ\Core\Exception;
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

    public function testAddTemplateNamespaceMakesPluginTemplatesLoadable(): void
    {
        $directory = sys_get_temp_dir() . '/pmf-plugin-templates-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory . '/hello.twig', 'Hello {{ name }}');

        try {
            $this->twigWrapper->addTemplateNamespace('plugin_demo-plugin', $directory);

            $this->assertSame(
                'Hello plugin',
                $this->twigWrapper->loadTemplate('@plugin_demo-plugin/hello.twig')->render(['name' => 'plugin']),
            );
        } finally {
            unlink($directory . '/hello.twig');
            rmdir($directory);
        }
    }

    public function testAPluginNamespaceCannotReplaceACoreNamespace(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->twigWrapper->addTemplateNamespace('admin', sys_get_temp_dir());
    }

    public function testOnlyAWellFormedPluginNamespaceIsAccepted(): void
    {
        foreach (['__main__', 'setup', 'plugin_', 'plugin_Demo', 'plugin_a/b', 'plugin_a b'] as $namespace) {
            try {
                $this->twigWrapper->addTemplateNamespace($namespace, sys_get_temp_dir());
                $this->fail('The namespace "' . $namespace . '" must be refused.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAPluginTemplateIsEscapedLikeACoreTemplate(): void
    {
        $directory = sys_get_temp_dir() . '/pmf-plugin-templates-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory . '/escape.twig', '{{ value }}');

        try {
            $this->twigWrapper->addTemplateNamespace('plugin_escape', $directory);

            $this->assertSame(
                '&lt;b&gt;',
                $this->twigWrapper->loadTemplate('@plugin_escape/escape.twig')->render(['value' => '<b>']),
            );
        } finally {
            unlink($directory . '/escape.twig');
            rmdir($directory);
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
