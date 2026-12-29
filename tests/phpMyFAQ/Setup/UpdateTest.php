<?php

namespace phpMyFAQ\Setup;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use phpMyFAQ\Setup\Migration\MigrationRegistry;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\Setup\Migration\Versions\Migration420Beta3;
use phpMyFAQ\System;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionClass;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

#[AllowMockObjectsWithoutExpectations]
class UpdateTest extends TestCase
{
    private Sqlite3 $dbHandle;
    private Update $update;
    private string $databasePath;
    private ?Configuration $previousConfiguration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $configurationReflection = new ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $this->previousConfiguration = $configurationProperty->getValue();

        $databasePath = tempnam(sys_get_temp_dir(), 'pmf-setup-update-');
        self::assertNotFalse($databasePath);
        self::assertTrue(copy(PMF_TEST_DIR . '/test.db', $databasePath));
        $this->databasePath = $databasePath;

        $this->dbHandle = new Sqlite3();
        $this->dbHandle->connect($this->databasePath, '', '');
        $this->initializeDatabaseStatics($this->dbHandle);
        $configuration = new Configuration($this->dbHandle);
        // The constructor only registers the very first instance of the process as the
        // singleton; install this one explicitly so the migrations run against this copy.
        $configurationProperty->setValue(null, $configuration);
        $configuration->set('main.currentVersion', '4.0.0');
        $configuration->getAll();

