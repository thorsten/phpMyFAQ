<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Setup\Migration\MigrationExecutor;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PluginLifecycleManager::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginLifecycleManagerTest extends TestCase
{
    use PluginFixtures;
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    private Configuration $configuration;

    private PluginRepository $repository;

    private MigrationTracker $tracker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->repository = new PluginRepository($this->configuration);
        $this->tracker = new MigrationTracker($this->configuration);
    }

    private function manager(
        ?PluginIntegrityCheck $integrity = null,
        ?PluginRightsStore $rights = null,
        string $phpMyFaqVersion = '4.3.0',
    ): PluginLifecycleManager {
        return new PluginLifecycleManager(
            $this->configuration,
            $this->repository,
            $integrity ?? new ManifestPresenceCheck(),
            new PluginLoader($this->configuration, new Logger('plugin-test')),
            new PluginMigrations(
                $this->configuration,
                $this->tracker,
                new MigrationExecutor($this->configuration, $this->tracker),
            ),
            $rights ?? new DatabasePluginRights(new BasicPermission($this->configuration)),
            new Filesystem(),
            new Logger('plugin-test'),
            $this->pluginRoot,
            $phpMyFaqVersion,
        );
    }

    private function tamperedFiles(): PluginIntegrityCheck
    {
        return new class implements PluginIntegrityCheck {
            public function verify(PluginManifest $manifest): IntegrityResult
            {
                return IntegrityResult::violated('Entry.php was modified');
            }
        };
    }

    private function brokenRightsStore(): PluginRightsStore
    {
        return new class implements PluginRightsStore {
            public function add(PluginPermission $permission): bool
            {
                return false;
            }

            public function removeAllOf(string $slug): bool
            {
                return false;
            }
        };
    }

    private function assertDone(LifecycleOutcome $outcome): void
    {
        $this->assertTrue($outcome->succeeded(), (string) $outcome->refusal()?->detail);
    }

    private function assertRefused(LifecycleStep $step, LifecycleOutcome $outcome, string $detailContains = ''): void
    {
        $this->assertFalse($outcome->succeeded(), 'The transition was not refused.');
        $this->assertSame($step, $outcome->refusal()?->step, (string) $outcome->refusal()?->detail);
        if ($detailContains !== '') {
            $this->assertStringContainsString($detailContains, (string) $outcome->refusal()?->detail);
        }
    }

    private function tableExists(string $table): bool
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '%s'",
            $db->escape($table),
        ));

        return is_object($db->fetchObject($result));
    }

    private function table(string $name): string
    {
        return 'faqplugin_' . strtolower($name);
    }

    private function rightId(string $name): int
    {
        return new BasicPermission($this->configuration)->getRightId(
            'plugin.' . PluginManifest::slugOf($name) . '.manage',
        );
    }

    private function storedSettings(string $name): int
    {
        $db = $this->configuration->getDb();
        $row = $db->fetchObject($db->query(sprintf(
            "SELECT COUNT(*) AS cnt FROM faqconfig WHERE config_name LIKE 'plugin.%s.%%'",
            $db->escape(PluginManifest::slugOf($name)),
        )));

        return (int) $row->cnt;
    }

    private function trace(PluginManifest $manifest): string
    {
        return (string) new DatabasePluginContext($this->configuration, $manifest, new Logger('plugin-test'))->setting(
            'trace',
        );
    }

    private function migrationKey(string $name, string $version): string
    {
        return 'plugin.' . PluginManifest::slugOf($name) . '.' . $version;
    }

    // ---- install ---------------------------------------------------------------------------

    public function testInstallRunsMigrationsAddsRightsCallsTheHookAndRecordsThePlugin(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);

        $this->assertDone($this->manager()->install($name));

        $installed = $this->repository->find($name);
        $this->assertSame(PluginState::Installed, $installed?->state);
        $this->assertSame('1.0.0', $installed?->version);
        $this->assertSame($manifest->hash(), $installed?->manifestHash);
        $this->assertTrue($this->tableExists($this->table($name)));
        $this->assertTrue($this->tracker->isApplied($this->migrationKey($name, '1.0.0')));
        $this->assertGreaterThan(0, $this->rightId($name));
        $this->assertSame('install,', $this->trace($manifest));
    }

    public function testInstallOfAPluginWithoutLifecycleHooksSucceeds(): void
    {
        $name = $this->uniquePluginName();
        $this->writePlugin($name);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php',
            sprintf(
                "<?php\n\nnamespace phpMyFAQ\\Plugin\\%s;\n\nuse phpMyFAQ\\Plugin\\Plugin;\nuse phpMyFAQ\\Plugin\\PluginRegistrar;\n\nfinal class %sPlugin implements Plugin\n{\n    public function register(PluginRegistrar \$registrar): void\n    {\n    }\n}\n",
                $name,
                $name,
            ),
        );
        $manager = $this->manager();

        $this->assertDone($manager->install($name));
        $this->assertDone($manager->activate($name));
        $this->assertDone($manager->deactivate($name));
        $this->assertDone($manager->uninstall($name));
    }

    public function testInstallRefusesAnUnknownOrInvalidPlugin(): void
    {
        $this->assertRefused(LifecycleStep::Unknown, $this->manager()->install('Missing'), 'not found');
        $this->assertRefused(LifecycleStep::Unknown, $this->manager()->install('../x'), 'not a valid plugin name');

        $name = $this->uniquePluginName();
        $this->writePlugin($name);
        file_put_contents($this->pluginRoot . '/' . $name . '/plugin.json', '{"name": "' . $name . '"}');
        $this->assertRefused(LifecycleStep::Unknown, $this->manager()->install($name), 'phpmyfaq');
    }

    public function testInstallRefusesAPluginThatIsInstalledAlready(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->assertDone($this->manager()->install($name));

        $this->assertRefused(LifecycleStep::State, $this->manager()->install($name), 'already installed');
    }

    /**
     * "Faq1a2b" and "FAQ1a2b" share the slug "faq1a2b". The second one is only a row here: on a
     * case-insensitive file system the two directories could not exist side by side.
     */
    public function testInstallRefusesAPluginWhoseSlugIsTaken(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $this->writeStandardPlugin('Faq' . $suffix);
        $this->repository->add('FAQ' . $suffix, '1.0.0', str_repeat('a', 64));

        $this->assertRefused(LifecycleStep::State, $this->manager()->install('Faq' . $suffix), 'identifier');
    }

    public function testInstallRunsNoPluginCodeWhenTheFilesAreTampered(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);

        $outcome = $this->manager(integrity: $this->tamperedFiles())->install($name);

        $this->assertRefused(LifecycleStep::Integrity, $outcome, 'Entry.php was modified');
        $this->assertNull($this->repository->find($name));
        $this->assertFalse($this->tableExists($this->table($name)));
        $this->assertFalse(class_exists($manifest->entry, false), 'The entry class was loaded.');
    }

    public function testInstallRefusesAPluginThatDoesNotSupportThisVersion(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name, ['phpmyfaq' => '>=5.0']);

        $outcome = $this->manager(phpMyFaqVersion: '4.3.0')->install($name);

        $this->assertRefused(LifecycleStep::Compatibility, $outcome, '>=5.0');
        $this->assertFalse(class_exists($manifest->entry, false), 'The entry class was loaded.');
    }

    public function testInstallRefusesAPluginWhoseRequirementIsMissingOrTooOld(): void
    {
        $required = $this->uniquePluginName('Base');
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($required);
        $this->writeStandardPlugin($name, ['requires' => [$required => '^2.0']]);

        $this->assertRefused(LifecycleStep::Dependencies, $this->manager()->install($name), 'is not installed');

        $this->assertDone($this->manager()->install($required));
        $this->assertRefused(LifecycleStep::Dependencies, $this->manager()->install($name), '^2.0');
    }

    public function testInstallAcceptsAnInstalledRequirementInAMatchingVersion(): void
    {
        $required = $this->uniquePluginName('Base');
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($required);
        $this->writeStandardPlugin($name, ['requires' => [$required => '^1.0']]);
        $this->assertDone($this->manager()->install($required));

        $this->assertDone($this->manager()->install($name));
    }

    public function testInstallStopsAtAFailingMigration(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name, upSql: 'CREATE TABLE');

        $outcome = $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Migrations, $outcome, $this->migrationKey($name, '1.0.0'));
        $this->assertNull($this->repository->find($name));
        $this->assertSame(0, $this->rightId($name));
        $this->assertSame('', $this->trace($manifest));
    }

    public function testInstallStopsWhenARightCannotBeAdded(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);

        $outcome = $this->manager(rights: $this->brokenRightsStore())->install($name);

        $this->assertRefused(LifecycleStep::Permissions, $outcome, 'plugin.' . $manifest->slug() . '.manage');
        $this->assertNull($this->repository->find($name));
        $this->assertSame('', $this->trace($manifest));
    }

    public function testInstallStopsWhenTheInstallHookThrows(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, hooks: ['install' => "throw new \\RuntimeException('no licence');"]);

        $outcome = $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Hook, $outcome, 'no licence');
        $this->assertStringContainsString('install()', (string) $outcome->refusal()?->detail);
        $this->assertNull($this->repository->find($name));
    }

    /**
     * Review Focus 1: an Error, not an Exception, in the plugin's own code.
     */
    public function testInstallSurvivesATypeErrorInRegister(): void
    {
        $name = $this->uniquePluginName();
        $this->writePlugin($name, register: 'strlen([]);');

        $outcome = $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Hook, $outcome, 'register()');
        $this->assertNull($this->repository->find($name));
    }

    public function testInstallRefusesARegistrationThePluginDoesNotDeclare(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, ['capabilities' => ['permissions']]);

        $outcome = $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Hook, $outcome, 'does not declare');
        $this->assertFalse($this->tableExists($this->table($name)));
    }

    public function testAFailedInstallCanBeRepeated(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name, hooks: [
            'install' => "if (!is_file(__DIR__ . '/licence')) { throw new \\RuntimeException('no licence'); }",
        ]);
        $this->assertRefused(LifecycleStep::Hook, $this->manager()->install($name));

        touch($manifest->directory . '/licence');

        $this->assertDone($this->manager()->install($name));
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    // ---- activate --------------------------------------------------------------------------

    public function testActivateCallsTheHookAndSwitchesThePluginOn(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->repository->recordLoadFailure($name);

        $this->assertDone($this->manager()->activate($name));

        $installed = $this->repository->find($name);
        $this->assertSame(PluginState::Active, $installed?->state);
        $this->assertSame(0, $installed?->loadFailures);
        $this->assertSame('install,activate,', $this->trace($manifest));
    }

    public function testActivateStoresTheCurrentManifestHash(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->writeManifest($name, ['description' => 'Changed after the installation.']);

        $this->assertDone($this->manager()->activate($name));

        $this->assertSame($manifest->hash(), $this->repository->find($name)?->manifestHash);
    }

    public function testActivateRefusesAPluginThatIsNotInstalledOrActiveAlready(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);

        $this->assertRefused(LifecycleStep::Unknown, $this->manager()->activate($name), 'not installed');

        $this->manager()->install($name);
        $this->manager()->activate($name);

        $this->assertRefused(LifecycleStep::State, $this->manager()->activate($name), 'already active');
    }

    public function testActivateRefusesFilesOfAnotherVersion(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->assertRefused(LifecycleStep::State, $this->manager()->activate($name), 'update');
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    public function testActivateChecksIntegrityAndCompatibilityAgain(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, ['phpmyfaq' => '>=4.0 <4.4']);
        $this->manager()->install($name);

        $this->assertRefused(
            LifecycleStep::Integrity,
            $this->manager(integrity: $this->tamperedFiles())->activate($name),
        );
        $this->assertRefused(
            LifecycleStep::Compatibility,
            $this->manager(phpMyFaqVersion: '4.4.0')->activate($name),
        );
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    public function testActivateNeedsItsRequirementsToBeActive(): void
    {
        $required = $this->uniquePluginName('Base');
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($required);
        $this->writeStandardPlugin($name, ['requires' => [$required => '^1.0']]);
        $this->manager()->install($required);
        $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Dependencies, $this->manager()->activate($name), 'active');

        $this->manager()->activate($required);

        $this->assertDone($this->manager()->activate($name));
    }

    public function testActivateStaysOffWhenTheHookThrows(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, hooks: ['activate' => "throw new \\LogicException('not configured');"]);
        $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->activate($name), 'not configured');
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    // ---- deactivate ------------------------------------------------------------------------

    public function testDeactivateSwitchesThePluginOffWithAReasonAndCallsTheHook(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);

        $this->assertDone($this->manager()->deactivate($name, 'Switched off by an administrator.'));

        $installed = $this->repository->find($name);
        $this->assertSame(PluginState::Deactivated, $installed?->state);
        $this->assertSame('Switched off by an administrator.', $installed?->deactivationReason);
        $this->assertSame('install,activate,deactivate,', $this->trace($manifest));
        $this->assertTrue($this->tableExists($this->table($name)), 'Deactivating must keep the data.');
    }

    public function testDeactivateRefusesAPluginThatIsNotInstalledOrNotActive(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);

        $this->assertRefused(LifecycleStep::Unknown, $this->manager()->deactivate($name));

        $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::State, $this->manager()->deactivate($name), 'not active');
    }

    public function testDeactivateRefusesAPluginAnotherInstalledPluginRequires(): void
    {
        $required = $this->uniquePluginName('Base');
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($required);
        $this->writeStandardPlugin($name, ['requires' => [$required => '^1.0']]);
        $this->manager()->install($required);
        $this->manager()->activate($required);
        $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Dependants, $this->manager()->deactivate($required), $name);
        $this->assertSame(PluginState::Active, $this->repository->find($required)?->state);
    }

    public function testDeactivateSwitchesOffEvenWhenTheHookThrows(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, hooks: ['deactivate' => "throw new \\RuntimeException('cache locked');"]);
        $this->manager()->install($name);
        $this->manager()->activate($name);

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->deactivate($name), 'cache locked');
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
    }

    public function testDeactivateWorksWhenTheDirectoryIsGone(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);
        new Filesystem()->remove($manifest->directory);

        $this->assertDone($this->manager()->deactivate($name));
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
    }

    // ---- update ----------------------------------------------------------------------------

    public function testUpdateRunsOnlyTheNewMigrationsCallsTheHookAndStoresTheVersion(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);
        touch($manifest->directory . '/second.flag');
        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->assertDone($this->manager()->update($name));

        $installed = $this->repository->find($name);
        $this->assertSame('1.1.0', $installed?->version);
        $this->assertSame($manifest->hash(), $installed?->manifestHash);
        $this->assertSame(PluginState::Active, $installed?->state);
        $this->assertTrue($this->tableExists($this->table($name) . '_two'));
        $this->assertTrue($this->tracker->isApplied($this->migrationKey($name, '1.1.0')));
        $this->assertSame('install,activate,update:1.0.0,', $this->trace($manifest));
    }

    public function testUpdateRefusesTheSameOrAnOlderVersion(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, ['version' => '1.2.0']);
        $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::State, $this->manager()->update($name), 'already');

        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->assertRefused(LifecycleStep::State, $this->manager()->update($name), 'older');
        $this->assertSame('1.2.0', $this->repository->find($name)?->version);
    }

    public function testUpdateRefusesAPluginThatIsNotInstalledOrWhoseFilesAreGone(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);

        $this->assertRefused(LifecycleStep::Unknown, $this->manager()->update($name), 'not installed');

        $this->manager()->install($name);
        new Filesystem()->remove($manifest->directory);

        $this->assertRefused(LifecycleStep::Unknown, $this->manager()->update($name), 'not found');
    }

    public function testUpdateChecksIntegrityAndCompatibilityOfTheNewFiles(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->writeManifest($name, ['version' => '1.1.0', 'phpmyfaq' => '>=5.0']);

        $this->assertRefused(LifecycleStep::Integrity, $this->manager(integrity: $this->tamperedFiles())->update($name));
        $this->assertRefused(LifecycleStep::Compatibility, $this->manager()->update($name));
        $this->assertSame('1.0.0', $this->repository->find($name)?->version);
    }

    public function testUpdateKeepsTheOldVersionWhenTheHookThrows(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, hooks: ['update' => "throw new \\RuntimeException('cannot convert');"]);
        $this->manager()->install($name);
        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->update($name), 'cannot convert');
        $this->assertSame('1.0.0', $this->repository->find($name)?->version);
    }

    // ---- uninstall -------------------------------------------------------------------------

    public function testUninstallLeavesNoTableSettingRightRecordRowOrFileBehind(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);
        $this->assertGreaterThan(0, $this->storedSettings($name));

        $this->assertDone($this->manager()->uninstall($name));

        $this->assertFalse($this->tableExists($this->table($name)));
        $this->assertSame(0, $this->storedSettings($name));
        $this->assertSame(0, $this->rightId($name));
        $this->assertFalse($this->tracker->isApplied($this->migrationKey($name, '1.0.0')));
        $this->assertNull($this->repository->find($name));
        $this->assertDirectoryDoesNotExist($manifest->directory);
    }

    public function testUninstallCallsDeactivateOnlyForAnActivePlugin(): void
    {
        $marker = sys_get_temp_dir() . '/pmf-uninstall-' . bin2hex(random_bytes(6));
        $hooks = [
            'deactivate' => sprintf("file_put_contents('%s', 'deactivate,', FILE_APPEND);", $marker),
            'uninstall' => sprintf("file_put_contents('%s', 'uninstall,', FILE_APPEND);", $marker),
        ];
        $active = $this->uniquePluginName();
        $inactive = $this->uniquePluginName();
        $this->writeStandardPlugin($active, hooks: $hooks);
        $this->writeStandardPlugin($inactive, hooks: $hooks);
        $this->manager()->install($active);
        $this->manager()->activate($active);
        $this->manager()->install($inactive);

        try {
            $this->assertDone($this->manager()->uninstall($active));
            $this->assertSame('deactivate,uninstall,', file_get_contents($marker));

            unlink($marker);
            $this->assertDone($this->manager()->uninstall($inactive));
            $this->assertSame('uninstall,', file_get_contents($marker));
        } finally {
            @unlink($marker);
        }
    }

    public function testUninstallRefusesAPluginThatIsNotInstalledOrThatAnotherPluginRequires(): void
    {
        $required = $this->uniquePluginName('Base');
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($required);
        $this->writeStandardPlugin($name, ['requires' => [$required => '^1.0']]);

        $this->assertRefused(LifecycleStep::Unknown, $this->manager()->uninstall($required));

        $this->manager()->install($required);
        $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Dependants, $this->manager()->uninstall($required), $name);
        $this->assertTrue($this->tableExists($this->table($required)));
    }

    public function testUninstallKeepsTheDataWhenTheHookThrowsButThePluginStaysOff(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name, hooks: ['uninstall' => "throw new \\RuntimeException('export first');"]);
        $this->manager()->install($name);
        $this->manager()->activate($name);

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->uninstall($name), 'export first');

        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertTrue($this->tableExists($this->table($name)));
        $this->assertDirectoryExists($manifest->directory);
    }

    public function testUninstallRunsNoPluginCodeWhenTheFilesAreTampered(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->manager()->install($name);

        $outcome = $this->manager(integrity: $this->tamperedFiles())->uninstall($name);

        $this->assertRefused(LifecycleStep::Integrity, $outcome, 'by hand');
        $this->assertInstanceOf(InstalledPlugin::class, $this->repository->find($name));
    }

    public function testUninstallReportsAMigrationItCouldNotRevert(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->configuration->getDb()->query('DROP TABLE ' . $this->table($name));

        $this->assertRefused(LifecycleStep::Migrations, $this->manager()->uninstall($name), $this->migrationKey($name, '1.0.0'));
        $this->assertInstanceOf(InstalledPlugin::class, $this->repository->find($name));
    }

    public function testUninstallReportsRightsItCouldNotRemove(): void
    {
        $name = $this->uniquePluginName();
        $this->writePlugin($name);
        $this->manager()->install($name);

        $this->assertRefused(
            LifecycleStep::Permissions,
            $this->manager(rights: $this->brokenRightsStore())->uninstall($name),
        );
        $this->assertInstanceOf(InstalledPlugin::class, $this->repository->find($name));
    }

    /**
     * Review Focus 5: the directory of an installed plugin was deleted by hand.
     */
    public function testUninstallRemovesWhatIsStoredForAPluginWhoseDirectoryIsGone(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);
        new Filesystem()->remove($manifest->directory);

        $this->assertDone($this->manager()->uninstall($name));

        $this->assertNull($this->repository->find($name));
        $this->assertSame(0, $this->storedSettings($name));
        $this->assertSame(0, $this->rightId($name));
        $this->assertFalse($this->tracker->isApplied($this->migrationKey($name, '1.0.0')));
    }

    // ---- failure isolation and file system safety ------------------------------------------

    /**
     * @template T
     * @param callable(): T $body
     * @return T
     */
    private function underThrowingErrorHandler(callable $body): mixed
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            return $body();
        } finally {
            restore_error_handler();
        }
    }

    public function testAWholeLifecycleRaisesNoWarning(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $manager = $this->manager();

        $this->underThrowingErrorHandler(function () use ($manager, $name, $manifest): void {
            $this->assertDone($manager->install($name));
            $this->assertDone($manager->activate($name));
            touch($manifest->directory . '/second.flag');
            $this->writeManifest($name, ['version' => '1.1.0']);
            $this->assertDone($manager->update($name));
            $this->assertDone($manager->deactivate($name));
            $this->assertDone($manager->uninstall($name));
        });

        $this->assertDirectoryDoesNotExist($manifest->directory);
    }

    public function testInstallSurvivesAParseErrorInTheEntryFile(): void
    {
        $name = $this->uniquePluginName();
        $this->writePlugin($name);
        file_put_contents($this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php', "<?php\nfinal class {\n");

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->install($name), 'syntax error');
        $this->assertNull($this->repository->find($name));
    }

    public function testInstallSurvivesAParseErrorInAClassThePluginAutoloads(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        file_put_contents($this->pluginRoot . '/' . $name . '/CreateTable.php', "<?php\nnamespace {\n");

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->install($name), 'register()');
        $this->assertNull($this->repository->find($name));
    }

    public function testInstallSurvivesAnEntryClassThatCannotBeConstructed(): void
    {
        $name = $this->uniquePluginName();
        $this->writePlugin($name);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/' . $name . 'Plugin.php',
            sprintf(
                "<?php\nnamespace phpMyFAQ\\Plugin\\%s;\nfinal class %sPlugin implements \\phpMyFAQ\\Plugin\\Plugin\n{\n"
                . "    public function __construct(int \$required) {}\n"
                . "    public function register(\\phpMyFAQ\\Plugin\\PluginRegistrar \$registrar): void {}\n}\n",
                $name,
                $name,
            ),
        );

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->install($name));
        $this->assertNull($this->repository->find($name));
    }

    public function testInstallSurvivesATypeErrorInAHook(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, hooks: ['install' => 'strlen([]);']);

        $outcome = $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Hook, $outcome, 'install()');
        $this->assertNull($this->repository->find($name));
    }

    public function testInstallReportsAMigrationThatThrows(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/CreateTable.php',
            str_replace(
                "\$recorder->addSql('CREATE",
                "throw new \\RuntimeException('broken migration'); \$recorder->addSql('CREATE",
                $this->migrationSource($name, 'CreateTable', '1.0.0', $this->table($name)),
            ),
        );

        $this->assertRefused(LifecycleStep::Migrations, $this->manager()->install($name), 'broken migration');
        $this->assertNull($this->repository->find($name));
    }

    public function testInstallRefusesAPluginDirectoryThatIsASymbolicLink(): void
    {
        $name = $this->uniquePluginName();
        $outside = sys_get_temp_dir() . '/pmf-outside-' . bin2hex(random_bytes(6));
        mkdir($outside);
        $manifest = $this->writeStandardPlugin($name);
        rename($manifest->directory, $outside . '/' . $name);
        symlink($outside . '/' . $name, $manifest->directory);

        try {
            $outcome = $this->manager()->install($name);

            $this->assertRefused(LifecycleStep::Integrity, $outcome, 'symbolic link');
            $this->assertFalse(class_exists($manifest->entry, false), 'The entry class was loaded.');
            $this->assertNull($this->repository->find($name));
        } finally {
            new Filesystem()->remove($outside);
        }
    }

    /**
     * Uninstalling "Faq<x>" must not touch what "Faq<x>Tools" (slug "faq<x>-tools") or
     * "Faq<x>tools" (slug "faq<x>tools") stored.
     */
    public function testUninstallKeepsWhatPluginsWithANeighbouringSlugStored(): void
    {
        $name = 'Faq' . bin2hex(random_bytes(4));
        $this->writeStandardPlugin($name);
        $this->assertDone($this->manager()->install($name));
        $neighbours = [$name . 'Tools', $name . 'tools'];
        $rights = new DatabasePluginRights(new BasicPermission($this->configuration));
        foreach ($neighbours as $neighbour) {
            $slug = PluginManifest::slugOf($neighbour);
            $this->configuration->add('plugin.' . $slug . '.greeting', 'Hello');
            $this->configuration->add('plugin.' . $slug . '.with_underscore', 'Hello');
            $rights->add(new PluginPermission($slug, 'manage'));
            $this->tracker->recordMigration('plugin.' . $slug . '.1.0.0');
        }

        $this->assertDone($this->manager()->uninstall($name));

        $this->assertSame(0, $this->storedSettings($name));
        foreach ($neighbours as $neighbour) {
            $this->assertSame(2, $this->storedSettings($neighbour), $neighbour);
            $this->assertGreaterThan(0, $this->rightId($neighbour), $neighbour);
            $this->assertTrue($this->tracker->isApplied($this->migrationKey($neighbour, '1.0.0')), $neighbour);
        }
    }

    public function testInstallRefusesAPluginWhoseSlugIsTakenByANeighbourOnlyWhenItIsTheSame(): void
    {
        $name = 'Faq' . bin2hex(random_bytes(4));
        $this->writeStandardPlugin($name);
        $this->repository->add($name . 'Tools', '1.0.0', str_repeat('a', 64));

        $this->assertDone($this->manager()->install($name));
    }

    public function testUninstallFollowsNoSymbolicLinkInsideThePluginDirectory(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->assertDone($this->manager()->install($name));
        $outside = sys_get_temp_dir() . '/pmf-outside-' . bin2hex(random_bytes(6));
        mkdir($outside);
        file_put_contents($outside . '/keep.txt', 'keep');
        symlink($outside, $manifest->directory . '/data');

        try {
            $this->assertDone($this->manager()->uninstall($name));

            $this->assertDirectoryDoesNotExist($manifest->directory);
            $this->assertFileExists($outside . '/keep.txt');
        } finally {
            new Filesystem()->remove($outside);
        }
    }

    /**
     * A plugin directory replaced by a link after the installation: the stored data is removed,
     * but the target of the link is never deleted.
     */
    public function testUninstallDoesNotDeleteThroughALinkedPluginDirectory(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->assertDone($this->manager()->install($name));
        $outside = sys_get_temp_dir() . '/pmf-outside-' . bin2hex(random_bytes(6));
        mkdir($outside);
        file_put_contents($outside . '/keep.txt', 'keep');
        new Filesystem()->remove($manifest->directory);
        symlink($outside, $manifest->directory);

        try {
            $outcome = $this->manager()->uninstall($name);

            $this->assertRefused(LifecycleStep::Files, $outcome, 'by hand');
            $this->assertNull($this->repository->find($name));
            $this->assertFileExists($outside . '/keep.txt');
        } finally {
            @unlink($manifest->directory);
            new Filesystem()->remove($outside);
        }
    }

    public function testAPluginCanBeInstalledAgainAfterItWasUninstalled(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->assertDone($this->manager()->install($name));
        $this->assertDone($this->manager()->uninstall($name));
        $manifest = $this->writeStandardPlugin($name);

        $this->assertDone($this->manager()->install($name));

        $this->assertSame(1, $this->storedSettings($name));
        $this->assertSame('install,', $this->trace($manifest));
        $this->assertTrue($this->tableExists($this->table($name)));
    }

    public function testUninstallCallsDeactivateAndStopsWhenItThrows(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, hooks: ['deactivate' => "throw new \\RuntimeException('busy');"]);
        $this->manager()->install($name);
        $this->manager()->activate($name);

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->uninstall($name), 'busy');
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertTrue($this->tableExists($this->table($name)));
    }
}
