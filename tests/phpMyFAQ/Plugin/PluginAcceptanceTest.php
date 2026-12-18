<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use phpMyFAQ\Container\ContainerRegistry;
use phpMyFAQ\Database;
use phpMyFAQ\Functional\ControllerWebTestCase;
use phpMyFAQ\Functional\HttpKernelBrowser;
use phpMyFAQ\Functional\PhpMyFaqTestKernel;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\User;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

/**
 * The acceptance criteria of issue #4915, exercised through the real path with plugins that live
 * outside the phpMyFAQ source tree: a copy of each fixture in the worker-private plugin root is
 * installed, activated, requested through the Kernel and uninstalled on a private database copy.
 * No class is singled out as covered.
 *
 * Each test runs in its own PHP process: the plugin loader refuses to load the same plugin from a
 * second directory in a process that already holds its classes.
 */
#[CoversNothing]
#[RunTestsInSeparateProcesses]
final class PluginAcceptanceTest extends ControllerWebTestCase
{
    private const string FIXTURE = 'AcceptanceFixture';
    private const string COMPANION = 'AcceptanceCompanion';
    private const string TABLE = 'faqplugin_acceptance_fixture_pings';
    private const string RIGHT = 'plugin.acceptance-fixture.ping';
    private const string SETTING = 'plugin.acceptance-fixture.greeting';
    private const string MIGRATION = 'plugin.acceptance-fixture.1.0.0';
    private const string PING = '/plugin/acceptance-fixture/ping';
    private const string COMPANION_PING = '/plugin/acceptance-companion/ping';
    private const string ASSET_PATH = 'assets/ping.css';

    protected function tearDown(): void
    {
        new Filesystem()->remove([self::copyOf(self::FIXTURE), self::copyOf(self::COMPANION)]);
        PluginLoader::reset();
        Translation::resetInstance();

        parent::tearDown();
    }

    public function testAPluginAddsEveryKindOfExtensionWithoutACoreChange(): void
    {
        $configuration = $this->getConfiguration('public');
        $lifecycle = $this->lifecycle($configuration, self::FIXTURE);

        // Nothing of the plugin exists before it is installed: the fixture lives outside phpmyfaq/src
        self::assertFileDoesNotExist(PMF_ROOT_DIR . '/src/phpMyFAQ/Plugin/AcceptanceFixturePlugin.php');
        self::assertFalse($this->tableExists($configuration));
        self::assertSame(0, $this->countRows($configuration, 'faqconfig', 'config_name', self::SETTING));
        self::assertSame(0, new BasicPermission($configuration)->getRightId(self::RIGHT));
        self::assertResponseStatusCodeSame(404, $this->requestPublic('GET', self::PING));
        self::assertResponseStatusCodeSame(404, $this->requestPublic('GET', '/' . $this->assetUrl()));

        self::assertDone($lifecycle->install(self::FIXTURE));
        self::assertDone($lifecycle->activate(self::FIXTURE));
        self::assertSame(PluginState::Active, new PluginRepository($configuration)->find(self::FIXTURE)?->state);

        // Table, usable: a row can be written and read back
        self::assertTrue($this->tableExists($configuration));
        self::assertNotFalse($configuration->getDb()->query('INSERT INTO ' . self::TABLE . ' (id) VALUES (7)'));
        self::assertSame(1, $this->countRows($configuration, self::TABLE, 'id', '7'));
        // Migration record
        self::assertContains(self::MIGRATION, new MigrationTracker($configuration)->getAppliedVersions());
        // Setting, with the default the plugin declared
        self::assertSame('pong', $this->storedSetting($configuration));
        // Permission
        self::assertSame(1, $this->countRows($configuration, 'faqright', 'name', self::RIGHT));
        self::assertGreaterThan(0, new BasicPermission($configuration)->getRightId(self::RIGHT));

        // Route and template: the page renders the plugin template with the setting value
        $this->startNextRequest($configuration, 'public');
        $page = $this->requestPublic('GET', self::PING);
        self::assertResponseStatusCodeSame(200, $page);
        self::assertStringContainsString('<p class="pmf-acceptance-fixture">pong</p>', (string) $page->getContent());

        // The page follows the stored setting
        self::assertTrue(new PluginSettings($configuration)->save('acceptance-fixture', 'greeting', 'hello'));
        $this->startNextRequest($configuration, 'public');
        $page = $this->requestPublic('GET', self::PING);
        self::assertStringContainsString('<p class="pmf-acceptance-fixture">hello</p>', (string) $page->getContent());

        // Asset: right content type, the exact bytes of the file
        $asset = $this->requestPublic('GET', '/' . $this->assetUrl());
        self::assertResponseStatusCodeSame(200, $asset);
        self::assertSame('text/css; charset=utf-8', $asset->headers->get('Content-Type'));
        self::assertSame(
            file_get_contents(PMF_TEST_DIR . '/fixtures/plugins/' . self::FIXTURE . '/' . self::ASSET_PATH),
            $asset->getContent(),
        );
    }

