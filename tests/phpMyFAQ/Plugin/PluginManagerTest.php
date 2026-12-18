<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\PdoSqlite;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use phpMyFAQ\Twig\Extensions\PluginTwigExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PluginManager::class)]
#[CoversClass(ActivePluginCheck::class)]
#[CoversClass(LoadRefusal::class)]
#[CoversClass(PluginLoadFailures::class)]
#[CoversClass(NonThrowingLogger::class)]
#[CoversClass(IntegrityResult::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginManagerTest extends TestCase
{
    use PluginFixtures;
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    private Configuration $configuration;

    private PluginRepository $repository;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useConfiguration($this->createTestConfiguration());
    }

    private function useConfiguration(Configuration $configuration): void
    {
        $this->configuration = $configuration;
        $this->repository = new PluginRepository($this->configuration);
        $this->log = new TestHandler();
        $this->configuration->getLogger()->pushHandler($this->log);
    }

    private function manager(string $phpMyFaqVersion = '4.3.0', ?PluginIntegrityCheck $integrity = null): PluginManager
    {
        return new PluginManager(
            $this->configuration,
            $this->pluginRoot,
            $phpMyFaqVersion,
            new EventDispatcher(),
            $integrity ?? new PluginPresenceCheck(),
        );
    }

    /**
     * Records the plugin as the lifecycle manager would, without running any of its code.
     */
    private function record(PluginManifest $manifest, PluginState $state): void
    {
        $this->repository->add($manifest->name, $manifest->version, $manifest->hash());
        $this->repository->changeState($manifest->name, $state);
    }

    /**
     * Whether the plugin autoloader serves the namespace of the plugin. A class it loaded once stays
     * declared, so class_exists() cannot tell.
     */
    private function isAutoloadable(PluginManifest $manifest): bool
    {
        /** @var array<string, mixed> $plugins */
        $plugins = new \ReflectionProperty(PluginLoader::class, 'plugins')->getValue();

        return array_key_exists($manifest->namespacePrefix(), $plugins);
    }

    private function hasLogged(Level $level, string $message): bool
    {
        foreach ($this->log->getRecords() as $record) {
            if ($record->level === $level && str_contains($record->message, $message)) {
                return true;
            }
        }

        return false;
    }

    /**
     * PdoSqlite throws on a failed statement, as every driver but Sqlite3 does.
     */
    private function useThrowingDriver(): void
    {
        $configuration = new Configuration($this->connectToTestDatabaseCopy(new PdoSqlite()));
        $configuration->getAll();
        $this->useConfiguration($configuration);
    }

    /**
     * Makes the given statements on faqplugins fail, as a broken database would.
     */
    private function blockWrites(string $event, string $when = ''): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "CREATE TRIGGER block_faqplugins_%s BEFORE %s ON faqplugins %s BEGIN SELECT RAISE(ABORT, 'blocked by the test'); END",
                bin2hex(random_bytes(4)),
                $event,
                $when,
            ));
    }

    public function testTheAssetGettersReturnTheWebPathsOfRegisteredAssets(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin(
            $name,
            ['capabilities' => ['assets']],
            register: '$registrar->addStylesheet(\'demo.css\'); $registrar->addScript(\'demo.js\');',
            files: ['demo.css' => 'body{}', 'demo.js' => '1;'],
        );
        $this->record($manifest, PluginState::Active);
        $manager = $this->manager();

        $this->assertSame(['plugin/' . PluginManifest::slugOf($name) . '/assets/demo.css'], $manager->getAllPluginStylesheets());
        $this->assertSame(['plugin/' . PluginManifest::slugOf($name) . '/assets/demo.css'], $manager->getPluginStylesheets($name));
        $this->assertSame(['plugin/' . PluginManifest::slugOf($name) . '/assets/demo.js'], $manager->getAllPluginScripts());
        $this->assertSame(['plugin/' . PluginManifest::slugOf($name) . '/assets/demo.js'], $manager->getPluginScripts($name));
        $this->assertSame([], $manager->getPluginStylesheets('NotInstalled'));
        $this->assertSame([], $manager->getPluginScripts('NotInstalled'));
    }

    public function testAnAssetDeletedAfterRegistrationIsNoLongerEmittedAndIsLogged(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin(
            $name,
            ['capabilities' => ['assets']],
            register: '$registrar->addStylesheet(\'demo.css\');',
            files: ['demo.css' => 'body{}'],
        );
        $this->record($manifest, PluginState::Active);
        $manager = $this->manager();
        $manager->registrations();
        unlink($manifest->directory . '/demo.css');

        $this->assertSame([], $manager->getAllPluginStylesheets());
        $this->assertTrue($this->hasLogged(Level::Warning, 'demo.css'));
    }

    private function useTranslations(): void
    {
        Translation::resetInstance();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();
    }

    public function testTranslationsOfAnActivePluginAreRegisteredUnderItsSlug(): void
    {
        $name = $this->uniquePluginName();
        mkdir($this->pluginRoot . '/' . $name . '/translations', 0o777, true);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/translations/language_en.php',
            "<?php\n\$PMF_LANG['menu'] = 'Demo menu';\n",
        );
        $manifest = $this->writePlugin(
            $name,
            ['capabilities' => ['translations']],
            register: '$registrar->addTranslations(\'translations\');',
        );
        $this->record($manifest, PluginState::Active);
        $this->useTranslations();

        $this->manager()->registrations();

        $this->assertSame('Demo menu', Translation::get('plugin.' . $manifest->slug() . '.menu'));
        Translation::resetInstance();
    }

    public function testTranslationsOfAPluginThatIsNotActiveAreNeverIncluded(): void
    {
        $name = $this->uniquePluginName();
        $marker = $this->pluginRoot . '/' . $name . '-included';
        mkdir($this->pluginRoot . '/' . $name . '/translations', 0o777, true);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/translations/language_en.php',
            "<?php\nfile_put_contents('" . $marker . "', 'x');\n\$PMF_LANG['menu'] = 'Demo menu';\n",
        );
        $manifest = $this->writePlugin(
            $name,
            ['capabilities' => ['translations']],
            register: '$registrar->addTranslations(\'translations\');',
        );
        $this->record($manifest, PluginState::Deactivated);
        $this->useTranslations();

        $this->manager()->registrations();

        $this->assertNull(Translation::get('plugin.' . $manifest->slug() . '.menu'));
        $this->assertFileDoesNotExist($marker);
        Translation::resetInstance();
    }

    public function testNothingIsLoadedWithoutActivePlugins(): void
    {
        $this->assertSame([], $this->manager()->registrations());
    }

    public function testAnActivePluginIsLoadedWithItsRegistrations(): void
    {
        $manifest = $this->writeStandardPlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);

        $registrations = $this->manager()->registrations();

        $this->assertSame([$manifest->name], array_keys($registrations));
        $this->assertSame(
            'plugin.' . $manifest->slug() . '.manage',
            $registrations[$manifest->name]->permissions[0]->rightName(),
        );
    }

    public function testCodeOfPluginsThatAreNotActiveIsNeverIncluded(): void
    {
        $unregistered = $this->writePlugin($this->uniquePluginName('Unregistered'));
        $installed = $this->writePlugin($this->uniquePluginName('Installed'));
        $deactivated = $this->writePlugin($this->uniquePluginName('Deactivated'));
        $this->record($installed, PluginState::Installed);
        $this->record($deactivated, PluginState::Deactivated);

        $manager = $this->manager();
        $manager->loadPlugins();

        $this->assertSame([], $manager->registrations());
        foreach ([$unregistered, $installed, $deactivated] as $manifest) {
            $this->assertFalse(class_exists($manifest->entry, false), $manifest->name . ' was included.');
        }
    }

    public function testPluginsAreLoadedOnFirstUseAndOnlyOnce(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);

        $manager = $this->manager();
        $this->assertFalse(class_exists($manifest->entry, false), 'Constructing the manager loaded the plugin.');

        $manager->loadPlugins();
        $this->assertTrue(class_exists($manifest->entry, false));

        // A second call must not read the table again: the plugin is gone from it, yet stays loaded
        $this->repository->remove($manifest->name);
        $manager->loadPlugins();
        $this->assertSame([$manifest->name], array_keys($manager->registrations()));
    }

    /**
     * Review Focus 5: an active plugin whose directory was deleted by hand.
     */
    public function testAnActivePluginWithoutItsDirectoryIsSkippedAndDeactivatedAfterThreeRequests(): void
    {
        $missing = $this->writePlugin($this->uniquePluginName('Missing'));
        $healthy = $this->writePlugin($this->uniquePluginName('Healthy'));
        $this->record($missing, PluginState::Active);
        $this->record($healthy, PluginState::Active);
        new Filesystem()->remove($missing->directory);

        $this->assertSame([$healthy->name], array_keys($this->manager()->registrations()));
        $this->assertSame(1, $this->repository->find($missing->name)?->loadFailures);
        $this->assertSame(PluginState::Active, $this->repository->find($missing->name)?->state);

        $this->manager()->loadPlugins();
        $this->manager()->loadPlugins();

        $installed = $this->repository->find($missing->name);
        $this->assertSame(PluginState::Deactivated, $installed?->state);
        $this->assertStringContainsString('3 times in a row', (string) $installed?->deactivationReason);
        $this->assertStringContainsString('not found', (string) $installed?->deactivationReason);
    }

    /**
     * Review Focus 1: register() ends in a TypeError, which is no Exception. The plugin stores no
     * registration and the others still load.
     */
    public function testAPluginWhoseRegisterThrowsATypeErrorDoesNotStopTheOthers(): void
    {
        $faulty = $this->writePlugin($this->uniquePluginName('Faulty'), register: 'strlen([]);');
        $healthy = $this->writePlugin($this->uniquePluginName('Healthy'));
        $this->record($faulty, PluginState::Active);
        $this->record($healthy, PluginState::Active);

        $this->assertSame([$healthy->name], array_keys($this->manager()->registrations()));
        $this->assertSame(1, $this->repository->find($faulty->name)?->loadFailures);

        $this->manager()->loadPlugins();
        $this->manager()->loadPlugins();

        $this->assertSame(PluginState::Deactivated, $this->repository->find($faulty->name)?->state);
        $this->assertSame(PluginState::Active, $this->repository->find($healthy->name)?->state);
        $this->assertSame([$healthy->name], array_keys($this->manager()->registrations()));
    }

    public function testASuccessfulLoadResetsTheFailureCounter(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        $this->repository->recordLoadFailure($manifest->name);
        $this->repository->recordLoadFailure($manifest->name);

        $this->manager()->loadPlugins();

        $this->assertSame(0, $this->repository->find($manifest->name)?->loadFailures);
    }

    public function testAPluginThatDoesNotSupportThisVersionIsDeactivatedWithoutRunningItsCode(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName(), ['phpmyfaq' => '>=4.3 <4.4']);
        $this->record($manifest, PluginState::Active);

        $this->assertSame([], $this->manager('4.4.0')->registrations());

        $installed = $this->repository->find($manifest->name);
        $this->assertSame(PluginState::Deactivated, $installed?->state);
        $this->assertStringContainsString('>=4.3 <4.4', (string) $installed?->deactivationReason);
        $this->assertStringContainsString('4.4.0', (string) $installed?->deactivationReason);
        $this->assertFalse(class_exists($manifest->entry, false));
    }

    public function testAPluginWhoseManifestOrEntryFileChangedIsDeactivatedWithoutRunningItsCode(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        file_put_contents($manifest->entryFile(), "\n// appended by somebody else\n", FILE_APPEND);

        $this->assertSame([], $this->manager()->registrations());

        $installed = $this->repository->find($manifest->name);
        $this->assertSame(PluginState::Deactivated, $installed?->state);
        $this->assertStringContainsString('changed', (string) $installed?->deactivationReason);
        $this->assertFalse(class_exists($manifest->entry, false));
    }

    /**
     * The stored hash vouches for plugin.json and the entry file; the loader still includes the
     * entry file only when plugin.json lists it with its hash.
     */
    public function testAnEntryFileThatPluginJsonDoesNotListDeactivatesThePluginWithoutRunningItsCode(): void
    {
        $name = $this->uniquePluginName();
        $this->writePlugin($name, files: ['Other.txt' => 'other']);
        $this->writeManifest($name, ['files' => $this->fileHashes($name, ['Other.txt'])]);
        $manifest = PluginManifest::fromFile($this->pluginRoot . '/' . $name . '/plugin.json');
        $this->record($manifest, PluginState::Active);

        $this->assertSame([], $this->manager()->registrations());

        $installed = $this->repository->find($name);
        $this->assertSame(PluginState::Deactivated, $installed?->state);
        $this->assertStringContainsString('not listed', (string) $installed?->deactivationReason);
        $this->assertFalse(class_exists($manifest->entry, false));
        $this->assertFalse($this->isAutoloadable($manifest));
    }

    /**
     * Every request builds the manager of the configuration: it must only check presence, never
     * walk and hash the whole plugin directory.
     */
    public function testTheManagerOfTheConfigurationChecksPresenceOnly(): void
    {
        $this->configuration->setPluginManager();
        $integrityCheck = new ReflectionProperty(PluginManager::class, 'integrityCheck')->getValue(
            $this->configuration->getPluginManager(),
        );

        $this->assertInstanceOf(PluginPresenceCheck::class, $integrityCheck);
        $this->assertNotInstanceOf(PluginIntegrity::class, $integrityCheck);
    }

    public function testARowWithAnInvalidNameNeverReachesTheFileSystem(): void
    {
        $this->repository->add('../../etc', '1.0.0', str_repeat('a', 64));
        $this->repository->changeState('../../etc', PluginState::Active);

        $this->assertSame([], $this->manager()->registrations());
        $this->assertSame(1, $this->repository->find('../../etc')?->loadFailures);
    }

    public function testADatabaseWithoutThePluginTableLoadsNothing(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqplugins');

        $manager = $this->manager();
        $manager->loadPlugins();

        $this->assertSame([], $manager->registrations());
        $this->assertSame('', $manager->triggerEvent('content.footer'));
    }

    public function testATemplateEventReturnsWhatItsListenersAppend(): void
    {
        $manager = $this->manager();
        $manager->eventDispatcher()->addListener('content.footer', static function (PluginEvent $event): void {
            $event->setOutput('<p>' . (string) $event->getData() . '</p>');
        });

        $this->assertSame('<p>Hello</p>', $manager->triggerEvent('content.footer', 'Hello'));
        $this->assertSame('', $manager->triggerEvent('content.header'));
    }

    public function testTheManagerOfAConfigurationSharesItsDispatcher(): void
    {
        $this->assertSame(
            $this->configuration->getEventDispatcher(),
            $this->configuration->getPluginManager()->eventDispatcher(),
        );
    }

    public function testItUsesTheDispatcherItIsGiven(): void
    {
        $dispatcher = new EventDispatcher();

        $manager = new PluginManager($this->configuration, $this->pluginRoot, '4.3.0', $dispatcher);

        $this->assertSame($dispatcher, $manager->eventDispatcher());
    }

    public function testAssetsAndTheOldPluginConfigurationAreEmpty(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        $manager = $this->manager();

        $this->assertSame([], $manager->getAllPluginStylesheets());
        $this->assertTrue(class_exists($manifest->entry, false), 'An asset getter must load the plugins first.');
        $this->assertSame([], $manager->getPluginStylesheets($manifest->name));
        $this->assertSame([], $manager->getAllPluginScripts());
        $this->assertSame([], $manager->getPluginScripts($manifest->name));
        $this->assertNull($manager->getPluginConfig($manifest->name));
    }

    // ---- lines the dispatch of Task 2.5 holds beyond the brief ---------------------------------

    public function testAPluginWhoseFilesFailTheIntegrityCheckIsDeactivatedWithoutRunningItsCode(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        $integrity = new class implements PluginIntegrityCheck {
            public function verify(PluginManifest $manifest): IntegrityResult
            {
                return IntegrityResult::violated('shell.php is not listed');
            }
        };

        $this->assertSame([], $this->manager(integrity: $integrity)->registrations());

        $installed = $this->repository->find($manifest->name);
        $this->assertSame(PluginState::Deactivated, $installed?->state);
        $this->assertStringContainsString('shell.php is not listed', (string) $installed?->deactivationReason);
        $this->assertSame(0, $installed?->loadFailures);
        $this->assertFalse(class_exists($manifest->entry, false));
    }

    public function testFilesThatAreOnlyUnavailableCountAsALoadFailureAndDoNotDeactivateAtOnce(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        $integrity = new class implements PluginIntegrityCheck {
            public function verify(PluginManifest $manifest): IntegrityResult
            {
                return IntegrityResult::of(IntegrityViolation::unavailable('Helper.php cannot be read'));
            }
        };

        $this->assertSame([], $this->manager(integrity: $integrity)->registrations());

        $installed = $this->repository->find($manifest->name);
        $this->assertSame(PluginState::Active, $installed?->state);
        $this->assertSame(1, $installed?->loadFailures);
        $this->assertFalse(class_exists($manifest->entry, false));
    }

    public function testAnIntegrityCheckThatThrowsCountsAsALoadFailure(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        $integrity = new class implements PluginIntegrityCheck {
            public function verify(PluginManifest $manifest): IntegrityResult
            {
                throw new \ErrorException('hash_file(): read of 8192 bytes failed');
            }
        };

        $this->assertSame([], $this->manager(integrity: $integrity)->registrations());

        $this->assertSame(1, $this->repository->find($manifest->name)?->loadFailures);
        $this->assertFalse(class_exists($manifest->entry, false));
    }

    public function testADirectoryWithoutAManifestIsNeverIncluded(): void
    {
        $name = $this->uniquePluginName('Legacy');
        mkdir($this->pluginRoot . '/' . $name);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php',
            "<?php\n\nexit('v1 plugin code must never be included');\n",
        );
        $this->repository->add($name, '1.0.0', str_repeat('a', 64));
        $this->repository->changeState($name, PluginState::Active);

        $this->assertSame([], $this->manager()->registrations());
        $this->assertSame(1, $this->repository->find($name)?->loadFailures);
    }

    public function testAMissingPluginDirectoryLoadsNothingAndCountsNothing(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);

        $manager = new PluginManager(
            $this->configuration,
            $this->pluginRoot . '/does-not-exist',
            '4.3.0',
            new EventDispatcher(),
        );

        $this->assertSame([], $manager->registrations());
        $this->assertSame(0, $this->repository->find($manifest->name)?->loadFailures);
        $this->assertSame(PluginState::Active, $this->repository->find($manifest->name)?->state);
        $this->assertCount(1, $this->log->getRecords());
    }

    public function testAPluginIsLoadedAfterThePluginsItRequires(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $base = $this->writePlugin('Zbase' . $suffix, ['version' => '2.1.0']);
        $dependant = $this->writePlugin('Adependant' . $suffix, ['requires' => [$base->name => '>=2.0']]);
        $this->record($base, PluginState::Active);
        $this->record($dependant, PluginState::Active);

        $this->assertSame([$base->name, $dependant->name], array_keys($this->manager()->registrations()));
    }

    public function testAPluginWhoseRequiredPluginIsNotLoadedIsSkippedButStaysActive(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $missing = $this->writePlugin('Amissing' . $suffix, ['requires' => ['Inactive' . $suffix => '>=1.0']]);
        $broken = $this->writePlugin('Bbroken' . $suffix, register: 'strlen([]);');
        $needsBroken = $this->writePlugin('Cneeds' . $suffix, ['requires' => [$broken->name => '>=1.0']]);
        $tooOld = $this->writePlugin('Dtooold' . $suffix, ['requires' => ['Ebase' . $suffix => '>=2.0']]);
        $base = $this->writePlugin('Ebase' . $suffix);
        foreach ([$missing, $broken, $needsBroken, $tooOld, $base] as $manifest) {
            $this->record($manifest, PluginState::Active);
        }

        $this->assertSame([$base->name], array_keys($this->manager()->registrations()));

        foreach ([$missing, $needsBroken, $tooOld] as $manifest) {
            $installed = $this->repository->find($manifest->name);
            $this->assertSame(PluginState::Active, $installed?->state, $manifest->name);
            $this->assertSame(0, $installed?->loadFailures, $manifest->name);
            $this->assertFalse(class_exists($manifest->entry, false), $manifest->name . ' was included.');
        }

        $this->assertTrue($this->hasLogged(Level::Warning, 'requires a plugin that is not loaded'));
    }

    /**
     * The administration shows why a plugin that is active in faqplugins did not load in this
     * request: a required plugin is not loaded, its code failed, or its files are gone.
     */
    public function testTheReasonAnActivePluginWasSkippedIsKeptForThisRequest(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $needsInactive = $this->writePlugin('Aneeds' . $suffix, ['requires' => ['Inactive' . $suffix => '>=1.0']]);
        $broken = $this->writePlugin('Bbroken' . $suffix, register: 'throw new \RuntimeException("no table");');
        $gone = $this->writePlugin('Cgone' . $suffix);
        $healthy = $this->writePlugin('Dhealthy' . $suffix);
        foreach ([$needsInactive, $broken, $gone, $healthy] as $manifest) {
            $this->record($manifest, PluginState::Active);
        }

        new Filesystem()->remove($gone->directory);

        $skipped = $this->manager()->skipped();

        $this->assertSame([$needsInactive->name, $broken->name, $gone->name], array_keys($skipped));
        $this->assertStringContainsString('requires plugin "Inactive' . $suffix . '"', $skipped[$needsInactive->name]);
        $this->assertStringContainsString('no table', $skipped[$broken->name]);
        $this->assertStringContainsString('not found', $skipped[$gone->name]);
    }

    public function testNothingIsSkippedWithoutActivePlugins(): void
    {
        $this->assertSame([], $this->manager()->skipped());
    }

    public function testPluginsThatRequireEachOtherAreSkipped(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $first = $this->writePlugin('Afirst' . $suffix, ['requires' => ['Bsecond' . $suffix => '>=1.0']]);
        $second = $this->writePlugin('Bsecond' . $suffix, ['requires' => [$first->name => '>=1.0']]);
        $this->record($first, PluginState::Active);
        $this->record($second, PluginState::Active);

        $this->assertSame([], $this->manager()->registrations());
        $this->assertFalse(class_exists($first->entry, false));
        $this->assertFalse(class_exists($second->entry, false));
    }

    /**
     * In FrankenPHP worker mode an old version of the code stays declared until the worker
     * restarts; the next requests must neither count that as a failure nor deactivate the plugin.
     */
    public function testCodeOfAnotherVersionInThisProcessIsSkippedWithoutCountingAFailure(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        $this->manager()->loadPlugins();
        $this->assertTrue($this->isAutoloadable($manifest));

        // A new version was activated while the old one is still declared in this process
        file_put_contents($manifest->entryFile(), "\n// version 1.1.0\n", FILE_APPEND);
        $manifest = $this->relistFiles($manifest->name);
        $this->repository->changeVersion($manifest->name, '1.1.0', $manifest->hash());

        foreach ([1, 2, 3] as $request) {
            $this->assertSame([], $this->manager()->registrations(), 'request ' . $request);
        }

        $installed = $this->repository->find($manifest->name);
        $this->assertSame(PluginState::Active, $installed?->state);
        $this->assertSame(0, $installed?->loadFailures);
        $this->assertTrue($this->hasLogged(Level::Error, 'restart'));
        $this->assertFalse($this->isAutoloadable($manifest));
    }

    public function testAPluginThatIsSkippedIsNoLongerAutoloadable(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        $this->manager()->loadPlugins();
        file_put_contents($manifest->entryFile(), "\n// changed\n", FILE_APPEND);

        $this->assertSame([], $this->manager()->registrations());

        $this->assertFalse($this->isAutoloadable($manifest));
    }

    /**
     * WorkerState::reset() empties the plugin autoloader before every request of a FrankenPHP
     * worker; each request builds a new Configuration and with it a new manager.
     */
    public function testAfterAWorkerResetOnlyThePluginsThatAreStillActiveAreLoadedAgain(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        $this->manager()->loadPlugins();

        PluginLoader::reset();
        $this->assertFalse($this->isAutoloadable($manifest));
        $this->assertSame([$manifest->name], array_keys($this->manager()->registrations()));
        $this->assertTrue($this->isAutoloadable($manifest));

        $this->repository->changeState($manifest->name, PluginState::Deactivated);
        PluginLoader::reset();
        $this->assertSame([], $this->manager()->registrations());
        $this->assertFalse($this->isAutoloadable($manifest));
    }

    public function testOutputAndADestructorThatThrowsDoNotLeaveTheManager(): void
    {
        $name = $this->uniquePluginName('Noisy');
        $manifest = $this->writePlugin($name);
        file_put_contents($manifest->entryFile(), <<<PHP
            <?php

            declare(strict_types=1);

            namespace phpMyFAQ\\Plugin\\{$name};

            use phpMyFAQ\\Plugin\\Plugin;
            use phpMyFAQ\\Plugin\\PluginRegistrar;

            final class {$name}Plugin implements Plugin
            {
                public function register(PluginRegistrar \$registrar): void
                {
                    echo 'noise from register';
                }

                public function __destruct()
                {
                    echo 'noise from the destructor';
                    throw new \\RuntimeException('destructor failed');
                }
            }
            PHP);
        $manifest = $this->relistFiles($name);
        $healthy = $this->writePlugin($this->uniquePluginName('Quiet'));
        $this->record($manifest, PluginState::Active);
        $this->record($healthy, PluginState::Active);

        ob_start();
        $registrations = $this->manager()->registrations();
        $output = (string) ob_get_clean();

        $this->assertSame('', $output);
        $this->assertSame([$healthy->name], array_keys($registrations));
        $this->assertSame(1, $this->repository->find($name)?->loadFailures);
    }

    public function testALoggerThatThrowsDoesNotLeaveTheManager(): void
    {
        $this->configuration
            ->getLogger()
            ->pushHandler(new class extends \Monolog\Handler\AbstractProcessingHandler {
                protected function write(\Monolog\LogRecord $record): void
                {
                    throw new \UnexpectedValueException('The log file cannot be opened.');
                }
            });
        $missing = $this->writePlugin($this->uniquePluginName('Missing'));
        $healthy = $this->writePlugin($this->uniquePluginName('Healthy'));
        $this->record($missing, PluginState::Active);
        $this->record($healthy, PluginState::Active);
        new Filesystem()->remove($missing->directory);
        $errorLog = tempnam(sys_get_temp_dir(), 'pmf-error-log-');
        $previousErrorLog = ini_set('error_log', (string) $errorLog);

        try {
            $this->assertSame([$healthy->name], array_keys($this->manager()->registrations()));
        } finally {
            ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);
        }

        $this->assertSame(1, $this->repository->find($missing->name)?->loadFailures);
        $this->assertStringContainsString(
            'phpMyFAQ: a plugin message could not be logged: The log file cannot be opened.',
            (string) file_get_contents((string) $errorLog),
        );
        unlink((string) $errorLog);
    }

    // ---- files that cannot be read now are a load failure, changed files deactivate -----------

    /**
     * Writes a plugin whose plugin.json lists Helper.php with its hash and whose register() uses it.
     */
    private function writePluginListingHelper(string $name): PluginManifest
    {
        $this->writePlugin($name, register: 'new Helper();', files: [
            'Helper.php' => sprintf("<?php\n\nnamespace phpMyFAQ\\Plugin\\%s;\n\nfinal class Helper {}\n", $name),
        ]);
        $this->writeManifest($name, ['files' => $this->fileHashes($name, ['Helper.php', $name . 'Plugin.php'])]);

        return PluginManifest::fromFile($this->pluginRoot . '/' . $name . '/plugin.json');
    }

    private function assertCountedButStillActive(PluginManifest $manifest): void
    {
        $installed = $this->repository->find($manifest->name);
        $this->assertSame(PluginState::Active, $installed?->state);
        $this->assertSame(1, $installed?->loadFailures);
        $this->assertFalse(class_exists($manifest->entry, false), $manifest->name . ' was included.');
    }

    public function testAnUnreadableEntryFileCountsAsALoadFailure(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod has no effect for root.');
        }

        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        chmod($manifest->entryFile(), 0);

        try {
            $this->assertSame([], $this->manager()->registrations());
        } finally {
            chmod($manifest->entryFile(), 0o644);
        }

        $this->assertCountedButStillActive($manifest);
    }

    public function testAMissingEntryFileCountsAsALoadFailure(): void
    {
        $manifest = $this->writePlugin($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        unlink($manifest->entryFile());

        $this->assertSame([], $this->manager()->registrations());

        $this->assertCountedButStillActive($manifest);
    }

    /**
     * A request hashes no file it does not include (the full walk runs in lifecycle operations), so
     * a listed file counts only when the plugin includes it while it is loaded. The entry file was
     * included by then; the listed file is not.
     */
    public function testAMissingListedFileThePluginLoadsCountsAsALoadFailure(): void
    {
        $manifest = $this->writePluginListingHelper($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        unlink($manifest->directory . '/Helper.php');

        $this->assertSame([], $this->manager()->registrations());

        $installed = $this->repository->find($manifest->name);
        $this->assertSame(PluginState::Active, $installed?->state);
        $this->assertSame(1, $installed?->loadFailures);
        $this->assertTrue($this->hasLogged(Level::Error, 'Helper.php'));
        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $manifest->name . '\\Helper', false));
    }

    public function testAModifiedListedFileThePluginLoadsDeactivatesThePluginAtOnceWithoutIncludingIt(): void
    {
        $manifest = $this->writePluginListingHelper($this->uniquePluginName());
        $this->record($manifest, PluginState::Active);
        $marker = $manifest->directory . '/helper-ran';
        file_put_contents(
            $manifest->directory . '/Helper.php',
            sprintf("\nfile_put_contents('%s', 'ran');\n", $marker),
            FILE_APPEND,
        );

        $this->assertSame([], $this->manager()->registrations());

        // The contract: the verified entry file ran, the modified file was never included, and the
        // plugin is switched off with the file as the reason
        $this->assertTrue(class_exists($manifest->entry, false), 'The entry file did not run.');
        $this->assertFileDoesNotExist($marker);
        $installed = $this->repository->find($manifest->name);
        $this->assertSame(PluginState::Deactivated, $installed?->state);
        $this->assertStringContainsString(
            '"Helper.php" of plugin "' . $manifest->name . '" was not included: it does not match its hash',
            (string) $installed?->deactivationReason,
        );
        $this->assertFalse(class_exists('phpMyFAQ\\Plugin\\' . $manifest->name . '\\Helper', false));
        $this->assertFalse($this->isAutoloadable($manifest));
    }

    // ---- throwing database driver --------------------------------------------------------------

    public function testAFailureThatCannotBeRecordedOnAThrowingDriverNeitherThrowsNorDeactivates(): void
    {
        $this->useThrowingDriver();
        $missing = $this->writePlugin($this->uniquePluginName('Missing'));
        $healthy = $this->writePlugin($this->uniquePluginName('Healthy'));
        $this->record($missing, PluginState::Active);
        $this->record($healthy, PluginState::Active);
        new Filesystem()->remove($missing->directory);
        $this->blockWrites('UPDATE OF load_failures');

        foreach ([1, 2, 3, 4] as $request) {
            $this->assertSame([$healthy->name], array_keys($this->manager()->registrations()), 'request ' . $request);
        }

        $installed = $this->repository->find($missing->name);
        $this->assertSame(PluginState::Active, $installed?->state);
        $this->assertSame(0, $installed?->loadFailures);
        $this->assertTrue($this->hasLogged(Level::Warning, 'could not be recorded'));
    }

    public function testADeactivationThatCannotBeWrittenOnAThrowingDriverDoesNotThrow(): void
    {
        $this->useThrowingDriver();
        $manifest = $this->writePlugin($this->uniquePluginName(), ['phpmyfaq' => '>=4.3 <4.4']);
        $this->record($manifest, PluginState::Active);
        $this->blockWrites('UPDATE OF state');

        $this->assertSame([], $this->manager('4.4.0')->registrations());

        $this->assertSame(PluginState::Active, $this->repository->find($manifest->name)?->state);
        $this->assertFalse(class_exists($manifest->entry, false));
        $this->assertTrue($this->hasLogged(Level::Error, 'could not be deactivated'));
    }

    public function testAMissingPluginTableOnAThrowingDriverLoadsNothing(): void
    {
        $this->useThrowingDriver();
        $this->configuration->getDb()->query('DROP TABLE faqplugins');

        $manager = $this->manager();

        $this->assertSame([], $manager->registrations());
        $this->assertSame('', $manager->triggerEvent('content.footer'));
    }

    /**
     * Source of the class HeaderSubscriber of a plugin: a template extension subscriber of
     * "template.page.header" whose listener runs $body ($event is in scope).
     */
    private function headerSubscriberSource(
        string $pluginName,
        string $body,
        string $point = 'template.page.header',
    ): string {
        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace phpMyFAQ\\Plugin\\{$pluginName};

            use phpMyFAQ\\Plugin\\PluginEvent;
            use phpMyFAQ\\Plugin\\TemplateExtensionSubscriber;

            final class HeaderSubscriber implements TemplateExtensionSubscriber
            {
                public static function getSubscribedEvents(): array
                {
                    return ['{$point}' => 'onHeader'];
                }

                public function onHeader(PluginEvent \$event): void
                {
                    {$body}
                }
            }
            PHP;
    }

    private function activePluginWithHeaderSubscriber(
        string $body,
        string $point = 'template.page.header',
    ): PluginManifest {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin(
            $name,
            ['capabilities' => ['subscribers']],
            register: '$registrar->addSubscriber(new HeaderSubscriber());',
            files: ['HeaderSubscriber.php' => $this->headerSubscriberSource($name, $body, $point)],
        );
        $this->record($manifest, PluginState::Active);

        return $manifest;
    }

    public function testATemplateSubscriberOfAnActivePluginRendersAtItsExtensionPoint(): void
    {
        $this->activePluginWithHeaderSubscriber('$event->setOutput(\'<p>\' . $event->getData() . \'</p>\');');
        $manager = $this->manager();

        $this->assertSame('<p>header</p>', $manager->triggerEvent(TemplateExtensionPoint::PageHeader->value, 'header'));
        // Wired once while loading, not once per call: the output is not doubled.
        $this->assertSame('<p>again</p>', $manager->triggerEvent(TemplateExtensionPoint::PageHeader->value, 'again'));
        $this->assertSame('', $manager->triggerEvent(TemplateExtensionPoint::PageFooter->value));
    }

    public function testAPluginDefinedPointRendersLikeACorePoint(): void
    {
        $this->activePluginWithHeaderSubscriber('$event->setOutput(\'<b>\' . $event->getData() . \'</b>\');', 'hello.world');
        $manager = $this->manager();

        $this->assertTrue($manager->definesTemplatePoint('hello.world'));
        $this->assertFalse($manager->definesTemplatePoint('hello.other'));
        $this->assertSame('<b>World</b>', $manager->triggerEvent('hello.world', 'World'));
        $this->assertSame('', $manager->triggerEvent(TemplateExtensionPoint::PageHeader->value, 'World'));
    }

    public function testAThrowingPluginDefinedPointRendersNothingAndIsLogged(): void
    {
        $manifest = $this->activePluginWithHeaderSubscriber('throw new \TypeError(\'own point exploded\');', 'hello.world');
        $handler = new TestHandler();
        $this->configuration->getLogger()->pushHandler($handler);

        $this->assertSame('', $this->manager()->triggerEvent('hello.world', 'x'));
        $this->assertTrue($handler->hasErrorThatContains('own point exploded'));
        $this->assertTrue($handler->hasErrorThatContains($manifest->slug()));
    }

    public function testThePluginTwigFunctionRendersAPluginDefinedPoint(): void
    {
        $this->activePluginWithHeaderSubscriber('echo \'discarded\'; $event->setOutput(\'<b>\' . $event->getData() . \'</b>\');', 'hello.world');
        $this->activePluginWithHeaderSubscriber('throw new \TypeError(\'own point exploded\');', 'hello.broken');
        $this->useManagerOf($this->configuration, $this->manager());

        ob_start();
        $rendered = PluginTwigExtension::triggerPluginEvent('hello.world', 'World');
        $printed = (string) ob_get_clean();

        $this->assertSame('<b>World</b>', $rendered);
        $this->assertSame('', $printed);
        $this->assertSame('', PluginTwigExtension::triggerPluginEvent('hello.broken'));
        $this->assertSame('', PluginTwigExtension::triggerPluginEvent('hello.unknown'));
    }

    private function useManagerOf(Configuration $configuration, PluginManager $manager): void
    {
        $config = new ReflectionProperty($configuration, 'config');
        $values = $config->getValue($configuration);
        $values['core.pluginManager'] = $manager;
        $config->setValue($configuration, $values);
        $instance = new ReflectionProperty(Configuration::class, 'configuration');
        $instance->setValue(null, $configuration);
    }

    public function testAThrowingTemplateSubscriberRendersNothingAndIsLogged(): void
    {
        $manifest = $this->activePluginWithHeaderSubscriber('throw new \TypeError(\'plugin exploded\');');
        $handler = new TestHandler();
        $this->configuration->getLogger()->pushHandler($handler);

        $this->assertSame('', $this->manager()->triggerEvent(TemplateExtensionPoint::PageHeader->value));
        $this->assertTrue($handler->hasErrorThatContains('plugin exploded'));
        $this->assertTrue($handler->hasErrorThatContains($manifest->slug()));
    }

    public function testTriggerEventSurvivesAListenerAddedOutsideTheWiring(): void
    {
        $handler = new TestHandler();
        $this->configuration->getLogger()->pushHandler($handler);
        $manager = $this->manager();
        $manager->eventDispatcher()->addListener('template.page.footer', static function (): void {
            throw new \RuntimeException('raw listener exploded');
        });

        $this->assertSame('', $manager->triggerEvent('template.page.footer'));
        $this->assertTrue($handler->hasErrorThatContains('raw listener exploded'));
    }

    public function testDomainSubscribersOfActivePluginsAreWiredWhenTheDomainEventDispatcherIsBuilt(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin(
            $name,
            ['capabilities' => ['subscribers']],
            register: '$registrar->addSubscriber(new DemoSubscriber());',
            files: ['DemoSubscriber.php' => <<<PHP
                <?php

                declare(strict_types=1);

                namespace phpMyFAQ\\Plugin\\{$name};

                use Symfony\\Component\\EventDispatcher\\EventSubscriberInterface;

                final class DemoSubscriber implements EventSubscriberInterface
                {
                    public static function getSubscribedEvents(): array
                    {
                        return ['demo.happened' => 'onDemo'];
                    }

                    public function onDemo(object \$event): void
                    {
                    }
                }
                PHP],
        );
        $this->record($manifest, PluginState::Active);

        // The Configuration of the test gets a manager that reads the plugins of this test.
        $shared = $this->configuration->getEventDispatcher();
        $config = new ReflectionProperty(Configuration::class, 'config');
        $config->setValue($this->configuration, [
            ...$config->getValue($this->configuration),
            'core.pluginManager' => new PluginManager($this->configuration, $this->pluginRoot, '4.3.0', $shared),
        ]);

        $this->assertSame([], $shared->getListeners('demo.happened'));

        $this->configuration->getDomainEventDispatcher();
        $this->assertCount(1, $shared->getListeners('demo.happened'));

        // The dispatcher is built once, so the subscriber is added once.
        $this->configuration->getDomainEventDispatcher();
        $this->assertCount(1, $shared->getListeners('demo.happened'));
    }

    public function testAPluginWhoseTemplateSubscriberEchoesCannotWriteIntoThePage(): void
    {
        $this->activePluginWithHeaderSubscriber('echo \'<b>leak</b>\'; $event->setOutput(\'ok\');');
        $manager = $this->manager();

        ob_start();
        $result = $manager->triggerEvent(TemplateExtensionPoint::PageHeader->value);
        $printed = (string) ob_get_clean();

        $this->assertSame('', $printed);
        $this->assertSame('ok', $result);
    }

    public function testAFailingListenerDoesNotDiscardTheOutputOfTheOtherPlugins(): void
    {
        $this->activePluginWithHeaderSubscriber('throw new \\TypeError(\'first plugin exploded\');');
        $this->activePluginWithHeaderSubscriber('$event->setOutput(\'<p>second</p>\');');
        $this->activePluginWithHeaderSubscriber('throw new \\RuntimeException(\'third plugin exploded\');');
        $this->activePluginWithHeaderSubscriber('$event->setOutput(\'<p>fourth</p>\');');

        $output = $this->manager()->triggerEvent(TemplateExtensionPoint::PageHeader->value);

        $this->assertStringContainsString('<p>second</p>', $output);
        $this->assertStringContainsString('<p>fourth</p>', $output);
        $this->assertSame(strlen('<p>second</p><p>fourth</p>'), strlen($output));
        $this->assertTrue($this->hasLogged(Level::Error, 'first plugin exploded'));
        $this->assertTrue($this->hasLogged(Level::Error, 'third plugin exploded'));
    }

    public function testTheSubscribersOfAPluginThatIsNotActiveRenderNothing(): void
    {
        $manifest = $this->activePluginWithHeaderSubscriber('$event->setOutput(\'<p>visible</p>\');');
        $this->repository->changeState($manifest->name, PluginState::Deactivated);

        $this->assertSame('', $this->manager()->triggerEvent(TemplateExtensionPoint::PageHeader->value));
    }

    public function testTheDataOfAnExtensionPointIsExactlyWhatTheCallerPasses(): void
    {
        $this->activePluginWithHeaderSubscriber('$event->setOutput(json_encode($event->getData()));');
        $data = ['faqId' => 7, 'language' => 'en', 'question' => 'Q?', 'answer' => '<p>A</p>'];

        $this->assertSame(
            json_encode($data),
            $this->manager()->triggerEvent(TemplateExtensionPoint::PageHeader->value, $data),
        );
    }

    public function testWithoutActivePluginsAnExtensionPointAddsNothing(): void
    {
        $manager = $this->manager();

        foreach (TemplateExtensionPoint::cases() as $point) {
            $this->assertSame('', $manager->triggerEvent($point->value));
        }
    }
}
