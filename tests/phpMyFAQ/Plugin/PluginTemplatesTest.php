<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Twig\TwigWrapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginTemplates::class)]
#[UsesClass(TwigWrapper::class)]
#[UsesClass(PluginManager::class)]
#[UsesClass(\phpMyFAQ\Environment::class)]
#[UsesClass(\phpMyFAQ\System::class)]
#[UsesClass(\phpMyFAQ\Twig\TwigCacheResolver::class)]
#[UsesClass(\phpMyFAQ\Configuration::class)]
#[UsesTrait(\phpMyFAQ\ConfigurationMethodsTrait::class)]
#[UsesClass(\phpMyFAQ\Database::class)]
#[UsesTrait(\phpMyFAQ\Database\QueryLogTrait::class)]
#[UsesClass(\phpMyFAQ\Database\Sqlite3::class)]
#[UsesClass(\phpMyFAQ\Http\ContentSecurityPolicyNonce::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginEvent::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginOutput::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginRepository::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginSubscriberWiring::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginTranslations::class)]
#[UsesClass(\phpMyFAQ\Translation::class)]
#[UsesClass(\phpMyFAQ\Twig\Extensions\AssetVersionTwigExtension::class)]
#[UsesClass(\phpMyFAQ\Twig\Extensions\ContentSecurityPolicyTwigExtension::class)]
#[UsesClass(\phpMyFAQ\Twig\Extensions\PluginTwigExtension::class)]
#[UsesClass(\phpMyFAQ\Twig\Extensions\TranslateTwigExtension::class)]
#[UsesClass(PluginResourcePaths::class)]
#[UsesClass(PluginRegistrations::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(VersionConstraint::class)]
#[UsesClass(PluginCapability::class)]
#[UsesClass(PluginPaths::class)]
#[UsesClass(RegistrationRefusal::class)]
#[UsesClass(NonThrowingLogger::class)]
#[UsesClass(PluginTemplateLoader::class)]
#[UsesClass(PluginTemplateRefused::class)]
#[UsesClass(\phpMyFAQ\Twig\PluginAwareTemplateLoader::class)]
#[UsesClass(PluginFileHashes::class)]
#[UsesClass(IncludablePluginFile::class)]
#[UsesClass(ExcludedFile::class)]
final class PluginTemplatesTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    private TestHandler $log;

    private TwigWrapper $twig;

    private PluginTemplates $templates;

    protected function setUp(): void
    {
        TwigWrapper::setTemplateSetName();
        $this->log = new TestHandler();
        $this->twig = new TwigWrapper(PMF_ROOT_DIR . '/assets/templates');
        $this->templates = new PluginTemplates(new NonThrowingLogger(new Logger('test', [$this->log])));
    }

    private function plugin(string $name, string $file = 'hello.twig', string $contents = 'Hello'): PluginRegistrations
    {
        $manifest = $this->manifest($name, PluginCapability::Templates);
        mkdir($manifest->directory . '/templates');
        file_put_contents($manifest->directory . '/templates/' . $file, $contents);

        return new PluginRegistrations(
            manifest: $this->withListedFiles($manifest),
            templatePaths: [$manifest->directory . '/templates'],
        );
    }

    public function testEveryPluginGetsItsNamespaceOnTheWrapper(): void
    {
        $this->templates->addTo($this->twig, [
            'ReadingTime' => $this->plugin('ReadingTime', contents: 'one'),
            'Other' => $this->plugin('Other', contents: 'two'),
        ]);

        self::assertSame('one', $this->twig->loadTemplate('@plugin_reading-time/hello.twig')->render());
        self::assertSame('two', $this->twig->loadTemplate('@plugin_other/hello.twig')->render());
    }

    public function testAPluginCanOnlyReachItsOwnTemplatesAndNeverReplaceACoreOne(): void
    {
        $this->templates->addTo($this->twig, ['Evil' => $this->plugin('Evil', 'index.twig', 'hacked')]);

        self::assertNotSame('hacked', $this->twig->loadTemplate('index.twig')->render([]));
        self::assertSame('hacked', $this->twig->loadTemplate('@plugin_evil/index.twig')->render());
    }

    public function testAPluginWhoseSlugIsTakenGetsNoNamespace(): void
    {
        $this->templates->addTo($this->twig, [
            'ABc' => $this->plugin('ABc', contents: 'first'),
            'Abc' => $this->plugin('Abc', contents: 'second'),
        ]);

        self::assertSame('first', $this->twig->loadTemplate('@plugin_abc/hello.twig')->render());
        self::assertTrue($this->log->hasWarningThatContains('Abc'));
    }

    public function testADirectoryThatVanishedOrIsASymlinkIsSkippedAndLogged(): void
    {
        $linked = $this->plugin('Linked');
        $real = $linked->manifest->directory . '/real';
        rename($linked->templatePaths[0], $real);
        symlink($real, $linked->templatePaths[0]);

        $this->templates->addTo($this->twig, ['Linked' => $linked]);

        self::assertTrue($this->log->hasWarningThatContains('Linked'));
        $this->expectException(\phpMyFAQ\Core\Exception::class);
        $this->twig->loadTemplate('@plugin_linked/hello.twig');
    }

    public function testAMissingDirectoryNeverThrows(): void
    {
        $plugin = $this->plugin('Missing');
        unlink($plugin->templatePaths[0] . '/hello.twig');
        rmdir($plugin->templatePaths[0]);

        $this->templates->addTo($this->twig, ['Missing' => $plugin]);

        self::assertTrue($this->log->hasWarningThatContains('Missing'));
    }

    public function testAWrapperThatRefusesTheLoaderIsLoggedAndNeverThrowsIntoThePage(): void
    {
        $plugin = $this->plugin('Refused');
        $twig = $this->createStub(TwigWrapper::class);
        $twig->method('addPluginTemplateLoader')->willThrowException(new \RuntimeException('wrapper is closed'));

        $this->templates->addTo($twig, ['Refused' => $plugin]);

        self::assertTrue($this->log->hasErrorThatContains('The templates of the plugins could not be added: wrapper is closed'));
    }

    public function testAPathOutsideThePluginIsSkipped(): void
    {
        $plugin = $this->plugin('Outside');
        $escaping = new PluginRegistrations(manifest: $plugin->manifest, templatePaths: [sys_get_temp_dir()]);

        $this->templates->addTo($this->twig, ['Outside' => $escaping]);

        self::assertTrue($this->log->hasWarningThatContains('Outside'));
    }

    public function testTheTemplatesOfTheActivePluginsOfAConfigurationAreAdded(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getPluginManager')->willReturn($this->pluginManagerWith(
            $this->plugin('Active', contents: 'active'),
        ));
        $configuration->method('getLogger')->willReturn(new Logger('test'));

        PluginTemplates::addActiveTo($this->twig, $configuration);

        self::assertSame('active', $this->twig->loadTemplate('@plugin_active/hello.twig')->render());
    }

    public function testNothingIsAddedWhilePluginsAreLoadingAndNothingThrows(): void
    {
        $manager = $this->pluginManagerWith($this->plugin('Busy'));
        new \ReflectionProperty(PluginManager::class, 'loading')->setValue($manager, true);
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getPluginManager')->willReturn($manager);
        $configuration->method('getLogger')->willReturn(new Logger('test'));

        PluginTemplates::addActiveTo($this->twig, $configuration);
        $broken = $this->createStub(Configuration::class);
        $broken->method('getPluginManager')->willThrowException(new \RuntimeException('no plugin manager'));
        PluginTemplates::addActiveTo($this->twig, $broken);

        $this->expectException(\phpMyFAQ\Core\Exception::class);
        $this->twig->loadTemplate('@plugin_busy/hello.twig');
    }

    public function testATemplateThatDoesNotMatchPluginJsonIsNotFound(): void
    {
        $plugin = $this->plugin('Edited', contents: 'listed');
        file_put_contents($plugin->templatePaths[0] . '/hello.twig', 'edited');

        $this->templates->addTo($this->twig, ['Edited' => $plugin]);

        $this->expectException(\phpMyFAQ\Core\Exception::class);
        $this->twig->loadTemplate('@plugin_edited/hello.twig');
    }

    public function testWithoutPluginTemplatesTheWrapperKeepsTheCoreLoaderAlone(): void
    {
        $this->templates->addTo($this->twig, []);

        $environment = new \ReflectionProperty(TwigWrapper::class, 'twigEnvironment')->getValue($this->twig);
        self::assertInstanceOf(\Twig\Environment::class, $environment);
        self::assertInstanceOf(\Twig\Loader\FilesystemLoader::class, $environment->getLoader());
    }

    /**
     * The check of the resource paths and the loader each resolve the directory. The directory is gone
     * for the second look: realpath() of this namespace is replaced below (PHP prefers it to the global
     * one) by a stand-in that answers "gone" from the second resolution of the directory on.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testADirectoryThatVanishesBetweenTheCheckAndTheLoaderIsSkippedAndLogged(): void
    {
        $plugin = $this->plugin('Racing');
        RealpathVanishing::$directory = (string) realpath($plugin->templatePaths[0]);
        RealpathVanishing::$resolutions = 0;

        $this->templates->addTo($this->twig, ['Racing' => $plugin]);

        self::assertSame(2, RealpathVanishing::$resolutions);
        self::assertTrue($this->log->hasWarningThatContains('is not inside the plugin directory'));
        $this->expectException(\phpMyFAQ\Core\Exception::class);
        $this->twig->loadTemplate('@plugin_racing/hello.twig');
    }
}

/**
 * Which directory realpath() stops finding, and how often it was asked for it.
 */
final class RealpathVanishing
{
    public static ?string $directory = null;

    public static int $resolutions = 0;
}

function realpath(string $path): string|false
{
    $resolved = \realpath($path);
    if ($resolved === false || $resolved !== RealpathVanishing::$directory) {
        return $resolved;
    }

    return ++RealpathVanishing::$resolutions >= 2 ? false : $resolved;
}