    public function testUninstallLeavesNothingBehind(): void
    {
        $configuration = $this->getConfiguration('public');
        $lifecycle = $this->lifecycle($configuration, self::FIXTURE);
        self::assertDone($lifecycle->install(self::FIXTURE));
        self::assertDone($lifecycle->activate(self::FIXTURE));

        // The right is granted to a user and to a group
        $permission = new MediumPermission($configuration);
        $rightId = $permission->getRightId(self::RIGHT);
        self::assertGreaterThan(0, $rightId);
        $user = new User($configuration);
        self::assertTrue($user->createUser('acceptance-holder', 'a-long-enough-password'));
        $userId = $user->getUserId();
        self::assertTrue($permission->grantUserRight($userId, $rightId));
        $groupId = $permission->addGroup(['name' => 'acceptance-group', 'description' => 'holds the right']);
        self::assertGreaterThan(0, $groupId);
        self::assertTrue($permission->grantGroupRight($groupId, $rightId), 'The right cannot be granted to a group.');
        self::assertSame(1, $this->countRows($configuration, 'faquser_right', 'right_id', (string) $rightId));
        self::assertSame(1, $this->countRows($configuration, 'faqgroup_right', 'right_id', (string) $rightId));

        // The page works while the plugin is installed
        $this->startNextRequest($configuration, 'public');
        self::assertResponseStatusCodeSame(200, $this->requestPublic('GET', self::PING));
        self::assertResponseStatusCodeSame(200, $this->requestPublic('GET', '/' . $this->assetUrl()));

        self::assertDone($lifecycle->uninstall(self::FIXTURE));

        self::assertFalse($this->tableExists($configuration), 'the table is still there');
        self::assertSame(
            0,
            $this->countRows($configuration, 'faqconfig', 'config_name', self::SETTING),
            'the setting is still there',
        );
        self::assertSame(
            0,
            $this->countLike($configuration, 'faqconfig', 'config_name', 'plugin.acceptance-fixture.%'),
            'a configuration key of the plugin is still there',
        );
        self::assertSame(0, $permission->getRightId(self::RIGHT), 'the right is still there');
        self::assertSame(0, $this->countRows($configuration, 'faqright', 'name', self::RIGHT));
        self::assertSame(
            0,
            $this->countRows($configuration, 'faquser_right', 'right_id', (string) $rightId),
            'a user still holds the right',
        );
        self::assertSame(
            0,
            $this->countRows($configuration, 'faqgroup_right', 'right_id', (string) $rightId),
            'a group still holds the right',
        );
        self::assertNotContains(self::MIGRATION, new MigrationTracker($configuration)->getAppliedVersions());
        self::assertSame(
            0,
            $this->countLike($configuration, 'faqmigrations', 'version', 'plugin.acceptance-fixture.%'),
            'a migration record is still there',
        );
        self::assertNull(new PluginRepository($configuration)->find(self::FIXTURE), 'the registry row is still there');
        self::assertDirectoryDoesNotExist(self::copyOf(self::FIXTURE));

        // A request of a fresh kernel finds neither the route nor the asset
        $this->startNextRequest($configuration, 'public');
        self::assertResponseStatusCodeSame(404, $this->requestPublic('GET', self::PING));
        self::assertResponseStatusCodeSame(404, $this->requestPublic('GET', '/' . $this->assetUrl()));
    }

