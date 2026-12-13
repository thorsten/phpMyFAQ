<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use ErrorException;
use ParseError;
use phpMyFAQ\Configuration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use TypeError;

#[CoversClass(PluginLoader::class)]
#[CoversClass(LoadedPlugin::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginLoaderTest extends TestCase
{
    use PluginFixtures;

    private function loader(): PluginLoader
    {
        return new PluginLoader($this->createStub(Configuration::class), new NullLogger());
    }

    /**
     * Core\Error turns every warning into an ErrorException; so does this handler.
     */
    private function loadUnderThrowingErrorHandler(PluginManifest $manifest): LoadedPlugin
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            return $this->loader()->load($manifest);
        } finally {
            restore_error_handler();
        }
    }

    public function testThePluginGetsItsContextWhileItRegisters(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName(), register: <<<'PHP'
            $context = $registrar->context();
            if (!$context instanceof \phpMyFAQ\Plugin\DatabasePluginContext) {
                throw new \LogicException('register() got no plugin context.');
            }
            PHP);

        $loaded = $this->loader()->load($manifest);

        $this->assertSame($manifest, $loaded->registrations->manifest);
    }

    public function testItInstantiatesTheEntryClassAndCollectsItsRegistrations(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);

        $loaded = $this->loader()->load($manifest);

        $this->assertSame($manifest, $loaded->manifest);
        $this->assertInstanceOf($manifest->entry, $loaded->plugin);
        $this->assertInstanceOf(PluginLifecycle::class, $loaded->plugin);
        $this->assertCount(1, $loaded->registrations->migrations);
        $this->assertSame('1.0.0', $loaded->registrations->migrations[0]->getVersion());
        $this->assertSame(
            'plugin.' . $manifest->slug() . '.manage',
            $loaded->registrations->permissions[0]->rightName(),
        );
    }

    public function testClassesOfThePluginAreAutoloadedFromItsDirectoryOnly(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->loader()->load($manifest);

        $this->assertTrue(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\SecondTable'));
        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\Missing'));
        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\..\\Escape'));
    }

    public function testTheSameLoaderLoadsAPluginTwice(): void
    {
        $manifest = $this->writeStandardPlugin($this->uniquePluginName());
        $loader = $this->loader();

        $first = $loader->load($manifest);
        $second = $loader->load($manifest);

        $this->assertNotSame($first->plugin, $second->plugin);
        $this->assertEquals($first->registrations->permissions, $second->registrations->permissions);
    }

    public function testAMissingEntryClassIsReported(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        unlink($this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php');

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage($name . 'Plugin.php');

        $this->loadUnderThrowingErrorHandler($manifest);
    }

    public function testAnEntryClassThatIsNoPluginIsReported(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php',
            sprintf("<?php\n\nnamespace phpMyFAQ\\Plugin\\%s;\n\nfinal class %sPlugin\n{\n}\n", $name, $name),
        );

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('does not implement');

        $this->loader()->load($manifest);
    }

    public function testAnEntryFileThatDoesNotDeclareTheEntryClassIsReported(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        file_put_contents($this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php', "<?php\n");

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('was not found');

        $this->loader()->load($manifest);
    }

    /**
     * A class of the same name declared by another file must not stand in for the entry class:
     * the entry file is not included and the foreign class is not instantiated.
     */
    public function testAnEntryClassDeclaredOutsideTheEntryFileIsRefused(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        $entryFile = $this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php';
        $foreignFile = $this->pluginRoot . '/foreign.php';
        rename($entryFile, $foreignFile);
        require $foreignFile;
        file_put_contents($entryFile, "<?php\nthrow new \\RuntimeException('The entry file was included.');\n");

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('is not declared in its entry file');

        $this->loader()->load($manifest);
    }

    public function testAnEntryFileThatIsASymbolicLinkIsNotIncluded(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        $entryFile = $this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php';
        rename($entryFile, $this->pluginRoot . '/outside.php');
        symlink($this->pluginRoot . '/outside.php', $entryFile);

        try {
            $this->loadUnderThrowingErrorHandler($manifest);
            $this->fail('The plugin was loaded.');
        } catch (PluginException $pluginException) {
            $this->assertStringContainsString($name . 'Plugin.php', $pluginException->getMessage());
        }

        $this->assertFalse(class_exists($manifest->entry, false), 'The entry file was included.');
    }

    public function testAPluginDirectoryThatIsASymbolicLinkIsNotLoaded(): void
    {
        $name = $this->uniquePluginName();
        $this->writePlugin($name);
        mkdir($this->pluginRoot . '/linked');
        symlink($this->pluginRoot . '/' . $name, $this->pluginRoot . '/linked/' . $name);
        $manifest = PluginManifest::fromFile($this->pluginRoot . '/linked/' . $name . '/plugin.json');

        try {
            $this->loadUnderThrowingErrorHandler($manifest);
            $this->fail('The plugin was loaded.');
        } catch (PluginException $pluginException) {
            $this->assertStringContainsString('symbolic link', $pluginException->getMessage());
        }

        $this->assertFalse(class_exists($manifest->entry, false), 'The entry file was included.');
    }

    public function testAPluginDirectoryThatIsGoneIsReportedWithoutAWarning(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        new \Symfony\Component\Filesystem\Filesystem()->remove($this->pluginRoot . '/' . $name);

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('does not exist');

        $this->loadUnderThrowingErrorHandler($manifest);
    }

    public function testAnAutoloadedClassFileThatIsASymbolicLinkIsNotIncluded(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name, files: [
            '../Linked' . $name . '.php' => sprintf(
                "<?php\nnamespace phpMyFAQ\\Plugin\\%s;\nfinal class Linked {}\n",
                $name,
            ),
        ]);
        symlink($this->pluginRoot . '/Linked' . $name . '.php', $this->pluginRoot . '/' . $name . '/Linked.php');
        $this->loadUnderThrowingErrorHandler($manifest);

        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\Linked'));
    }

    /**
     * When plugin.json lists its files, the integrity check has verified exactly those; a file
     * dropped next to them is never included.
     */
    public function testAFileTheManifestDoesNotListIsNotIncluded(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->writeManifest($name, [
            'files' => $this->fileHashes($name, [$name . 'Plugin.php', 'CreateTable.php']),
        ]);
        $manifest = PluginManifest::fromFile($this->pluginRoot . '/' . $name . '/plugin.json');

        $loaded = $this->loader()->load($manifest);

        $this->assertCount(1, $loaded->registrations->migrations);
        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\SecondTable'));
    }

    /**
     * The autoloader of an earlier load without "files" must not include what the later manifest
     * of the same plugin leaves out.
     */
    public function testALaterManifestNarrowsWhatAnEarlierLoadMadeAutoloadable(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->loader()->load($manifest);
        $this->writeManifest($name, [
            'files' => $this->fileHashes($name, [$name . 'Plugin.php', 'CreateTable.php']),
        ]);

        $this->loader()->load(PluginManifest::fromFile($manifest->directory . '/plugin.json'));

        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\SecondTable'));
    }

    public function testAnEntryFileTheManifestDoesNotListIsNotIncluded(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->writeManifest($name, ['files' => $this->fileHashes($name, ['CreateTable.php'])]);
        $manifest = PluginManifest::fromFile($this->pluginRoot . '/' . $name . '/plugin.json');

        try {
            $this->loader()->load($manifest);
            $this->fail('The plugin was loaded.');
        } catch (PluginException $pluginException) {
            $this->assertStringContainsString('not listed', $pluginException->getMessage());
        }

        $this->assertFalse(class_exists($manifest->entry, false), 'The entry file was included.');
    }

    public function testWhatRegisterThrowsReachesTheCaller(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName(), register: 'strlen([]);');

        $this->expectException(TypeError::class);

        $this->loader()->load($manifest);
    }

    public function testAParseErrorInTheEntryFileReachesTheCaller(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        file_put_contents($this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php', "<?php\nfinal class {\n");

        $this->expectException(ParseError::class);

        $this->loader()->load($manifest);
    }

    public function testWhatTheConstructorThrowsReachesTheCaller(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php',
            sprintf(
                "<?php\nnamespace phpMyFAQ\\Plugin\\%s;\nfinal class %sPlugin implements \\phpMyFAQ\\Plugin\\Plugin\n{\n"
                . "    public function __construct() { throw new \\RuntimeException('constructor failed'); }\n"
                . "    public function register(\\phpMyFAQ\\Plugin\\PluginRegistrar \$registrar): void {}\n}\n",
                $name,
                $name,
            ),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('constructor failed');

        $this->loader()->load($manifest);
    }

    public function testARegistrationForAnUndeclaredCapabilityReachesTheCaller(): void
    {
        $manifest = $this->writeStandardPlugin($this->uniquePluginName(), ['capabilities' => ['permissions']]);

        $this->expectException(UndeclaredCapability::class);

        $this->loader()->load($manifest);
    }
}