        $this->update = new Update(new System(), $configuration);
    }

    protected function tearDown(): void
    {
        $configurationReflection = new ReflectionClass(Configuration::class);
        $configurationProperty = $configurationReflection->getProperty('configuration');
        $configurationProperty->setValue(null, $this->previousConfiguration);

        if (isset($this->dbHandle)) {
            $this->dbHandle->close();
        }

        if (isset($this->databasePath) && is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();
    }

    /**
     * @throws Exception
     * @throws RandomException
     */
    public function testCreateConfigBackup(): void
    {
        $this->update->version = '4.0.0';
        $configPath = PMF_TEST_DIR . '/content/core/config';

        // Clean up any existing backup files before test
        $existingFiles = glob($configPath . '/phpmyfaq-config-backup.*.zip');
        foreach ($existingFiles as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }

        $pathToBackup = $this->update->createConfigBackup($configPath);

        // The archive contains the database credentials, so the caller must not get a
        // URL that could be handed out as a download link
        $this->assertSame($configPath, dirname($pathToBackup), 'Backup path should be a file system path');
        $this->assertStringStartsNotWith('http', $pathToBackup);

        // Find a backup file with a pattern: phpmyfaq-config-backup.YYYY-MM-DD.XXXXXXXX.zip
        $pattern = PMF_TEST_DIR . '/content/core/config/phpmyfaq-config-backup.' . date(format: 'Y-m-d') . '.*.zip';
        $files = glob($pattern);

        $this->assertNotEmpty($files, 'Backup file should exist with random hash');
        $this->assertCount(1, $files, 'Exactly one backup file should exist');

        // Verify filename format: date.hash.zip where hash is 8 hex characters
        $filename = basename($files[0]);
        $this->assertMatchesRegularExpression(
            '/^phpmyfaq-config-backup\.\d{4}-\d{2}-\d{2}\.[0-9a-f]{8}\.zip$/',
            $filename,
            'Backup filename should contain 8-character hexadecimal hash',
        );

        // Cleanup
        unlink($files[0]);
    }

    public function testIsConfigTableNotAvailable(): void
    {
        $this->update->version = '5.0.0';
        $this->assertFalse($this->update->isConfigTableNotAvailable($this->dbHandle));
    }

    /**
     * @throws Exception
     */
    public function testApplyUpdates(): void
    {
        $this->update->version = '5.0.0';
        $this->update->dryRun = true; // Use dry-run to avoid writing to read-only test database
        $result = $this->update->applyUpdates();

        $this->assertTrue($result);
    }

    public function testApplyUpdatesReRunsAmendedMigration(): void
    {
        // Simulate an installation that executed 4.2.0-alpha.2 before the migration
        // was amended: the recorded checksum no longer matches the registered one.
        // Uses the temporary database copy explicitly — the Configuration singleton
        // still points at the shared bootstrap database.
        $configuration = new Configuration($this->dbHandle);
        $tracker = new MigrationTracker($configuration);
        $tracker->ensureTableExists();
        $tracker->recordMigration('4.2.0-alpha.2', 1, 'outdated', 'pre-amendment state');

        $update = new Update(new System(), $configuration);
        $update->version = '4.2.0-alpha.2';
        $update->dryRun = true;
        $update->applyUpdates();

        $queries = array_filter($update->dryRunQueries, static fn(string $query): bool => str_contains(
            $query,
            'faqquestion_history',
        ));

        $this->assertNotEmpty($queries, 'Amended migration must be re-run for installations that already applied it');
    }

    /**
     * @param array<string, string> $ranges plugin name => supported phpMyFAQ versions
     */
    private function writePluginDirectory(array $ranges): string
    {
        $pluginDirectory = sys_get_temp_dir() . '/pmf-update-plugins-' . bin2hex(random_bytes(6));
        foreach ($ranges as $name => $range) {
            mkdir($pluginDirectory . '/' . $name, 0o777, true);
            file_put_contents($pluginDirectory . '/' . $name . '/plugin.json', json_encode([
                'name' => $name,
                'version' => '1.0.0',
                'phpmyfaq' => $range,
                'entry' => 'phpMyFAQ\\Plugin\\' . $name . '\\' . $name . 'Plugin',
            ], JSON_THROW_ON_ERROR));
        }

        return $pluginDirectory;
    }

    public function testApplyUpdatesDeactivatesActivePluginsThatDoNotSupportTheInstalledCode(): void
    {
        $pluginDirectory = $this->writePluginDirectory(['Outdated' => '<4.0', 'Current' => '>=4.0']);

        $configuration = new Configuration($this->dbHandle);
        $configuration->set('main.currentVersion', '4.2.0-RC.1');
        $repository = new PluginRepository($configuration);
        foreach (['Outdated', 'Current'] as $name) {
            $this->assertTrue($repository->add($name, '1.0.0', str_repeat('a', 64)));
            $repository->changeState($name, PluginState::Active);
        }

        // Records what the plugin looks like at the moment the new version number is stored
        $this->dbHandle->query('CREATE TABLE pmf_probe (state TEXT)');
        $this->dbHandle->query(
            "CREATE TRIGGER pmf_probe_version AFTER UPDATE ON faqconfig WHEN new.config_name = 'main.currentVersion' "
            . "BEGIN INSERT INTO pmf_probe SELECT state FROM faqplugins WHERE name = 'Outdated'; END",
        );

        $update = new Update(new System(), $configuration);
        $update->version = '4.2.0-RC.1';
        $update->pluginDirectory = $pluginDirectory;

        try {
            $this->assertSame([], $update->getDeactivatedPlugins());
            $this->assertTrue($update->applyUpdates());
        } finally {
            new Filesystem()->remove($pluginDirectory);
        }

        $this->assertSame(['Outdated'], $update->getDeactivatedPlugins());
        $this->assertSame(PluginState::Deactivated, $repository->find('Outdated')?->state);
        $this->assertStringContainsString('<4.0', (string) $repository->find('Outdated')?->deactivationReason);
        $this->assertSame(PluginState::Active, $repository->find('Current')?->state);

        $result = $this->dbHandle->query('SELECT state FROM pmf_probe');
        $states = [];
        while ($row = $this->dbHandle->fetchObject($result)) {
            $states[] = $row->state;
        }
        $this->assertNotSame([], $states);
        $this->assertSame([PluginState::Deactivated->value], array_values(array_unique($states)));
    }

    public function testApplyUpdatesAlsoReportsAPluginThatTheFirstRequestOfTheNewCodeDeactivated(): void
    {
        $pluginDirectory = $this->writePluginDirectory(['Outdated' => '<4.0']);

        $configuration = new Configuration($this->dbHandle);
        $repository = new PluginRepository($configuration);
        $this->assertTrue($repository->add('Outdated', '1.0.0', str_repeat('a', 64)));
        // What the check of the plugin manager stores when a request loads the plugins before the update ran
        $repository->changeState(
            'Outdated',
            PluginState::Deactivated,
            sprintf('Requires phpMyFAQ <4.0; this installation runs %s.', System::getVersion()),
        );

        $update = new Update(new System(), $configuration);
        $update->version = '4.2.0-RC.1';
        $update->pluginDirectory = $pluginDirectory;

        try {
            $this->assertTrue($update->applyUpdates());
        } finally {
            new Filesystem()->remove($pluginDirectory);
        }

        $this->assertSame(['Outdated'], $update->getDeactivatedPlugins());
    }

    public function testApplyUpdatesSucceedsWhenAPluginDirectoryIsUnreadable(): void
    {
        $configuration = new Configuration($this->dbHandle);
        $repository = new PluginRepository($configuration);
        $this->assertTrue($repository->add('Away', '1.0.0', str_repeat('a', 64)));
        $repository->changeState('Away', PluginState::Active);

        $update = new Update(new System(), $configuration);
        $update->version = '4.2.0-RC.1';
        $update->pluginDirectory = sys_get_temp_dir() . '/pmf-update-plugins-missing';

        $this->assertTrue($update->applyUpdates());
        $this->assertSame([], $update->getDeactivatedPlugins());
        $this->assertSame(PluginState::Active, $repository->find('Away')?->state);
    }

    public function testApplyUpdatesWithoutPluginsLeavesThePluginDirectoryAlone(): void
    {
        $this->update->version = '4.2.0-RC.1';
        $this->update->pluginDirectory = sys_get_temp_dir() . '/pmf-update-plugins-none';

        $this->assertTrue($this->update->applyUpdates());
        $this->assertSame([], $this->update->getDeactivatedPlugins());
        $this->assertDirectoryDoesNotExist($this->update->pluginDirectory);
    }

    public function testADryRunDeactivatesNoPlugin(): void
    {
        $this->update->version = '4.2.0-RC.1';
        $this->update->dryRun = true;
        $this->update->pluginDirectory = sys_get_temp_dir() . '/pmf-update-plugins-none';

        $this->assertTrue($this->update->applyUpdates());
        $this->assertSame([], $this->update->getDeactivatedPlugins());
    }

    public function testApplyUpdatesAddsColumnsTheSchemaDefinesButNoMigrationWillRun(): void
    {
        // Simulate an installation that moved on to 4.2.0-RC.1 before Migration420Beta
        // existed: the version comparison never selects that migration again, so the
        // column it adds has to come from the schema convergence step.
        $this->dbHandle->query('ALTER TABLE faquser DROP COLUMN remember_me_expires');

        $configuration = new Configuration($this->dbHandle);
        $configuration->set('main.currentVersion', '4.2.0-RC.1');

        $update = new Update(new System(), $configuration);
        $update->version = '4.2.0-RC.1';
        $this->assertTrue($update->applyUpdates());

        $result = $this->dbHandle->query(
            "SELECT name FROM pragma_table_info('faquser') WHERE name = 'remember_me_expires'",
        );
        $this->assertSame(1, $this->dbHandle->numRows($result), 'Missing column must be added by the update');
    }

    public function testApplyUpdatesRunsTheMigrationOfTheInstalledVersionThatWasNeverRecorded(): void
    {
        // Simulate an installation made at 4.3.0-dev before its migration dropped the session
        // tracking: the installer records no migration, so neither the version comparison nor
        // the checksum comparison selects 4.3.0-dev, and the sessions would stay unconverted.
        $this->dbHandle->query('CREATE TABLE faqsessions (sid INTEGER PRIMARY KEY, user_id INTEGER, ip VARCHAR(64), time INTEGER)');
        $this->dbHandle->query("INSERT INTO faqsessions (sid, user_id, ip, time) VALUES (1, 0, '192.168.0.0', 1728000000)");
        $this->dbHandle->query('DELETE FROM faqvisitsdaily');

        $configuration = new Configuration($this->dbHandle);
        $configuration->set('main.currentVersion', '4.3.0-dev');

        $update = new Update(new System(), $configuration);
        $update->version = '4.3.0-dev';
        $this->assertTrue($update->applyUpdates());

        $sessionTable = $this->dbHandle->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'faqsessions'");
        $this->assertSame(0, $this->dbHandle->numRows($sessionTable), 'The session table must be dropped');

        $visits = $this->dbHandle->fetchObject($this->dbHandle->query('SELECT SUM(visits) AS total FROM faqvisitsdaily'));
        $this->assertSame(1, (int) $visits->total, 'The recorded session must survive as a visit');
    }

    public function testApplyUpdatesReRunsMigrationRecordedWithoutChecksum(): void
    {
        // Simulate an installation that executed 4.2.0-alpha.2 before checksums were
        // recorded at all: the tracker row exists with a NULL checksum. Such an
        // installation can never match the registered checksum, so it must be treated
        // as amended — skipping it silently misses every later amendment.
        $configuration = new Configuration($this->dbHandle);
        $tracker = new MigrationTracker($configuration);
        $tracker->ensureTableExists();
        $tracker->recordMigration('4.2.0-alpha.2', 1, null, 'pre-checksum state');

        $update = new Update(new System(), $configuration);
        $update->version = '4.2.0-alpha.2';
        $update->dryRun = true;
        $update->applyUpdates();

        $queries = array_filter($update->dryRunQueries, static fn(string $query): bool => str_contains(
            $query,
            'faqquestion_history',
        ));

        $this->assertNotEmpty(
            $queries,
            'A migration recorded without a checksum must be re-run so pre-checksum installations pick up amendments',
        );
    }

    public function testApplyUpdatesCreatesMissingTables(): void
    {
        // Simulate a fresh installation made at 4.2.0-alpha.2 before the migration was
        // amended: current version matches the code, no migration tracker rows exist,
        // and the faqquestion_history table is missing. Neither version-based nor
        // checksum-based selection can see this state — the schema convergence must.
        $this->dbHandle->query('DROP TABLE IF EXISTS faqquestion_history');
        $this->dbHandle->query('DROP TABLE IF EXISTS faqmigrations');

        $configuration = new Configuration($this->dbHandle);
        $configuration->set('main.currentVersion', '4.2.0-alpha.2');

        $update = new Update(new System(), $configuration);
        $update->version = '4.2.0-alpha.2';
        $this->assertTrue($update->applyUpdates());

        $result = $this->dbHandle->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='faqquestion_history'",
        );
        $this->assertSame(1, $this->dbHandle->numRows($result), 'Missing table must be created by the update');
    }

    public function testApplyUpdatesSkipsAppliedMigrationWithUnchangedChecksum(): void
    {
        $configuration = new Configuration($this->dbHandle);
        $migration = new Migration420Beta3($configuration);
        $tracker = new MigrationTracker($configuration);
        $tracker->ensureTableExists();
        $tracker->recordMigration('4.2.0-beta.3', 1, $migration->getChecksum(), $migration->getDescription());

        $update = new Update(new System(), $configuration);
        $update->version = '4.2.0-beta.3';
        $update->dryRun = true;
        $update->applyUpdates();

        $this->assertNotContains('4.2.0-beta.3', array_map(
            static fn($result): string => $result->getVersion(),
            $update->migrationResults,
        ));
    }

    public function testApplyUpdatesWithDryRunForAlpha3(): void
    {
        $this->update->version = '5.0.0-alpha.2';
        $this->update->dryRun = true;
        $this->update->applyUpdates();

        $result = $this->update->dryRunQueries;

        $this->assertIsArray($result);
    }

    public function testRewriteBaseUpdateIsAllowedDuringInstallation(): void
    {
        $databaseConfig = PMF_CONFIG_DIR . '/database.php';
        $backup = $databaseConfig . '.rewrite-test.bak';
        $hidden = false;
        if (is_file($databaseConfig)) {
            rename($databaseConfig, $backup);
            $hidden = true;
        }

        try {
            $this->assertTrue($this->update->isRewriteBaseUpdateAllowed());
        } finally {
            if ($hidden) {
                rename($backup, $databaseConfig);
            }
        }
    }

    public function testRewriteBaseUpdateIsRefusedForAnonymousRequestsAfterInstallation(): void
    {
        $databaseConfig = PMF_CONFIG_DIR . '/database.php';
        $created = false;
        if (!is_file($databaseConfig)) {
            file_put_contents($databaseConfig, "<?php\n");
            $created = true;
        }

        try {
            $this->assertFalse($this->update->isRewriteBaseUpdateAllowed());
        } finally {
            if ($created) {
                unlink($databaseConfig);
            }
        }
    }

    public function testCheckInitialRewriteBasePathDoesNotTouchHtaccessForAnonymousRequests(): void
    {
        $databaseConfig = PMF_CONFIG_DIR . '/database.php';
        $created = false;
        if (!is_file($databaseConfig)) {
            file_put_contents($databaseConfig, "<?php\n");
            $created = true;
        }

        $htaccess = PMF_ROOT_DIR . '/.htaccess';
        $before = file_get_contents($htaccess);
        $backupsBefore = glob($htaccess . '.backup-*') ?: [];

        try {
            $request = Request::create('/some/other/base/update');
            $this->assertTrue($this->update->checkInitialRewriteBasePath($request));
            $this->assertStringEqualsFile($htaccess, (string) $before);
            $this->assertSame($backupsBefore, glob($htaccess . '.backup-*') ?: []);
        } finally {
            if ($created) {
                unlink($databaseConfig);
            }
        }
    }

    public function testDryRunResultsListThePendingMigrationsWithoutApplyingThem(): void
    {
        $this->update->version = '4.0.0';
        $this->update->dryRun = true;

        $report = $this->update->getDryRunResults();

        $this->assertArrayHasKey('migrations', $report);
        $this->assertArrayHasKey('summary', $report);
        $this->assertNotEmpty($report['migrations']);
        $this->assertGreaterThan(0, $report['summary']['migrationCount']);

        $formatted = $this->update->getFormattedDryRunReport();
        $this->assertStringContainsString((string) array_key_first($report['migrations']), $formatted);

        $reloaded = new Configuration($this->dbHandle);
        $this->assertSame('4.0.0', $reloaded->get('main.currentVersion'));
    }

    public function testExecuteQueriesReportsTheFailingStatement(): void
    {
        new \ReflectionProperty(Update::class, 'queries')->setValue($this->update, [
            'UPDATE faqconfig SET config_value = config_value WHERE config_name = \'main.language\'',
            'UPDATE no_such_table SET x = 1',
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('(Query: UPDATE no_such_table SET x = 1)');

        new \ReflectionMethod(Update::class, 'executeQueries')->invoke($this->update);
    }

    public function testExecuteQueriesOnlyCollectsTheStatementsInDryRunMode(): void
    {
        $this->update->dryRun = true;
        new \ReflectionProperty(Update::class, 'queries')->setValue($this->update, ['UPDATE no_such_table SET x = 1']);

        new \ReflectionMethod(Update::class, 'executeQueries')->invoke($this->update);

        $this->assertSame(['UPDATE no_such_table SET x = 1'], $this->update->dryRunQueries);
    }

    /**
     * @return array<int, string>
     */
    private function queuedQueries(): array
    {
        /** @var array<int, string> $queries */
        $queries = new \ReflectionProperty(Update::class, 'queries')->getValue($this->update);

        return $queries;
    }

    /**
     * OPTIMIZE TABLE rebuilds every InnoDB table and VACUUM ANALYZE scans the whole
     * database. On large installations that outlasts the web server timeout, the
     * browser reports a network error and the update never finishes, so the update
     * must not offer or queue any table optimisation.
     */
    public function testUpdateDoesNotOptimizeTables(): void
    {
        $this->assertFalse(method_exists(Update::class, 'optimizeTables'));
    }

    public function testInsertFormInputsReplacesTheDefaultFormDefinitions(): void
    {
        new \ReflectionMethod(Update::class, 'insertFormInputs')->invoke($this->update);

        $queries = $this->queuedQueries();
        $this->assertSame('DELETE FROM faqforms', $queries[0]);
        $inserts = array_filter($queries, static fn(string $query): bool => str_starts_with($query, 'INSERT INTO faqforms'));
        $this->assertCount(count(new \phpMyFAQ\Setup\Installation\DefaultDataSeeder()->getFormInputs()), $inserts);
    }

    public function testMigrateAdminLogHashesChainsEntriesThatHaveNoHashYet(): void
    {
        $this->dbHandle->query('DELETE FROM faqadminlog');
        $this->dbHandle->query("INSERT INTO faqadminlog (id, time, usr, ip, text) VALUES (1, 1700000000, 1, '127.0.0.1', 'first')");
        $this->dbHandle->query("INSERT INTO faqadminlog (id, time, usr, ip, text) VALUES (2, 1700000001, 1, '127.0.0.1', 'second')");
        $this->dbHandle->query("INSERT INTO faqadminlog (id, time, usr, ip, text) VALUES (3, 1700000002, 1, '127.0.0.1', 'third')");

        $this->update->version = '4.1.9';
        new \ReflectionMethod(Update::class, 'migrateAdminLogHashes')->invoke($this->update);

        $entries = array_values(new \phpMyFAQ\Administration\AdminLogRepository(new Configuration($this->dbHandle))->getAll());
        $this->assertCount(3, $entries);
        $this->assertNull($entries[0]->getPreviousHash());
        $this->assertNotNull($entries[0]->getHash());
        $this->assertSame($entries[0]->getHash(), $entries[1]->getPreviousHash());
        $this->assertSame($entries[1]->getHash(), $entries[2]->getPreviousHash());
        foreach ($entries as $entry) {
            $this->assertTrue($entry->verifyIntegrity());
        }
    }

    public function testMigrateAdminLogHashesLeavesInstallationsFrom420Alone(): void
    {
        $this->dbHandle->query('DELETE FROM faqadminlog');
        $this->dbHandle->query("INSERT INTO faqadminlog (id, time, usr, ip, text) VALUES (1, 1700000000, 1, '127.0.0.1', 'first')");

        $this->update->version = '4.2.0-alpha';
        new \ReflectionMethod(Update::class, 'migrateAdminLogHashes')->invoke($this->update);

        $entries = array_values(new \phpMyFAQ\Administration\AdminLogRepository(new Configuration($this->dbHandle))->getAll());
        $this->assertNull($entries[0]->getHash());
    }

    /**
     * @return list<string>
     */
    private function dryRunVersions(Configuration $configuration, string $installedVersion): array
    {
        $update = new Update(new System(), $configuration);
        $update->version = $installedVersion;
        $update->dryRun = true;
        $this->assertTrue($update->applyUpdates());

        return array_map(static fn($result): string => $result->getVersion(), $update->migrationResults);
    }

    public function testPlainUpgradeFromAnOlderReleaseSelectsMigrationsByVersionOnly(): void
    {
        $this->dbHandle->query('DROP TABLE IF EXISTS faqmigrations');
        $configuration = new Configuration($this->dbHandle);
        $registry = new MigrationRegistry($configuration);

        $this->assertSame(
            array_keys($registry->getPendingMigrations('4.1.2')),
            $this->dryRunVersions($configuration, '4.1.2'),
        );

        // 4.1.11 applied the back-ported steps with its own updater: nothing below 4.2 runs
        $fromLatest41 = $this->dryRunVersions($configuration, '4.1.11');
        $this->assertSame(array_keys($registry->getPendingMigrations('4.1.11')), $fromLatest41);
        $this->assertSame('4.2.0-alpha', $fromLatest41[0]);

        // An empty tracking table is the same state: no tracked update has run yet
        new MigrationTracker($configuration)->ensureTableExists();
        $this->assertSame($fromLatest41, $this->dryRunVersions($configuration, '4.1.11'));
    }

    /**
     * 4.1.3, 4.1.8, 4.1.9 and 4.1.11 entered the registry after 4.2.0-alpha.2 was released. An
     * installation that went from 4.1.2 to that pre-release is past their versions and has
     * never executed them.
     */
    public function testPreReleaseInstallationGetsTheBackPortedMigrationsItMissed(): void
    {
        $this->dbHandle->query('DROP TABLE IF EXISTS faqmigrations');
        $configuration = new Configuration($this->dbHandle);
        $registry = new MigrationRegistry($configuration);
        $tracker = new MigrationTracker($configuration);
        $tracker->ensureTableExists();
        foreach (['4.2.0-alpha', '4.2.0-alpha.2'] as $version) {
            $migration = $registry->getMigration($version);
            $this->assertInstanceOf(MigrationInterface::class, $migration);
            $tracker->recordMigration($version, 1, $migration->getChecksum(), $migration->getDescription());
        }

        $versions = $this->dryRunVersions($configuration, '4.2.0-alpha.2');

        $this->assertSame(
            ['4.1.3', '4.1.8', '4.1.9', '4.1.11', ...array_keys($registry->getPendingMigrations('4.2.0-alpha.2'))],
            $versions,
        );

        // A back-port the installation did execute is not selected again
        $migration = $registry->getMigration('4.1.8');
        $tracker->recordMigration('4.1.8', 1, $migration->getChecksum(), $migration->getDescription());
        $this->assertNotContains('4.1.8', $this->dryRunVersions($configuration, '4.2.0-alpha.2'));
    }

    public function testFullyMigratedInstallationRunsNothing(): void
    {
        // Start from a pre-release installation that misses the back-ports and update it for real
        $this->dbHandle->query('DROP TABLE IF EXISTS faqmigrations');
        $configuration = new Configuration($this->dbHandle);
        $configuration->set('main.currentVersion', '4.2.0-alpha.2');
        $registry = new MigrationRegistry($configuration);
        $tracker = new MigrationTracker($configuration);
        $tracker->ensureTableExists();
        foreach (['4.2.0-alpha', '4.2.0-alpha.2'] as $version) {
            $migration = $registry->getMigration($version);
            $this->assertInstanceOf(MigrationInterface::class, $migration);
            $tracker->recordMigration($version, 1, $migration->getChecksum(), $migration->getDescription());
        }

        $update = new Update(new System(), $configuration);
        $update->version = '4.2.0-alpha.2';
        $this->assertTrue($update->applyUpdates());

        $applied = $tracker->getAppliedVersions();
        foreach (['4.1.3', '4.1.8', '4.1.9', '4.1.11', '4.2.0-RC.3', '4.2.0-RC.4', '4.3.0-dev'] as $version) {
            $this->assertContains($version, $applied);
        }

        $reloaded = new Configuration($this->dbHandle);
        $storedVersion = (string) $reloaded->get('main.currentVersion');
        $this->assertSame(System::getVersion(), $storedVersion);
        $this->assertSame(System::getApiVersion(), (string) $reloaded->get('main.currentApiVersion'));

        $this->assertSame([], $this->dryRunVersions($reloaded, $storedVersion));
    }

    /**
     * An installation that comes from 4.1.11 has no tracking record: its first update selects by
     * version only. From then on the tracker lists the 4.2 migrations but not the back-ports,
     * which the 4.1 updater applied without recording them. The next update therefore selects
     * them once; they find nothing to do, are recorded, and are never selected again.
     */
    public function testBackPortsRunOnceAsNoOpsAfterAnUpgradeFromTheLatest41Release(): void
    {
        $this->dbHandle->query('DROP TABLE IF EXISTS faqmigrations');
        $configuration = new Configuration($this->dbHandle);
        $configuration->set('main.currentVersion', '4.1.11');

        $update = new Update(new System(), $configuration);
        $update->version = '4.1.11';
        $this->assertTrue($update->applyUpdates());

        $tracker = new MigrationTracker($configuration);
        $this->assertNotContains('4.1.11', $tracker->getAppliedVersions());

        $reloaded = new Configuration($this->dbHandle);
        $storedVersion = (string) $reloaded->get('main.currentVersion');
        $this->assertSame(['4.1.3', '4.1.8', '4.1.9', '4.1.11'], $this->dryRunVersions($reloaded, $storedVersion));

        $apiClientToken = (string) $reloaded->get('api.apiClientToken');
        $secondUpdate = new Update(new System(), $reloaded);
        $secondUpdate->version = $storedVersion;
        $this->assertTrue($secondUpdate->applyUpdates());

        $operationTypes = [];
        foreach ($secondUpdate->migrationResults as $result) {
            foreach ($result->getOperationResults() as $operationResult) {
                $operationTypes[] = $operationResult['operation']->getType();
            }
        }

        // SQLite has nothing to widen for 4.1.9; the only step left is the guarded permission rename
        $this->assertSame(['permission_rename'], $operationTypes);

        $afterSecondUpdate = new Configuration($this->dbHandle);
        $this->assertSame($apiClientToken, (string) $afterSecondUpdate->get('api.apiClientToken'));
        $this->assertSame([], $this->dryRunVersions($afterSecondUpdate, $storedVersion));
    }

    /**
     * A run that was interrupted has hashed the first entries already. The resumed run must
     * chain the next entry to the last of them instead of starting a new chain.
     */
    public function testMigrateAdminLogHashesContinuesTheChainOfAnInterruptedRun(): void
    {
        $this->dbHandle->query('DELETE FROM faqadminlog');
        $this->dbHandle->query("INSERT INTO faqadminlog (id, time, usr, ip, text) VALUES (1, 1700000000, 1, '127.0.0.1', 'first')");
        $this->dbHandle->query("INSERT INTO faqadminlog (id, time, usr, ip, text) VALUES (2, 1700000001, 1, '127.0.0.1', 'second')");
        $this->dbHandle->query("INSERT INTO faqadminlog (id, time, usr, ip, text) VALUES (3, 1700000002, 1, '127.0.0.1', 'third')");

        $this->update->version = '4.1.9';
        new \ReflectionMethod(Update::class, 'migrateAdminLogHashes')->invoke($this->update);
        $this->dbHandle->query('UPDATE faqadminlog SET hash = NULL, previous_hash = NULL WHERE id = 3');

        new \ReflectionMethod(Update::class, 'migrateAdminLogHashes')->invoke($this->update);

        $entries = array_values(new \phpMyFAQ\Administration\AdminLogRepository(new Configuration($this->dbHandle))->getAll());
        $this->assertSame($entries[1]->getHash(), $entries[2]->getPreviousHash());
        $this->assertTrue($entries[2]->verifyIntegrity());
    }

    public function testSetDryRun(): void
    {
        $this->update->dryRun = true;
        $reflection = new \ReflectionClass($this->update);
        $property = $reflection->getProperty('dryRun');
        $this->assertTrue($property->getValue($this->update));

        $this->update->dryRun = false;
        $this->assertFalse($property->getValue($this->update));
    }

    private function initializeDatabaseStatics(Sqlite3 $dbHandle): void
    {
        $databaseReflection = new ReflectionClass(Database::class);
        $databaseDriverProperty = $databaseReflection->getProperty('databaseDriver');
        $databaseDriverProperty->setValue(null, $dbHandle);
        $dbTypeProperty = $databaseReflection->getProperty('dbType');
        $dbTypeProperty->setValue(null, 'sqlite3');
        Database::setTablePrefix('');
    }
}