    public function testAnIncompatiblePluginIsDeactivatedByTheUpdateCheck(): void
    {
        $configuration = $this->getConfiguration('public');
        // The fixture supports ">=4.3 <5.0", the companion ">=4.3"
        $lifecycle = $this->lifecycle($configuration, self::FIXTURE, self::COMPANION);
        foreach ([self::FIXTURE, self::COMPANION] as $plugin) {
            self::assertDone($lifecycle->install($plugin));
            self::assertDone($lifecycle->activate($plugin));
        }
        $repository = new PluginRepository($configuration);
        $check = PluginCompatibilityCheck::forConfiguration($configuration, PMF_CONTENT_DIR . '/plugins');

        // The running version keeps both active and both routes answer
        self::assertSame([], $check->deactivateIncompatible(System::getVersion()));
        $this->startNextRequest($configuration, 'public');
        self::assertResponseStatusCodeSame(200, $this->requestPublic('GET', self::PING));
        self::assertResponseStatusCodeSame(200, $this->requestPublic('GET', self::COMPANION_PING));
        self::assertEqualsCanonicalizing(
            [self::FIXTURE, self::COMPANION],
            array_keys($configuration->getPluginManager()->registrations()),
        );

        // phpMyFAQ 5.0.0 is outside the range of the fixture only
        self::assertSame([self::FIXTURE], $check->deactivateIncompatible('5.0.0'));

        $incompatible = $repository->find(self::FIXTURE);
        self::assertSame(PluginState::Deactivated, $incompatible?->state);
        self::assertSame(
            'Requires phpMyFAQ >=4.3 <5.0; this installation runs 5.0.0.',
            $incompatible?->deactivationReason,
        );
        $compatible = $repository->find(self::COMPANION);
        self::assertSame(PluginState::Active, $compatible?->state);
        self::assertSame('', $compatible?->deactivationReason);

        // The next request does not load the deactivated plugin; the compatible one keeps working
        $this->startNextRequest($configuration, 'public');
        self::assertSame([self::COMPANION], array_keys($configuration->getPluginManager()->registrations()));
        self::assertResponseStatusCodeSame(404, $this->requestPublic('GET', self::PING));
        self::assertResponseStatusCodeSame(404, $this->requestPublic('GET', '/' . $this->assetUrl()));
        $response = $this->requestPublic('GET', self::COMPANION_PING);
        self::assertResponseStatusCodeSame(200, $response);
        self::assertSame('companion', $response->getContent());

        // The check removes nothing: the data waits for a compatible version of the plugin
        self::assertTrue($this->tableExists($configuration));
        self::assertSame(1, $this->countRows($configuration, 'faqright', 'name', self::RIGHT));
    }

    /**
     * An edit or a formatter run of a fixture file breaks its committed hash, and the integrity
     * check then refuses the plugin: the tests would fail with a misleading message.
     */
    public function testTheFixturesAreSealed(): void
    {
        foreach ([self::FIXTURE, self::COMPANION] as $plugin) {
            $directory = PMF_TEST_DIR . '/fixtures/plugins/' . $plugin;
            $committed = PluginManifest::fromFile($directory . '/' . PluginManifest::FILE_NAME)->files;
            $actual = PluginFileHashes::compute($directory);

            $stale = array_keys(array_diff_assoc($actual, $committed) + array_diff_assoc($committed, $actual));
            self::assertSame(
                [],
                $stale,
                sprintf(
                    'Fixture plugin %s: the hash of %s in plugin.json is stale. Re-hash with: php bin/console phpmyfaq:plugin:hash %s',
                    $plugin,
                    implode(', ', $stale),
                    'tests/fixtures/plugins/' . $plugin,
                ),
            );
        }
    }

