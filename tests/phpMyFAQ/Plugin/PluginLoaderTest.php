<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use ErrorException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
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
#[CoversClass(PluginFileRefused::class)]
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
        $manifest = $this->relistFiles($name);

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('does not implement');

        $this->loader()->load($manifest);
    }

    public function testAnEntryFileThatDoesNotDeclareTheEntryClassIsReported(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        file_put_contents($this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php', "<?php\n");
        $manifest = $this->relistFiles($name);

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
        $manifest = $this->relistFiles($name);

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
        $manifest = $this->relistFiles($name);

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
        $manifest = $this->relistFiles($name);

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

    // ---- fix round 1 -----------------------------------------------------------------------

    private function otherClassSource(string $name, string $class = 'Other'): string
    {
        return sprintf("<?php\nnamespace phpMyFAQ\\Plugin\\%s;\nfinal class %s {}\n", $name, $class);
    }

    public function testAFailedLoadLeavesNothingAutoloadable(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin(
            $name,
            register: "throw new \\RuntimeException('register failed');",
            files: ['Other.php' => $this->otherClassSource($name)],
        );

        try {
            $this->loader()->load($manifest);
            $this->fail('The plugin was loaded.');
        } catch (RuntimeException) {
        }

        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\Other'));
    }

    public function testAForgottenPluginIsNoLongerAutoloadable(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name, files: ['Other.php' => $this->otherClassSource($name)]);
        $this->loader()->load($manifest);

        PluginLoader::forget($name);

        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\Other'));
    }

    public function testResetForgetsEveryPlugin(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name, files: ['Other.php' => $this->otherClassSource($name)]);
        $this->loader()->load($manifest);

        PluginLoader::reset();

        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\Other'));
        $this->assertNotContains(
            true,
            array_map(
                static fn(mixed $autoloader): bool => $autoloader instanceof \Closure
                    && new \ReflectionFunction($autoloader)->getClosureScopeClass()?->getName() === PluginLoader::class,
                spl_autoload_functions(),
            ),
            'The plugin autoloader is still registered.',
        );
    }

    public function testAPluginNeverServesTheNamespaceOfAPluginWithALongerName(): void
    {
        $name = 'Faq' . bin2hex(random_bytes(4));
        $manifest = $this->writePlugin($name);
        mkdir($this->pluginRoot . '/' . $name . 'Tools');
        file_put_contents($this->pluginRoot . '/' . $name . 'Tools/X.php', $this->otherClassSource($name . 'Tools', 'X'));
        file_put_contents($this->pluginRoot . '/' . $name . '/Tools.php', $this->otherClassSource($name, 'Tools'));

        $this->loader()->load($manifest);

        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . 'Tools\\X'));
    }

    public function testAClassBehindALinkedSubdirectoryOutsideThePluginIsNotIncluded(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        mkdir($this->pluginRoot . '/outside');
        file_put_contents($this->pluginRoot . '/outside/Thing.php', sprintf(
            "<?php\nnamespace phpMyFAQ\\Plugin\\%s\\Lib;\nfinal class Thing {}\n",
            $name,
        ));
        symlink($this->pluginRoot . '/outside', $manifest->directory . '/Lib');

        $this->loadUnderThrowingErrorHandler($manifest);

        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\Lib\\Thing'));
    }

    public function testCodeOfAnotherVersionThatIsAlreadyLoadedIsRefused(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->loader()->load($manifest);
        file_put_contents($manifest->entryFile(), "\n// version 1.1.0\n", FILE_APPEND);
        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->expectException(StalePluginCode::class);
        $this->expectExceptionMessage('already loaded');

        $this->loader()->load(PluginManifest::fromFile($manifest->directory . '/plugin.json'));
    }

    public function testAnAutoloadedClassOfAnotherVersionThatIsAlreadyLoadedIsRefused(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->loader()->load($manifest);
        file_put_contents($manifest->directory . '/CreateTable.php', "\n// changed\n", FILE_APPEND);

        $this->expectException(StalePluginCode::class);
        $this->expectExceptionMessage('CreateTable.php');

        $this->loader()->load($manifest);
    }

    public function testAnEntryClassTheLoaderDidNotIncludeIsRefused(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        require $manifest->entryFile();

        $this->expectException(StalePluginCode::class);
        $this->expectExceptionMessage('already loaded');

        $this->loader()->load($manifest);
    }

    public function testOutputOfThePluginIsDiscardedAndLogged(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name, register: "echo 'from register';");
        file_put_contents(
            $manifest->entryFile(),
            str_replace(
                'use phpMyFAQ\\Plugin\\Plugin;',
                "echo 'from file scope';\nuse phpMyFAQ\\Plugin\\Plugin;",
                (string) file_get_contents($manifest->entryFile()),
            ),
        );
        $this->relistFiles($name);
        $handler = new \Monolog\Handler\TestHandler();
        $level = ob_get_level();

        $this->expectOutputString('');
        new PluginLoader($this->createStub(Configuration::class), new \Monolog\Logger('t', [$handler]))->load(
            PluginManifest::fromFile($manifest->directory . '/plugin.json'),
        );

        $this->assertSame($level, ob_get_level());
        $this->assertTrue($handler->hasWarningThatContains('output'));
        $record = $handler->getRecords()[0];
        $this->assertSame($name, $record->context['plugin']);
        $this->assertSame(strlen('from file scope') + strlen('from register'), $record->context['bytes']);
    }

    public function testTheOutputBufferLevelIsRestoredWhenThePluginClosesOrOpensBuffers(): void
    {
        $manifest = $this->writePlugin(
            $this->uniquePluginName(),
            register: "ob_end_clean(); ob_start(); ob_start(); echo 'x';",
        );
        $level = ob_get_level();

        $this->expectOutputString('');
        $this->loader()->load($manifest);

        $this->assertSame($level, ob_get_level());
    }

    public function testTheErrorHandlerIsRestoredWhenPluginCodeThrows(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName(), register: 'strlen([]);');
        $handler = static fn(): bool => false;
        set_error_handler($handler);

        try {
            try {
                $this->loader()->load($manifest);
            } catch (TypeError) {
            }

            $current = set_error_handler(static fn(): bool => false);
            restore_error_handler();
            $this->assertSame($handler, $current);
        } finally {
            restore_error_handler();
        }
    }

    public function testAFailedLoadRestoresTheRegistrationOfAnEarlierLoad(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin(
            $name,
            register: "if (is_file(__DIR__ . '/broken.flag')) { throw new \\RuntimeException('broken'); }",
            files: ['Other.php' => $this->otherClassSource($name)],
        );
        $this->loader()->load($manifest);
        touch($manifest->directory . '/broken.flag');

        try {
            $this->loader()->load($manifest);
            $this->fail('The plugin was loaded.');
        } catch (RuntimeException) {
        }

        $this->assertTrue(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\Other'));
    }

    public function testTheStaleCodeMessageSaysHowToGetANewProcess(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        $this->loader()->load($manifest);
        file_put_contents($manifest->entryFile(), "\n// changed\n", FILE_APPEND);

        try {
            $this->loader()->load($manifest);
            $this->fail('The plugin was loaded.');
        } catch (StalePluginCode $pluginException) {
            $this->assertStringContainsString('restart the worker', $pluginException->getMessage());
            $this->assertStringContainsString('with PHP-FPM or CGI', $pluginException->getMessage());
        }
    }

    // ---- every file is hashed against plugin.json right before it is included -----------------

    private function loaderLoggingTo(TestHandler $log): PluginLoader
    {
        return new PluginLoader($this->createStub(Configuration::class), new Logger('test', [$log]));
    }

    /**
     * @return array{PluginManifest, string} the manifest and the name of the class in Helper.php
     */
    private function writePluginWithHelper(string $name, string $relativePath = 'Helper.php'): array
    {
        $namespace = 'phpMyFAQ\\Plugin\\' . $name . (dirname($relativePath) === '.' ? '' : '\\' . dirname($relativePath));
        $this->writePlugin($name);
        mkdir(dirname($this->pluginRoot . '/' . $name . '/' . $relativePath), 0o777, true);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/' . $relativePath,
            sprintf("<?php\nnamespace %s;\nfinal class Helper {}\n", $namespace),
        );

        return [$this->relistFiles($name), $namespace . '\\Helper'];
    }

    public function testAnAutoloadedFileThatChangedSinceItWasListedIsNotIncludedAndLogged(): void
    {
        $log = new TestHandler();
        [$manifest, $helper] = $this->writePluginWithHelper($this->uniquePluginName());
        $this->loaderLoggingTo($log)->load($manifest);
        file_put_contents($manifest->directory . '/Helper.php', "\n// changed\n", FILE_APPEND);

        $this->assertFalse(class_exists($helper));
        $this->assertTrue($log->hasErrorThatContains('does not match its hash'));
        $record = $log->getRecords()[0];
        $this->assertSame($manifest->name, $record->context['plugin'] ?? null);
        $this->assertSame('Helper.php', $record->context['file'] ?? null);
    }

    public function testAnAutoloadedFileThatIsNotListedIsNotIncludedAndLogged(): void
    {
        $log = new TestHandler();
        [$manifest, $helper] = $this->writePluginWithHelper($this->uniquePluginName());
        $this->writeManifest($manifest->name, ['files' => $this->fileHashes($manifest->name, [
            $manifest->name . 'Plugin.php',
        ])]);
        $manifest = PluginManifest::fromFile($manifest->directory . '/plugin.json');
        $this->loaderLoggingTo($log)->load($manifest);

        $this->assertFalse(class_exists($helper));
        $this->assertTrue($log->hasErrorThatContains('not listed'));
    }

    public function testAClassWithoutFileIsNeitherIncludedNorLogged(): void
    {
        $log = new TestHandler();
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->loaderLoggingTo($log)->load($manifest);

        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $manifest->name . '\\Nothing'));
        $this->assertSame([], $log->getRecords());
    }

    public function testAClassBehindALinkedSubdirectoryInsideThePluginIsNotIncludedEvenWhenItsHashIsListed(): void
    {
        $log = new TestHandler();
        $name = $this->uniquePluginName();
        [$manifest] = $this->writePluginWithHelper($name, 'Lib/Helper.php');
        file_put_contents($manifest->directory . '/Lib/Helper.php', sprintf(
            "<?php\nnamespace phpMyFAQ\\Plugin\\%s\\Alias;\nfinal class Helper {}\n",
            $name,
        ));
        symlink($manifest->directory . '/Lib', $manifest->directory . '/Alias');
        $this->writeManifest($name, ['files' => [
            ...$this->fileHashes($name, [$name . 'Plugin.php']),
            'Alias/Helper.php' => 'sha256:' . hash_file('sha256', $manifest->directory . '/Lib/Helper.php'),
        ]]);
        $this->loaderLoggingTo($log)->load(PluginManifest::fromFile($manifest->directory . '/plugin.json'));

        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $name . '\\Alias\\Helper'));
        $this->assertTrue($log->hasErrorThatContains('symbolic link'));
    }

    public function testAnEntryFileThatChangedSinceItWasListedIsRefusedAsTampered(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        file_put_contents($manifest->entryFile(), "\n// changed\n", FILE_APPEND);

        try {
            $this->loadUnderThrowingErrorHandler($manifest);
            $this->fail('The plugin was loaded.');
        } catch (PluginFileRefused $refused) {
            $this->assertSame(IntegrityViolationKind::Tampered, $refused->kind);
            $this->assertStringContainsString('does not match its hash', $refused->getMessage());
        }

        $this->assertFalse(class_exists($manifest->entry, false), 'The entry file was included.');
    }

    public function testAManifestWithoutFilesMakesNoFileIncludable(): void
    {
        $name = $this->uniquePluginName();
        $this->writePlugin($name);
        $this->writeManifest($name, ['files' => []]);
        $manifest = PluginManifest::fromFile($this->pluginRoot . '/' . $name . '/plugin.json');

        $this->expectException(PluginFileRefused::class);
        $this->expectExceptionMessage('not listed');

        $this->loader()->load($manifest);
    }

    public function testAnEntryFileThatCannotBeReadIsOnlyUnavailable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $manifest = $this->writePlugin($this->uniquePluginName());
        chmod($manifest->entryFile(), 0);

        try {
            $this->loadUnderThrowingErrorHandler($manifest);
            $this->fail('The plugin was loaded.');
        } catch (PluginFileRefused $refused) {
            $this->assertSame(IntegrityViolationKind::Unavailable, $refused->kind);
        } finally {
            chmod($manifest->entryFile(), 0o644);
        }
    }

    // ---- a file declined while the plugin loads is the reason of the failed load ----------------

    public function testALoadThatFailsAfterAFileWasDeclinedReportsThatFile(): void
    {
        $name = $this->uniquePluginName();
        [$manifest] = $this->writePluginWithHelper($name);
        $this->writePlugin($name, register: sprintf('new \phpMyFAQ\Plugin\%s\Helper();', $name));
        $this->relistFiles($name);
        file_put_contents($manifest->directory . '/Helper.php', "\n// changed\n", FILE_APPEND);

        try {
            $this->loader()->load(PluginManifest::fromFile($manifest->directory . '/plugin.json'));
            $this->fail('The plugin was loaded.');
        } catch (PluginFileRefused $refused) {
            $this->assertSame(IntegrityViolationKind::Tampered, $refused->kind);
            $this->assertStringContainsString('"Helper.php"', $refused->getMessage());
        }
    }

    public function testADeclinedFileThePluginCopesWithDoesNotFailTheLoadAndIsForgottenByTheNextLoad(): void
    {
        $name = $this->uniquePluginName();
        $this->writePluginWithHelper($name);
        $this->writePlugin($name, register: sprintf(
            'if (!class_exists(\'\phpMyFAQ\Plugin\%s\Helper\')) { echo "no helper"; }',
            $name,
        ));
        $manifest = $this->relistFiles($name);
        file_put_contents($manifest->directory . '/Helper.php', "\n// changed\n", FILE_APPEND);
        $this->loader()->load($manifest);

        // The next load of the same plugin fails for its own reason, not for the earlier decline
        $this->writeManifest($name, ['files' => []]);
        try {
            $this->loader()->load(PluginManifest::fromFile($manifest->directory . '/plugin.json'));
            $this->fail('The plugin was loaded.');
        } catch (PluginFileRefused $refused) {
            $this->assertStringContainsString('entry class', $refused->getMessage());
        }
    }

    public function testAClassNameThatDiffersOnlyInCaseIsDeclinedAndLoggedButIsNoTampering(): void
    {
        $log = new TestHandler();
        $name = $this->uniquePluginName();
        [$manifest] = $this->writePluginWithHelper($name, 'Lib/Helper.php');
        $this->writePlugin($name, register: sprintf('new \phpMyFAQ\Plugin\%s\lib\helper();', $name));
        $this->relistFiles($name);
        if (!file_exists($manifest->directory . '/lib/helper.php')) {
            // A case-sensitive file system: a second file of that spelling stands in for the first
            mkdir($manifest->directory . '/lib');
            file_put_contents($manifest->directory . '/lib/helper.php', '<?php');
        }

        try {
            $this->loaderLoggingTo($log)->load(PluginManifest::fromFile($manifest->directory . '/plugin.json'));
            $this->fail('The plugin was loaded.');
        } catch (PluginFileRefused) {
            $this->fail('A misspelled class name was treated as tampering.');
        } catch (\Error $error) {
            $this->assertStringContainsString('not found', $error->getMessage());
        }

        $this->assertTrue($log->hasErrorThatContains('differs only in case'));
    }
}
