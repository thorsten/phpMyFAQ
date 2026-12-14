<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\PdoSqlite;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Setup\Migration\MigrationExecutor;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PluginLifecycleManager::class)]
#[CoversClass(PluginRemoval::class)]
#[CoversClass(PluginRequirements::class)]
#[CoversClass(TransitionGuard::class)]
#[CoversClass(TransitionProgress::class)]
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
            $integrity ?? new PluginIntegrity(),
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
        $this->relistFiles($name);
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

    /**
     * Review Focus 4: a file dropped into the plugin directory, or a link, refuses install and
     * activate before any code of the plugin runs.
     */
    public function testInstallAndActivateRefuseAnUnlistedFileAndASymbolicLink(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        file_put_contents($manifest->directory . '/shell.php', '<?php');

        $outcome = $this->manager()->install($name);
        $this->assertRefused(LifecycleStep::Integrity, $outcome, 'The file "shell.php" is not listed in plugin.json.');
        $this->assertStringNotContainsString('..', (string) $outcome->refusal()?->detail);
        $this->assertNull($this->repository->find($name));
        $this->assertFalse(class_exists($manifest->entry, false));

        unlink($manifest->directory . '/shell.php');
        $this->assertDone($this->manager()->install($name));
        symlink($manifest->directory . '/CreateTable.php', $manifest->directory . '/Alias.php');

        $this->assertRefused(
            LifecycleStep::Integrity,
            $this->manager()->activate($name),
            'The entry "Alias.php" is a symbolic link.',
        );
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    /**
     * A plugin whose plugin.json lists Helper.php, which register() never includes: only the full
     * check of the lifecycle operations sees a change of it.
     */
    private function writePluginWithUnusedHelper(string $name): PluginManifest
    {
        $this->writeStandardPlugin($name);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/Helper.php',
            sprintf("<?php\nnamespace phpMyFAQ\\Plugin\\%s;\nfinal class Helper {}\n", $name),
        );

        return $this->relistFiles($name);
    }

    public function testActivateAndUpdateAreRefusedForAChangedListedFileThePluginNeverIncludes(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePluginWithUnusedHelper($name);
        $this->assertDone($this->manager()->install($name));
        file_put_contents($manifest->directory . '/Helper.php', "\n// changed\n", FILE_APPEND);

        $this->assertRefused(LifecycleStep::Integrity, $this->manager()->activate($name), '"Helper.php" does not match its hash');
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);

        $this->writeManifest($name, ['version' => '1.1.0', 'files' => $manifest->files]);
        $this->assertRefused(LifecycleStep::Integrity, $this->manager()->update($name), '"Helper.php" does not match its hash');
        $this->assertSame('1.0.0', $this->repository->find($name)?->version);
    }

    public function testActivateAndUpdateAreRefusedForAMissingListedFile(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePluginWithUnusedHelper($name);
        $this->assertDone($this->manager()->install($name));
        unlink($manifest->directory . '/Helper.php');

        $this->assertRefused(LifecycleStep::Integrity, $this->manager()->activate($name), '"Helper.php" is listed but missing');

        $this->writeManifest($name, ['version' => '1.1.0', 'files' => $manifest->files]);
        $this->assertRefused(LifecycleStep::Integrity, $this->manager()->update($name), '"Helper.php" is listed but missing');
    }

    public function testInstallIsRefusedForAWrongHash(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePluginWithUnusedHelper($name);
        $this->writeManifest($name, ['files' => [...$manifest->files, 'Helper.php' => 'sha256:' . str_repeat('0', 64)]]);

        $this->assertRefused(LifecycleStep::Integrity, $this->manager()->install($name), '"Helper.php" does not match its hash');
        $this->assertNull($this->repository->find($name));
    }

    public function testAnUpdateWithACorrectNewFilesBlockSucceeds(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePluginWithUnusedHelper($name);
        $this->assertDone($this->manager()->install($name));
        $this->assertDone($this->manager()->activate($name));
        file_put_contents($manifest->directory . '/Helper.php', "\n// version 1.1.0\n", FILE_APPEND);
        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->assertDone($this->manager()->update($name));
        $this->assertSame('1.1.0', $this->repository->find($name)?->version);
        $this->assertSame(PluginState::Active, $this->repository->find($name)?->state);
    }

    public function testAFailedInstallCanBeRepeated(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name, hooks: [
            'install' => "if (!is_file(__DIR__ . '/licence')) { throw new \\RuntimeException('no licence'); }",
        ]);
        $this->assertRefused(LifecycleStep::Hook, $this->manager()->install($name));
        // No transaction: migrations and rights stay, the plugin is not recorded
        $this->assertTrue($this->tableExists($this->table($name)));
        $this->assertGreaterThan(0, $this->rightId($name));
        $this->assertNull($this->repository->find($name));

        touch($manifest->directory . '/licence');
        $this->relistFiles($name);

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

        // The manifest as it is on disk now: a manifest object hashes the plugin.json it was parsed from
        $current = PluginManifest::fromFile($manifest->directory . '/plugin.json');
        $this->assertSame($current->hash(), $this->repository->find($name)?->manifestHash);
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
        $current = PluginManifest::fromFile($manifest->directory . '/plugin.json');
        $this->assertSame($current->hash(), $installed?->manifestHash);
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
        $this->relistFiles($name);

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->install($name), 'syntax error');
        $this->assertNull($this->repository->find($name));
    }

    public function testInstallSurvivesAParseErrorInAClassThePluginAutoloads(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        file_put_contents($this->pluginRoot . '/' . $name . '/CreateTable.php', "<?php\nnamespace {\n");
        $this->relistFiles($name);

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
        $this->relistFiles($name);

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
        $this->relistFiles($name);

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

    /**
     * A link in the plugin directory before the uninstallation fails the integrity check, so the
     * plugin's own uninstall() creates it here, after the check and before the directory is removed.
     */
    public function testUninstallFollowsNoSymbolicLinkInsideThePluginDirectory(): void
    {
        $name = $this->uniquePluginName();
        $outside = sys_get_temp_dir() . '/pmf-outside-' . bin2hex(random_bytes(6));
        mkdir($outside);
        file_put_contents($outside . '/keep.txt', 'keep');
        $manifest = $this->writeStandardPlugin($name, hooks: [
            'uninstall' => sprintf("symlink('%s', __DIR__ . '/data');", $outside),
        ]);
        $this->assertDone($this->manager()->install($name));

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

    // ---- fix round 1 -----------------------------------------------------------------------

    /**
     * Makes the given statements on a table fail, as a broken database would.
     */
    private function blockWrites(string $table, string $event, string $when = ''): void
    {
        $this->configuration->getDb()->query(sprintf(
            "CREATE TRIGGER block_%s_%s BEFORE %s ON %s %s BEGIN SELECT RAISE(ABORT, 'blocked by the test'); END",
            $table,
            bin2hex(random_bytes(4)),
            $event,
            $table,
            $when,
        ));
    }

    private function pluginClassExists(string $name, string $class): bool
    {
        return class_exists('phpMyFAQ\\Plugin\\' . $name . '\\' . $class);
    }

    private function writePluginWithOtherClass(string $name, array $hooks = []): PluginManifest
    {
        $this->writeStandardPlugin($name, hooks: $hooks);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/Other.php',
            sprintf("<?php\nnamespace phpMyFAQ\\Plugin\\%s;\nfinal class Other {}\n", $name),
        );

        return $this->relistFiles($name);
    }

    public function testOnlyAnActivePluginStaysAutoloadable(): void
    {
        $installed = $this->uniquePluginName();
        $active = $this->uniquePluginName();
        $this->writePluginWithOtherClass($installed);
        $this->writePluginWithOtherClass($active);

        $this->assertDone($this->manager()->install($installed));
        $this->assertDone($this->manager()->install($active));
        $this->assertDone($this->manager()->activate($active));

        $this->assertFalse($this->pluginClassExists($installed, 'Other'));
        $this->assertTrue($this->pluginClassExists($active, 'Other'));
    }

    public function testARefusedTransitionLeavesThePluginNotAutoloadable(): void
    {
        $name = $this->uniquePluginName();
        $this->writePluginWithOtherClass($name, ['install' => "throw new \\RuntimeException('no');"]);

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->install($name));

        $this->assertFalse($this->pluginClassExists($name, 'Other'));
    }

    public function testADeactivatedPluginIsNoLongerAutoloadable(): void
    {
        $name = $this->uniquePluginName();
        $this->writePluginWithOtherClass($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);

        $this->assertDone($this->manager()->deactivate($name));

        $this->assertFalse($this->pluginClassExists($name, 'Other'));
    }

    public function testAnUninstalledPluginIsNoLongerAutoloadable(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePluginWithOtherClass($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);
        // Keep the files: the class must not be served from them after the uninstallation
        $this->repository->changeState($name, PluginState::Active);
        $copy = $this->pluginRoot . '/../pmf-copy-' . bin2hex(random_bytes(4));
        new Filesystem()->mirror($manifest->directory, $copy);

        try {
            $this->assertDone($this->manager()->uninstall($name));
            new Filesystem()->mirror($copy, $manifest->directory);

            $this->assertFalse($this->pluginClassExists($name, 'Other'));
        } finally {
            new Filesystem()->remove($copy);
        }
    }

    /**
     * @param array<string, string> $hooks
     */
    private function storeWithForeignHash(string $name, PluginState $state, array $hooks): PluginManifest
    {
        $manifest = $this->writeStandardPlugin($name, hooks: $hooks);
        $this->repository->add($name, '1.0.0', str_repeat('0', 64));
        $this->repository->changeState($name, $state);

        return $manifest;
    }

    public function testDeactivateRunsNoCodeOfFilesThatAreNotTheInstalledOnes(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $name = $this->uniquePluginName();
        $manifest = $this->storeWithForeignHash($name, PluginState::Active, [
            'deactivate' => sprintf("touch('%s');", $marker),
        ]);

        $this->assertRefused(LifecycleStep::Integrity, $this->manager()->deactivate($name), 'installed');

        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertFileDoesNotExist($marker);
        $this->assertFalse(class_exists($manifest->entry, false), 'The entry class was loaded.');
    }

    public function testUninstallRunsNoCodeOfFilesThatAreNotTheInstalledOnes(): void
    {
        $marker = $this->pluginRoot . '/marker';
        $name = $this->uniquePluginName();
        $manifest = $this->storeWithForeignHash($name, PluginState::Installed, [
            'uninstall' => sprintf("touch('%s');", $marker),
        ]);

        $this->assertRefused(LifecycleStep::Integrity, $this->manager()->uninstall($name), 'by hand');

        $this->assertInstanceOf(InstalledPlugin::class, $this->repository->find($name));
        $this->assertFileDoesNotExist($marker);
        $this->assertFalse(class_exists($manifest->entry, false), 'The entry class was loaded.');
    }

    public function testDeactivateRunsNoCodeWhenTheIntegrityCheckFails(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);

        $this->assertRefused(
            LifecycleStep::Integrity,
            $this->manager(integrity: $this->tamperedFiles())->deactivate($name),
            'Entry.php was modified',
        );

        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertSame('install,activate,', $this->trace($manifest));
    }

    public function testTheStoredHashIsTakenBeforeThePluginCodeRuns(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name, hooks: [
            'install' => 'file_put_contents(__FILE__, "\n// rewritten by the plugin\n", FILE_APPEND);',
        ]);
        $hashBefore = $manifest->hash();

        $this->assertDone($this->manager()->install($name));

        $this->assertSame($hashBefore, $this->repository->find($name)?->manifestHash);
        $this->assertNotSame($manifest->hash(), $this->repository->find($name)?->manifestHash);
    }

    public function testTheManagerOfAnInstallationInstallsAndActivatesPluginsOfItsDirectoryForTheRunningVersion(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $manager = PluginLifecycleManager::forConfiguration($this->configuration, new PluginIntegrity(), $this->pluginRoot);

        $this->assertDone($manager->install($name));
        $this->assertDone($manager->activate($name));

        $this->assertSame(PluginState::Active, $this->repository->find($name)?->state);
        $this->assertSame('install,activate,', $this->trace($manifest));
        $this->assertRefused(LifecycleStep::State, $manager->install($name), 'already installed');
    }

    public function testTheManagerOfAnInstallationLogsAFailedWriteOfTheRegistry(): void
    {
        // Sqlite3 returns false for a failed statement; PdoSqlite throws, as most drivers do
        $this->configuration = new Configuration($this->connectToTestDatabaseCopy(new PdoSqlite()));
        $this->configuration->getAll();
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $log = new TestHandler();
        $this->configuration->getLogger()->pushHandler($log);
        $this->blockWrites('faqplugins', 'INSERT');

        $manager = PluginLifecycleManager::forConfiguration($this->configuration, new PluginIntegrity(), $this->pluginRoot);

        $this->assertRefused(LifecycleStep::State, $manager->install($name), 'could not be recorded');
        $this->assertTrue($log->hasWarningThatContains('A statement on faqplugins failed.'));
    }

    /**
     * A plugin whose register() throws while a flag file outside of its directory exists, so the
     * plugin can be installed and activated first and fail to load afterwards, with its files
     * unchanged.
     */
    private function writePluginThatFailsToLoadWhileFlagged(string $name): string
    {
        $flag = $this->pluginRoot . '-broken.flag';
        $this->writePlugin($name, register: sprintf(
            'if (is_file(%s)) { throw new \RuntimeException(\'register broke\'); }',
            var_export($flag, true),
        ));

        return $flag;
    }

    public function testActivateRefusesAPluginWhoseDirectoryIsGone(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->assertDone($this->manager()->install($name));
        new Filesystem()->remove($manifest->directory);

        $this->assertRefused(LifecycleStep::Unknown, $this->manager()->activate($name));

        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    public function testActivateStaysOffWhenTheCodeOfThePluginCannotBeLoaded(): void
    {
        $name = $this->uniquePluginName();
        $flag = $this->writePluginThatFailsToLoadWhileFlagged($name);
        $this->assertDone($this->manager()->install($name));
        touch($flag);

        try {
            $this->assertRefused(LifecycleStep::Hook, $this->manager()->activate($name), 'register broke');
        } finally {
            unlink($flag);
        }

        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    public function testDeactivateSwitchesThePluginOffAndReportsTheLoadFailureWhenItsCodeCannotBeLoaded(): void
    {
        $name = $this->uniquePluginName();
        $flag = $this->writePluginThatFailsToLoadWhileFlagged($name);
        $this->assertDone($this->manager()->install($name));
        $this->assertDone($this->manager()->activate($name));
        touch($flag);

        try {
            $outcome = $this->manager()->deactivate($name);
        } finally {
            unlink($flag);
        }

        $this->assertRefused(LifecycleStep::Hook, $outcome, 'register broke');
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
    }

    public function testADestructorThatThrowsDoesNotEscapeTheManager(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin($name);
        file_put_contents($manifest->entryFile(), str_replace(
            '    public function register(',
            "    public function __destruct()\n    {\n        throw new \\RuntimeException('destructor failed');\n    }\n\n    public function register(",
            (string) file_get_contents($manifest->entryFile()),
        ));
        $this->relistFiles($name);

        $outcome = $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Hook, $outcome, 'destructor failed');
        $this->assertStringContainsString('stored', (string) $outcome->refusal()?->detail);
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    public function testAFailedUpdateOfAnActivePluginDeactivatesItAndCanBeRepeated(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        file_put_contents($manifest->directory . '/SecondTable.php', str_replace(
            "\$recorder->addSql('CREATE",
            "if (!is_file(__DIR__ . '/fixed.flag')) { throw new \\RuntimeException('second migration broken'); } \$recorder->addSql('CREATE",
            $this->migrationSource($name, 'SecondTable', '1.1.0', $this->table($name) . '_two'),
        ));
        $this->relistFiles($name);
        $this->assertDone($this->manager()->install($name));
        $this->assertDone($this->manager()->activate($name));
        touch($manifest->directory . '/second.flag');
        $this->writeManifest($name, ['version' => '1.1.0']);

        $outcome = $this->manager()->update($name);

        $this->assertRefused(LifecycleStep::Migrations, $outcome, 'second migration broken');
        $this->assertStringContainsString('deactivated', (string) $outcome->refusal()?->detail);
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertSame('1.0.0', $this->repository->find($name)?->version);

        touch($manifest->directory . '/fixed.flag');
        $this->relistFiles($name);

        $this->assertDone($this->manager()->update($name));
        $this->assertDone($this->manager()->activate($name));
        $this->assertSame(PluginState::Active, $this->repository->find($name)?->state);
    }

    public function testAnUpdateRefusedBeforeAnyWriteLeavesAnActivePluginActive(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);
        $this->writeManifest($name, ['version' => '1.1.0', 'phpmyfaq' => '>=5.0']);

        $this->assertRefused(LifecycleStep::Compatibility, $this->manager()->update($name));

        $this->assertSame(PluginState::Active, $this->repository->find($name)?->state);
    }

    public function testUpdateIsRefusedWhenCodeOfTheOldVersionIsStillLoaded(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->assertDone($this->manager()->install($name));
        file_put_contents($manifest->entryFile(), "\n// version 1.1.0\n", FILE_APPEND);
        $this->writeManifest($name, ['version' => '1.1.0']);
        $hash = $this->repository->find($name)?->manifestHash;

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->update($name), 'already loaded');

        $this->assertSame('1.0.0', $this->repository->find($name)?->version);
        $this->assertSame($hash, $this->repository->find($name)?->manifestHash);
        $this->assertSame('install,', $this->trace($manifest));
    }

    public function testUpdateIsRefusedWhenARightCannotBeAdded(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->assertRefused(LifecycleStep::Permissions, $this->manager(rights: $this->brokenRightsStore())->update($name));
        $this->assertSame('1.0.0', $this->repository->find($name)?->version);
    }

    public function testInstallReportsThatThePluginCouldNotBeRecorded(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->blockWrites('faqplugins', 'INSERT');

        $this->assertRefused(LifecycleStep::State, $this->manager()->install($name), 'could not be recorded');
    }

    public function testActivateReportsAStateItCouldNotStore(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->blockWrites('faqplugins', 'UPDATE', "WHEN NEW.state = 'active'");

        $this->assertRefused(LifecycleStep::State, $this->manager()->activate($name), 'not active');
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    public function testDeactivateReportsAStateItCouldNotStore(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);
        $this->blockWrites('faqplugins', 'UPDATE', "WHEN NEW.state = 'deactivated'");

        $this->assertRefused(LifecycleStep::State, $this->manager()->deactivate($name), 'still active');
        $this->assertSame(PluginState::Active, $this->repository->find($name)?->state);
        $this->assertSame('install,activate,', $this->trace($manifest));
    }

    public function testUpdateReportsAVersionItCouldNotStore(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->writeManifest($name, ['version' => '1.1.0']);
        $this->blockWrites('faqplugins', 'UPDATE OF version');

        $this->assertRefused(LifecycleStep::State, $this->manager()->update($name), 'could not be stored');
        $this->assertSame('1.0.0', $this->repository->find($name)?->version);
    }

    public function testUninstallReportsThatAnActivePluginCouldNotBeSwitchedOff(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);
        $this->blockWrites('faqplugins', 'UPDATE', "WHEN NEW.state = 'deactivated'");

        $this->assertRefused(LifecycleStep::State, $this->manager()->uninstall($name), 'still active');
        $this->assertTrue($this->tableExists($this->table($name)));
    }

    public function testUninstallReportsARowItCouldNotDelete(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        $this->blockWrites('faqplugins', 'DELETE');

        $this->assertRefused(LifecycleStep::State, $this->manager()->uninstall($name), 'faqplugins');
        $this->assertInstanceOf(InstalledPlugin::class, $this->repository->find($name));
        $this->assertDirectoryExists($manifest->directory);
    }

    public function testUninstallReportsMigrationRecordsItCouldNotForget(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->manager()->install($name);
        new Filesystem()->remove($manifest->directory);
        $this->blockWrites('faqmigrations', 'DELETE');

        $this->assertRefused(LifecycleStep::Migrations, $this->manager()->uninstall($name), 'migration record');
        $this->assertInstanceOf(InstalledPlugin::class, $this->repository->find($name));
    }

    public function testOutputOfAHookIsDiscarded(): void
    {
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name, hooks: ['install' => "echo 'from the install hook';"]);

        $this->expectOutputString('');
        $this->assertDone($this->manager()->install($name));
    }

    // ---- throwing database driver (fix round 2) --------------------------------------------

    /**
     * PdoSqlite throws on a failed statement, as every driver but Sqlite3 does.
     */
    private function useThrowingDriver(): void
    {
        $this->configuration = new Configuration($this->connectToTestDatabaseCopy(new \phpMyFAQ\Database\PdoSqlite()));
        $this->configuration->getAll();
        $this->repository = new PluginRepository($this->configuration);
        $this->tracker = new MigrationTracker($this->configuration);
    }

    private function activeAtVersionOneOne(string $name): void
    {
        $this->writeStandardPlugin($name);
        $this->assertDone($this->manager()->install($name));
        $this->assertDone($this->manager()->activate($name));
        $this->writeManifest($name, ['version' => '1.1.0']);
    }

    public function testAThrowingVersionWriteDeactivatesAnActivePlugin(): void
    {
        $this->useThrowingDriver();
        $name = $this->uniquePluginName();
        $this->activeAtVersionOneOne($name);
        $this->blockWrites('faqplugins', 'UPDATE OF version');

        $outcome = $this->manager()->update($name);

        $this->assertRefused(LifecycleStep::State, $outcome, 'new version could not be stored');
        $this->assertStringContainsString('was deactivated', (string) $outcome->refusal()?->detail);
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertSame('1.0.0', $this->repository->find($name)?->version);
    }

    public function testAThrowingDeactivatingWriteReportsThatThePluginIsStillActive(): void
    {
        $this->useThrowingDriver();
        $name = $this->uniquePluginName();
        $this->activeAtVersionOneOne($name);
        $this->blockWrites('faqplugins', 'UPDATE OF version');
        $this->blockWrites('faqplugins', 'UPDATE', "WHEN NEW.state = 'deactivated'");

        $outcome = $this->manager()->update($name);

        $this->assertRefused(LifecycleStep::State, $outcome, 'still active');
        $this->assertSame(PluginState::Active, $this->repository->find($name)?->state);
    }

    public function testEveryTransitionReportsAThrowingStateWrite(): void
    {
        $this->useThrowingDriver();
        $installed = $this->uniquePluginName();
        $active = $this->uniquePluginName();
        $refused = $this->uniquePluginName();
        $this->writeStandardPlugin($installed);
        $this->writeStandardPlugin($active);
        $this->writeStandardPlugin($refused);
        $this->assertDone($this->manager()->install($installed));
        $this->assertDone($this->manager()->install($active));
        $this->assertDone($this->manager()->activate($active));

        $this->blockWrites('faqplugins', 'INSERT');
        $this->assertRefused(LifecycleStep::State, $this->manager()->install($refused), 'could not be recorded');

        $this->blockWrites('faqplugins', 'UPDATE', "WHEN NEW.state = 'active'");
        $this->assertRefused(LifecycleStep::State, $this->manager()->activate($installed), 'not active');
        $this->assertSame(PluginState::Installed, $this->repository->find($installed)?->state);

        $this->blockWrites('faqplugins', 'UPDATE', "WHEN NEW.state = 'deactivated'");
        $this->assertRefused(LifecycleStep::State, $this->manager()->deactivate($active), 'still active');
        $this->assertRefused(LifecycleStep::State, $this->manager()->uninstall($active), 'still active');
        $this->assertSame(PluginState::Active, $this->repository->find($active)?->state);

        $this->blockWrites('faqplugins', 'DELETE');
        $this->assertRefused(LifecycleStep::State, $this->manager()->uninstall($installed), 'faqplugins');
        $this->assertInstanceOf(InstalledPlugin::class, $this->repository->find($installed));
    }

    // ---- registry and row agree after an update (fix round 2) ------------------------------

    public function testASuccessfulUpdateKeepsAnActivePluginAutoloadable(): void
    {
        $name = $this->uniquePluginName();
        $this->writePluginWithOtherClass($name);
        $this->manager()->install($name);
        $this->manager()->activate($name);
        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->assertDone($this->manager()->update($name));

        $this->assertSame(PluginState::Active, $this->repository->find($name)?->state);
        $this->assertTrue($this->pluginClassExists($name, 'Other'));
    }

    /**
     * register() of the new files throws before any write: the plugin stays active, and so does
     * its registration in the autoloader.
     */
    public function testAnUpdateWhoseNewCodeFailsToLoadLeavesAnActivePluginActiveAndAutoloadable(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin(
            $name,
            register: "if (is_file(__DIR__ . '/broken.flag')) { throw new \\RuntimeException('new code broken'); }",
            files: ['Other.php' => sprintf("<?php\nnamespace phpMyFAQ\\Plugin\\%s;\nfinal class Other {}\n", $name)],
        );
        $this->manager()->install($name);
        $this->manager()->activate($name);
        touch($manifest->directory . '/broken.flag');
        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->assertRefused(LifecycleStep::Hook, $this->manager()->update($name), 'new code broken');

        $this->assertSame(PluginState::Active, $this->repository->find($name)?->state);
        $this->assertTrue($this->pluginClassExists($name, 'Other'));
    }

    public function testAnUninstallRefusedForForeignFilesNamesBothWaysOutAndTheSecondOneWorks(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->storeWithForeignHash($name, PluginState::Installed, []);
        $slug = PluginManifest::slugOf($name);
        $this->configuration->add('plugin.' . $slug . '.greeting', 'Hello');
        new DatabasePluginRights(new BasicPermission($this->configuration))->add(new PluginPermission($slug, 'manage'));
        $this->tracker->ensureTableExists();
        $this->tracker->recordMigration($this->migrationKey($name, '1.0.0'));

        $outcome = $this->manager()->uninstall($name);

        $this->assertRefused(LifecycleStep::Integrity, $outcome, 'restore the installed files');
        $this->assertStringContainsString('remove the directory', (string) $outcome->refusal()?->detail);

        new Filesystem()->remove($manifest->directory);

        $this->assertDone($this->manager()->uninstall($name));
        $this->assertNull($this->repository->find($name));
        $this->assertSame(0, $this->storedSettings($name));
        $this->assertSame(0, $this->rightId($name));
        $this->assertFalse($this->tracker->isApplied($this->migrationKey($name, '1.0.0')));
    }

    public function testARefusalSurvivesADestructorThatThrowsAfterwards(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name, upSql: 'CREATE TABLE');
        file_put_contents($manifest->entryFile(), str_replace(
            '    public function register(',
            "    public function __destruct()\n    {\n        throw new \\RuntimeException('destructor failed');\n    }\n\n    public function register(",
            (string) file_get_contents($manifest->entryFile()),
        ));
        $this->relistFiles($name);

        $outcome = $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Migrations, $outcome, $this->migrationKey($name, '1.0.0'));
        $this->assertStringContainsString('destructor failed', (string) $outcome->refusal()?->detail);
        $this->assertNull($this->repository->find($name));
    }

    // ---- unreadable registry and PdoSqlite DDL (fix round 3) -------------------------------

    /**
     * PdoSqlite whose SELECTs on faqplugins matching $failingReads throw, while writes work.
     */
    private function useDriverWhoseReadsCanFail(): object
    {
        $driver = new class extends \phpMyFAQ\Database\PdoSqlite {
            public ?string $failingReads = null;

            public function query(string $query, int $offset = 0, int $rowcount = 0): mixed
            {
                if ($this->failingReads !== null && preg_match($this->failingReads, $query) === 1) {
                    throw new \phpMyFAQ\Core\Exception('SQLSTATE[HY000]: read failed by the test');
                }

                return parent::query($query, $offset, $rowcount);
            }
        };
        $this->configuration = new Configuration($this->connectToTestDatabaseCopy($driver));
        $this->configuration->getAll();
        $this->repository = new PluginRepository($this->configuration);
        $this->tracker = new MigrationTracker($this->configuration);

        return $driver;
    }

    private const string EVERY_REGISTRY_READ = '/^\s*SELECT\b.*\bFROM\s+faqplugins\b/is';

    private function assertUnreadable(LifecycleOutcome $outcome): void
    {
        $this->assertRefused(LifecycleStep::State, $outcome, 'could not be read');
        $this->assertStringContainsString('nothing was changed', (string) $outcome->refusal()?->detail);
    }

    public function testInstallOfAnInstalledPluginIsRefusedWhenTheRegistryCannotBeRead(): void
    {
        $driver = $this->useDriverWhoseReadsCanFail();
        $name = $this->uniquePluginName();
        $manifest = $this->writeStandardPlugin($name);
        $this->assertDone($this->manager()->install($name));

        $driver->failingReads = self::EVERY_REGISTRY_READ;
        $this->assertUnreadable($this->manager()->install($name));
        $driver->failingReads = null;

        $this->assertSame('install,', $this->trace($manifest));
        $this->assertSame(PluginState::Installed, $this->repository->find($name)?->state);
    }

    public function testEveryTransitionIsRefusedWhenTheRegistryCannotBeRead(): void
    {
        $driver = $this->useDriverWhoseReadsCanFail();
        $installed = $this->uniquePluginName();
        $active = $this->uniquePluginName();
        $installedManifest = $this->writeStandardPlugin($installed);
        $activeManifest = $this->writeStandardPlugin($active);
        $this->assertDone($this->manager()->install($installed));
        $this->assertDone($this->manager()->install($active));
        $this->assertDone($this->manager()->activate($active));
        $this->writeManifest($active, ['version' => '1.1.0']);

        $driver->failingReads = self::EVERY_REGISTRY_READ;
        $this->assertUnreadable($this->manager()->activate($installed));
        $this->assertUnreadable($this->manager()->uninstall($installed));
        $this->assertUnreadable($this->manager()->deactivate($active));
        $this->assertUnreadable($this->manager()->update($active));
        $driver->failingReads = null;

        $this->assertSame(PluginState::Installed, $this->repository->find($installed)?->state);
        $this->assertSame(PluginState::Active, $this->repository->find($active)?->state);
        $this->assertSame('1.0.0', $this->repository->find($active)?->version);
        $this->assertSame('install,', $this->trace($installedManifest));
        $this->assertSame('install,activate,', $this->trace($activeManifest));
        $this->assertTrue($this->tableExists($this->table($installed)));
    }

    public function testAPluginOthersRequireStaysWhenTheirListCannotBeRead(): void
    {
        $driver = $this->useDriverWhoseReadsCanFail();
        $required = $this->uniquePluginName('Base');
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($required);
        $this->writeStandardPlugin($name, ['requires' => [$required => '^1.0']]);
        $this->assertDone($this->manager()->install($required));
        $this->assertDone($this->manager()->activate($required));
        $this->assertDone($this->manager()->install($name));

        // find() still works, all() does not
        $driver->failingReads = '/FROM\s+faqplugins\s+ORDER BY/i';
        $this->assertUnreadable($this->manager()->deactivate($required));
        $this->assertUnreadable($this->manager()->uninstall($required));
        $driver->failingReads = null;

        $this->assertSame(PluginState::Active, $this->repository->find($required)?->state);
        $this->assertTrue($this->tableExists($this->table($required)));
    }

    public function testAPluginWithATableIsInstalledAndUninstalledOnPdoSqlite(): void
    {
        $this->useThrowingDriver();
        $name = $this->uniquePluginName();
        $this->writeStandardPlugin($name);

        $this->assertDone($this->manager()->install($name));
        $this->assertTrue($this->tableExists($this->table($name)));
        $this->assertDone($this->manager()->uninstall($name));

        $this->assertFalse($this->tableExists($this->table($name)));
        $this->assertFalse($this->tracker->isApplied($this->migrationKey($name, '1.0.0')));
        $this->assertNull($this->repository->find($name));
    }

    public function testAMigrationThatDropsATableRunsOnPdoSqlite(): void
    {
        $this->useThrowingDriver();
        $name = $this->uniquePluginName();
        $old = $this->table($name) . '_old';
        $this->configuration->getDb()->query(sprintf('CREATE TABLE %s (id INTEGER)', $old));
        $this->writeStandardPlugin($name, upSql: 'DROP TABLE ' . $old);

        $this->assertDone($this->manager()->install($name));

        $this->assertFalse($this->tableExists($old));
    }

    // ---- settings (task 3.6) ---------------------------------------------------------------

    private function writePluginWithSettings(string $name): PluginManifest
    {
        $slug = PluginManifest::slugOf($name);

        return $this->writePlugin(
            $name,
            register: <<<PHP
                \$registrar->addSetting(new \\phpMyFAQ\\Plugin\\PluginSetting('threshold', '5', 'plugin.{$slug}.threshold'));
                if (is_file(__DIR__ . '/second.flag')) {
                    \$registrar->addSetting(new \\phpMyFAQ\\Plugin\\PluginSetting('extra', '7', 'plugin.{$slug}.extra'));
                }
                PHP,
            hooks: ['install' => '$context->saveSetting(\'seen\', (string) $context->setting(\'threshold\'));'],
        );
    }

    private function unblockWrites(): void
    {
        $db = $this->configuration->getDb();
        foreach ($db->fetchAll($db->query("SELECT name FROM sqlite_master WHERE type = 'trigger'")) as $row) {
            $db->query('DROP TRIGGER ' . $row->name);
        }
    }

    public function testInstallWritesTheDefaultsOfRegisteredSettingsBeforeTheInstallHookRuns(): void
    {
        $name = $this->uniquePluginName();
        $slug = PluginManifest::slugOf($name);
        $this->writePluginWithSettings($name);

        $this->assertDone($this->manager()->install($name));

        $settings = new PluginSettings($this->configuration);
        $this->assertSame('5', $settings->get($slug, 'threshold'));
        $this->assertSame('5', $settings->get($slug, 'seen'), 'the install hook ran before the defaults were written');
    }

    public function testInstallStopsAtAFailingSettingBeforeTheHookAndCanBeRepeated(): void
    {
        $name = $this->uniquePluginName();
        $slug = PluginManifest::slugOf($name);
        $this->writePluginWithSettings($name);
        $this->blockWrites('faqconfig', 'INSERT', "WHEN NEW.config_name = 'plugin.{$slug}.threshold'");

        $outcome = $this->manager()->install($name);

        $this->assertRefused(LifecycleStep::Settings, $outcome, $name);
        $this->assertNull($this->repository->find($name));
        $this->assertNull(new PluginSettings($this->configuration)->get($slug, 'seen'), 'the hook did not run');

        $this->unblockWrites();

        $this->assertDone($this->manager()->install($name));
        $this->assertSame('5', new PluginSettings($this->configuration)->get($slug, 'seen'));
    }

    public function testAThrowingSettingWriteIsReportedAsAFailedSettingsStep(): void
    {
        $this->useThrowingDriver();
        $name = $this->uniquePluginName();
        $slug = PluginManifest::slugOf($name);
        $this->writePluginWithSettings($name);
        $this->blockWrites('faqconfig', 'INSERT', "WHEN NEW.config_name = 'plugin.{$slug}.threshold'");

        $this->assertRefused(LifecycleStep::Settings, $this->manager()->install($name));
        $this->assertNull($this->repository->find($name));
    }

    public function testAnUpdateKeepsTheValuesTheAdministratorSavedAndAddsNewDefaults(): void
    {
        $name = $this->uniquePluginName();
        $slug = PluginManifest::slugOf($name);
        $manifest = $this->writePluginWithSettings($name);
        $this->assertDone($this->manager()->install($name));
        $settings = new PluginSettings($this->configuration);
        $settings->save($slug, 'threshold', '');
        touch($manifest->directory . '/second.flag');
        $this->writeManifest($name, ['version' => '1.1.0']);

        $this->assertDone($this->manager()->update($name));

        $this->assertSame('', $settings->get($slug, 'threshold'));
        $this->assertSame('7', $settings->get($slug, 'extra'));
    }

    public function testAFailingSettingInAnUpdateDeactivatesAnActivePluginAndTheUpdateCanBeRepeated(): void
    {
        $name = $this->uniquePluginName();
        $slug = PluginManifest::slugOf($name);
        $manifest = $this->writePluginWithSettings($name);
        $this->assertDone($this->manager()->install($name));
        $this->assertDone($this->manager()->activate($name));
        touch($manifest->directory . '/second.flag');
        $this->writeManifest($name, ['version' => '1.1.0']);
        $this->blockWrites('faqconfig', 'INSERT', "WHEN NEW.config_name = 'plugin.{$slug}.extra'");

        $outcome = $this->manager()->update($name);

        $this->assertRefused(LifecycleStep::Settings, $outcome, 'deactivated');
        $this->assertSame(PluginState::Deactivated, $this->repository->find($name)?->state);
        $this->assertSame('1.0.0', $this->repository->find($name)?->version);

        $this->unblockWrites();

        $this->assertDone($this->manager()->update($name));
        $this->assertSame('7', new PluginSettings($this->configuration)->get($slug, 'extra'));
        $this->assertSame('1.1.0', $this->repository->find($name)?->version);
    }

    public function testUninstallRemovesRegisteredSettingsAndTheValuesAnAdministratorSaved(): void
    {
        $name = $this->uniquePluginName('Cleanup');
        $slug = PluginManifest::slugOf($name);
        $manifest = $this->writePlugin(
            $name,
            register: <<<PHP
                \$registrar->addSetting(new \\phpMyFAQ\\Plugin\\PluginSetting('threshold', '5', 'plugin.{$slug}.threshold'));
                \$registrar->addPermission(new \\phpMyFAQ\\Plugin\\PluginPermission('{$slug}', 'manage', 'Manage the test plugin'));
                \$registrar->addMigration(new CreateTable());
                PHP,
            files: ['CreateTable.php' => $this->migrationSource($name, 'CreateTable', '1.0.0', $this->table($name))],
        );
        $settings = new PluginSettings($this->configuration);

        $this->assertDone($this->manager()->install($name));
        $this->assertDone($this->manager()->activate($name));
        // What the settings page does, a key no version registers any more, and a neighbour.
        $this->assertTrue($settings->save($slug, 'threshold', '9'));
        $this->assertTrue($settings->save($slug, 'leftover', 'x'));
        $this->assertTrue($settings->save($slug . '-extra', 'threshold', '1'));

        // threshold, leftover and the "trace" the default hooks of the fixture write
        $this->assertSame(3, $this->storedSettings($name));
        $this->assertTrue($this->tableExists($this->table($name)));
        $this->assertGreaterThan(0, $this->rightId($name));

        $this->assertDone($this->manager()->uninstall($name));

        $this->assertSame(0, $this->storedSettings($name), 'settings of the plugin are left behind');
        $this->assertNull($settings->get($slug, 'threshold'));
        $this->assertSame('1', $settings->get($slug . '-extra', 'threshold'), 'a setting of another plugin was deleted');
        $this->assertFalse($this->tableExists($this->table($name)), 'the table of the plugin is left behind');
        $this->assertSame(0, $this->rightId($name), 'the right of the plugin is left behind');
        $this->assertFalse($this->tracker->isApplied($this->migrationKey($name, '1.0.0')));
        $this->assertNull($this->repository->find($name), 'the plugin row is left behind');
        $this->assertDirectoryDoesNotExist($manifest->directory);
    }
}