    /**
     * Copies the fixtures into the worker-private plugin root, as a user unpacks a plugin, and
     * returns the real lifecycle manager (real integrity check) for that root.
     */
    private function lifecycle(Configuration $configuration, string ...$plugins): PluginLifecycleManager
    {
        $filesystem = new Filesystem();
        foreach ($plugins as $plugin) {
            $filesystem->remove(self::copyOf($plugin));
            $filesystem->mirror(PMF_TEST_DIR . '/fixtures/plugins/' . $plugin, self::copyOf($plugin));
        }

        return PluginLifecycleManager::forConfiguration(
            $configuration,
            new PluginIntegrity(),
            PMF_CONTENT_DIR . '/plugins',
        );
    }

    private static function copyOf(string $plugin): string
    {
        return PMF_CONTENT_DIR . '/plugins/' . $plugin;
    }

    private function assetUrl(): string
    {
        return PluginAssetPath::of(PluginManifest::slugOf(self::FIXTURE), self::ASSET_PATH);
    }

    /**
     * Each request of phpMyFAQ runs with a new container, a new plugin manager and a new domain
     * event dispatcher: build the Kernel again on the same private database, so that it collects
     * the routes of the plugins that are active now.
     */
    private function startNextRequest(Configuration $configuration, string $context): void
    {
        // A manager loads the active plugins once: the one of the last request is stale
        $configuration->setPluginManager();
        ContainerRegistry::reset();
        static::$kernel = new PhpMyFaqTestKernel($context);
        static::$kernel->boot();
        static::$client = new HttpKernelBrowser(static::$kernel);

        // The Kernel loaded the plugins while it booted; the request loads them again, as one does
        $configuration->setPluginManager();
        $config = new ReflectionProperty(Configuration::class, 'config');
        $values = $config->getValue($configuration);
        self::assertIsArray($values);
        unset($values['core.domainEventDispatcher']);
        $config->setValue($configuration, $values);
    }

    private static function assertDone(LifecycleOutcome $outcome): void
    {
        self::assertTrue($outcome->succeeded(), (string) $outcome->refusal()?->detail);
    }

    private function tableExists(Configuration $configuration): bool
    {
        $db = $configuration->getDb();
        $result = $db->query(sprintf(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '%s'",
            $db->escape(Database::getTablePrefix() . self::TABLE),
        ));

        return is_object($db->fetchObject($result));
    }

    private function storedSetting(Configuration $configuration): ?string
    {
        $db = $configuration->getDb();
        $result = $db->query(sprintf(
            "SELECT config_value FROM %sfaqconfig WHERE config_name = '%s'",
            Database::getTablePrefix(),
            $db->escape(self::SETTING),
        ));
        $row = $db->fetchObject($result);

        return is_object($row) ? (string) $row->config_value : null;
    }

    private function countRows(Configuration $configuration, string $table, string $column, string $value): int
    {
        return $this->countWhere($configuration, $table, sprintf("%s = '%s'", $column, $configuration->getDb()->escape($value)));
    }

    private function countLike(Configuration $configuration, string $table, string $column, string $pattern): int
    {
        return $this->countWhere($configuration, $table, sprintf("%s LIKE '%s'", $column, $configuration->getDb()->escape($pattern)));
    }

    private function countWhere(Configuration $configuration, string $table, string $condition): int
    {
        $db = $configuration->getDb();
        $result = $db->query(sprintf(
            'SELECT COUNT(*) AS amount FROM %s%s WHERE %s',
            Database::getTablePrefix(),
            $table,
            $condition,
        ));
        self::assertNotFalse($result, 'The count query failed.');
        $row = $db->fetchObject($result);

        return is_object($row) ? (int) $row->amount : -1;
    }
}
