<?php

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Versions;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Setup\Migration\MigrationExecutor;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use phpMyFAQ\Setup\Migration\MigrationTracker;
use phpMyFAQ\Setup\Migration\Operations\OperationInterface;
use phpMyFAQ\Setup\Migration\Operations\NewsToPagesOperation;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use phpMyFAQ\Setup\Migration\Operations\PermissionBackfillOperation;
use phpMyFAQ\Setup\Migration\Operations\ScopeRenameOperation;
use phpMyFAQ\Setup\Migration\Operations\PermissionGrantOperation;
use PHPUnit\Framework\TestCase;

class Migration430DevTest extends TestCase
{
    use TestDatabaseTrait;

    private const string CREATE_PLUGINS_TABLE = 'CREATE TABLE faqplugins (name VARCHAR(64) NOT NULL, version VARCHAR(32) NOT NULL, state VARCHAR(20) NOT NULL, installed_at VARCHAR(25) NOT NULL, updated_at VARCHAR(25) NOT NULL, deactivation_reason VARCHAR(255) NULL, manifest_hash VARCHAR(64) NOT NULL, load_failures INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (name))';

    private const string CREATE_42_PAGES_TABLE = "CREATE TABLE faqcustompages (id INTEGER NOT NULL, lang VARCHAR(5) NOT NULL, page_title VARCHAR(255) NOT NULL, slug VARCHAR(255) NOT NULL, content TEXT NOT NULL, author_name VARCHAR(255) NOT NULL, author_email VARCHAR(255) NOT NULL, active CHAR(1) NOT NULL DEFAULT 'n', created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated TIMESTAMP NULL, seo_title VARCHAR(60) NULL, seo_description VARCHAR(160) NULL, seo_robots VARCHAR(50) NOT NULL DEFAULT 'index,follow', PRIMARY KEY (id, lang))";

    private const string CREATE_42_NEWS_TABLE = 'CREATE TABLE faqnews (id INTEGER NOT NULL, lang VARCHAR(5) NOT NULL, header VARCHAR(255) NOT NULL, artikel TEXT NOT NULL, datum VARCHAR(14) NOT NULL, author_name VARCHAR(255) NULL, author_email VARCHAR(255) NULL, active CHAR(1) NULL, comment CHAR(1) NULL, link VARCHAR(255) NULL, linktitel VARCHAR(255) NULL, target VARCHAR(255) NOT NULL, PRIMARY KEY (id))';

    private Migration430Dev $migration;

    private Configuration $configuration;

    private string $databaseFile;

    protected function setUp(): void
    {
        parent::setUp();

        Database::factory('pdo_sqlite');
        Database::setTablePrefix('');

        $this->databaseFile = tempnam(sys_get_temp_dir(), 'pmf-migration-430-dev-');
        self::assertNotFalse($this->databaseFile);

        $dbHandle = new Sqlite3();
        $dbHandle->connect($this->databaseFile, '', '');

        $dbHandle->query('CREATE TABLE faqconfig (config_name VARCHAR(255) PRIMARY KEY, config_value TEXT)');

        $this->configuration = new Configuration($dbHandle);
        $this->migration = new Migration430Dev($this->configuration);
        $this->createCurrentPluginsTable();
        $this->createCurrentPagesTable();
    }

    protected function tearDown(): void
    {
        $this->configuration->getDb()->close();

        parent::tearDown();

        @unlink($this->databaseFile);
    }

    public function testImplementsMigrationInterface(): void
    {
        $this->assertInstanceOf(MigrationInterface::class, $this->migration);
    }

    public function testGetVersion(): void
    {
        $this->assertSame('4.3.0-dev', $this->migration->getVersion());
    }

    public function testDependsOnTheLast42Migration(): void
    {
        $this->assertSame(['4.2.0-RC.3'], $this->migration->getDependencies());
    }

    public function testGetDescriptionMentionsTheRememberMeRotation(): void
    {
        $this->assertStringContainsString('remember-me', $this->migration->getDescription());
    }

    public function testUpRecordsAllRotationColumnsWhenMissing(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();
        $this->configuration
            ->getDb()
            ->query('CREATE TABLE faquser (user_id INTEGER, remember_me VARCHAR(150), remember_me_expires INTEGER)');

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame(
            [
                'ALTER TABLE faquser ADD COLUMN remember_me_previous VARCHAR(150) NULL',
                'ALTER TABLE faquser ADD COLUMN remember_me_rotated INTEGER NULL',
                'ALTER TABLE faquser ADD COLUMN remember_me_series VARCHAR(64) NULL',
            ],
            $recorder->getSqlQueries(),
        );
    }

    public function testUpIsANoOpWhenAllColumnsAlreadyExist(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();
        $this->createCurrentFaqUserTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([], $recorder->getSqlQueries());
    }

    public function testRecordedQueriesApplyToSqlite(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentContentGapTables();
        $db = $this->configuration->getDb();
        $db->query('CREATE TABLE faquser (user_id INTEGER, remember_me VARCHAR(150))');

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        foreach ($recorder->getSqlQueries() as $query) {
            $this->assertNotFalse($db->query($query));
        }

        $result = $db->query(
            "SELECT name FROM pragma_table_info('faquser') WHERE name LIKE 'remember_me_%' ORDER BY name",
        );
        $this->assertSame(
            ['remember_me_previous', 'remember_me_rotated', 'remember_me_series'],
            array_column($db->fetchAll($result) ?? [], 'name'),
        );
    }

    public function testUpAddsTheQueueColumnsToA42JobsTable(): void
    {
        $db = $this->configuration->getDb();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $db->query(
            'CREATE TABLE faqjobs (id INTEGER PRIMARY KEY, queue VARCHAR(100), body TEXT, headers TEXT, '
            . 'available_at TIMESTAMP, delivered_at TIMESTAMP, created TIMESTAMP)',
        );

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        foreach ($recorder->getSqlQueries() as $query) {
            $this->assertNotFalse($db->query($query), $query);
        }

        $result = $db->query("SELECT name FROM pragma_table_info('faqjobs') ORDER BY name");
        $columns = array_column($db->fetchAll($result) ?? [], 'name');
        foreach (['attempts', 'priority', 'failed_at', 'last_error'] as $column) {
            $this->assertContains($column, $columns);
        }

        $result = $db->query("SELECT name FROM pragma_table_info('faqscheduler_tasks') ORDER BY name");
        $this->assertSame(
            ['last_run_at', 'last_status', 'name'],
            array_column($db->fetchAll($result) ?? [], 'name'),
        );
    }

    public function testTheSchedulerTableIsCreatedWithAnIntegerRunTime(): void
    {
        $db = $this->configuration->getDb();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $db->query(
            'CREATE TABLE faqjobs (id INTEGER PRIMARY KEY, queue VARCHAR(100), body TEXT, headers TEXT, '
            . 'available_at TIMESTAMP, delivered_at TIMESTAMP, created TIMESTAMP)',
        );

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);
        foreach ($recorder->getSqlQueries() as $query) {
            $this->assertNotFalse($db->query($query), $query);
        }

        $result = $db->query("SELECT type FROM pragma_table_info('faqscheduler_tasks') WHERE name = 'last_run_at'");
        $this->assertSame('INTEGER', $db->fetchArray($result)['type'] ?? null);
    }

    public function testASchedulerTableWithATimestampRunTimeIsRecreated(): void
    {
        $db = $this->configuration->getDb();
        $this->createCurrentFaqUserTable();
        $this->createCurrentQueueTables();
        $this->createCurrentContentGapTables();
        $db->query('DROP TABLE faqscheduler_tasks');
        $db->query(
            'CREATE TABLE faqscheduler_tasks (name VARCHAR(100) PRIMARY KEY, last_run_at TIMESTAMP, '
            . 'last_status VARCHAR(20))',
        );
        $db->query("INSERT INTO faqscheduler_tasks VALUES ('backup', '2027-01-15 08:00:00', 'ok')");

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);
        $queries = $recorder->getSqlQueries();
        $this->assertSame('DROP TABLE faqscheduler_tasks', $queries[0] ?? null);
        foreach ($queries as $query) {
            $this->assertNotFalse($db->query($query), $query);
        }

        $result = $db->query("SELECT type FROM pragma_table_info('faqscheduler_tasks') WHERE name = 'last_run_at'");
        $this->assertSame('INTEGER', $db->fetchArray($result)['type'] ?? null);
        $this->assertSame(0, $db->numRows($db->query('SELECT name FROM faqscheduler_tasks')));

        $again = new OperationRecorder($this->configuration);
        $this->migration->up($again);
        $this->assertSame([], $again->getSqlQueries());
    }

    public function testExistingJobsGetZeroAttemptsAndPriority(): void
    {
        $db = $this->configuration->getDb();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $db->query(
            'CREATE TABLE faqjobs (id INTEGER PRIMARY KEY, queue VARCHAR(100), body TEXT, headers TEXT, '
            . 'available_at TIMESTAMP, delivered_at TIMESTAMP, created TIMESTAMP)',
        );
        $db->query("INSERT INTO faqjobs (id, queue, body) VALUES (1, 'mail', '{}')");

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);
        foreach ($recorder->getSqlQueries() as $query) {
            $this->assertNotFalse($db->query($query), $query);
        }

        $row = $db->fetchArray($db->query('SELECT attempts, priority, failed_at FROM faqjobs WHERE id = 1'));
        $this->assertSame(0, (int) $row['attempts']);
        $this->assertSame(0, (int) $row['priority']);
        $this->assertNull($row['failed_at']);
    }

    public function testQueueStepsAreANoOpOnACurrentSchema(): void
    {
        $this->createCurrentFaqUserTable();
        $this->createCurrentQueueTables();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([], $recorder->getSqlQueries());
    }

    public function testUpAddsTheRunnerConfiguration(): void
    {
        $this->createCurrentFaqUserTable();
        $this->createCurrentQueueTables();
        $this->createCurrentContentGapTables();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $added = [];
        foreach ($recorder->getOperationsByType('config_add') as $operation) {
            $data = $operation->toArray();
            $added[(string) $data['key']] = (string) $data['value'];
        }

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $added['queue.webCronToken'] ?? '');
        unset($added['queue.webCronToken']);
        $this->assertSame(
            [
                'queue.runner' => 'in-request',
                'queue.webCronMaxJobs' => '50',
                'queue.webCronMaxSeconds' => '20',
                'queue.lastRunAt' => '0',
                'queue.lastRunBy' => '',
                'queue.stallWarningSeconds' => '3600',
                'queue.failedRetentionDays' => '30',
                'queue.reservationTimeout' => '900',
                'queue.scheduledBackupsToKeep' => '7',
                'main.contentGapRetentionDays' => '180',
                'widget.enabled' => 'false',
                'widget.allowedOrigins' => '',
            ],
            $added,
        );
    }

    public function testUpKeepsAnExistingWidgetConfiguration(): void
    {
        $this->createCurrentFaqUserTable();
        $this->createCurrentQueueTables();
        $this->createCurrentContentGapTables();
        $this->configuration->add('widget.enabled', 'true');
        $this->configuration->add('widget.allowedOrigins', 'https://shop.example.com');

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $added = [];
        foreach ($recorder->getOperationsByType('config_add') as $operation) {
            $added[] = (string) $operation->toArray()['key'];
        }

        $this->assertNotContains('widget.enabled', $added);
        $this->assertNotContains('widget.allowedOrigins', $added);
    }

    public function testUpAddsContentGapSchemaToA42Installation(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $db = $this->configuration->getDb();
        $db->query('CREATE TABLE faqsearches (id INTEGER, lang VARCHAR(5), searchterm VARCHAR(255), searchdate DATETIME)');
        $db->query("INSERT INTO faqsearches (id, lang, searchterm, searchdate) VALUES (1, 'en', 'old', '2026-01-01 10:00:00')");

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $queries = $recorder->getSqlQueries();
        $this->assertContains('ALTER TABLE faqsearches ADD COLUMN results INTEGER NULL', $queries);
        $this->assertContains('ALTER TABLE faqsearches ADD COLUMN category_id INTEGER NULL', $queries);

        foreach ($queries as $query) {
            $this->assertNotFalse($db->query($query), $query);
        }

        // Rows written before the update have an unknown result count, not zero.
        $row = $db->fetchObject($db->query('SELECT results FROM faqsearches WHERE id = 1'));
        $this->assertNull($row->results);
        $this->assertNotFalse($db->query(
            "INSERT INTO faqrating_feedback (id, faq_id, lang, reason, comment, created) "
            . "VALUES (1, 7, 'en', 'outdated', NULL, '2026-12-07 10:00:00')",
        ));

        // The column default must match a fresh install: a row without an explicit timestamp gets one.
        $this->assertNotFalse($db->query(
            "INSERT INTO faqrating_feedback (id, faq_id, lang, reason) VALUES (2, 7, 'en', 'outdated')",
        ));
        $created = $db->fetchObject($db->query('SELECT created FROM faqrating_feedback WHERE id = 2'));
        $this->assertNotEmpty($created->created);
    }

    public function testUpRecordsNoContentGapQueriesWhenSchemaIsCurrent(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([], $recorder->getSqlQueries());
    }

    public function testUpAddsTheFeedbackIndexToAnExistingTableWithoutIt(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();
        $this->configuration->getDb()->query('DROP INDEX idx_faqrating_feedback_faq');

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $queries = array_values($recorder->getSqlQueries());
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('idx_faqrating_feedback_faq', $queries[0]);
        $this->assertStringStartsWith('CREATE INDEX', $queries[0]);
    }

    public function testUpAddsTheRetentionSettingOnlyWhenMissing(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);
        $this->assertStringContainsString('main.contentGapRetentionDays', json_encode($recorder->toArray(), JSON_THROW_ON_ERROR));

        $this->configuration->getDb()->query(
            "INSERT INTO faqconfig (config_name, config_value) VALUES ('main.contentGapRetentionDays', '30')",
        );
        $this->configuration->getAll();

        $second = new OperationRecorder($this->configuration);
        $this->migration->up($second);
        $this->assertStringNotContainsString('main.contentGapRetentionDays', json_encode($second->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testUpKeepsTheSessionsAsVisitsPerDayAndDropsTheSessionTable(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $this->createRightTables();
        $this->createSessionTable([
            (int) mktime(hour: 12, minute: 0, second: 0, month: 3, day: 10, year: 2026),
            (int) mktime(hour: 13, minute: 30, second: 0, month: 3, day: 10, year: 2026),
            (int) mktime(hour: 12, minute: 0, second: 0, month: 3, day: 12, year: 2026),
        ]);

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        foreach ($recorder->getOperations() as $operation) {
            $this->assertTrue($operation->execute(), $operation->getDescription());
        }

        $db = $this->configuration->getDb();
        $visits = [];
        foreach ($db->fetchAll($db->query('SELECT day, visits FROM faqvisitsdaily ORDER BY day')) ?? [] as $row) {
            $visits[(string) $row->day] = (int) $row->visits;
        }

        $this->assertSame(['2026-03-10' => 2, '2026-03-12' => 1], $visits);
        $this->assertSame(
            0,
            $db->numRows($db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'faqsessions'")),
            'Nothing about a single session survives the update',
        );

        $secondRun = new OperationRecorder($this->configuration);
        $this->migration->up($secondRun);
        $this->assertSame([], $secondRun->getSqlQueries(), 'A second run finds nothing left to do');
    }

    public function testUpAddsTheFaqTemplatesTableAndTheRightsToManageThem(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createRightTables();
        $this->createAdministrator('admin');

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame(
            ['CREATE TABLE faqtemplates (id INTEGER NOT NULL, name VARCHAR(255) NOT NULL, content TEXT NOT NULL, PRIMARY KEY (id))'],
            array_values($recorder->getSqlQueries()),
        );
        foreach ($recorder->getOperations() as $operation) {
            $this->assertTrue($operation->execute(), $operation->getDescription());
        }

        $db = $this->configuration->getDb();
        $this->assertNotFalse($db->query("INSERT INTO faqtemplates (id, name, content) VALUES (1, 'Recipe', '<h2>Ingredients</h2>')"));
        $granted = $db->fetchAll($db->query(
            'SELECT r.name FROM faqright r JOIN faquser_right ur ON ur.right_id = r.right_id WHERE ur.user_id = 1 ORDER BY r.name',
        ));
        $this->assertSame(
            [
                'add_faq_template',
                'delete_faq_template',
                'edit_faq_template',
                'plugin_activate',
                'plugin_install',
                'plugin_settings',
                'plugin_uninstall',
            ],
            array_column($granted ?? [], 'name'),
        );

        // A second run creates nothing and leaves the rights as they are.
        $secondRun = new OperationRecorder($this->configuration);
        $this->migration->up($secondRun);
        $this->assertSame([], $secondRun->getSqlQueries());
        foreach ($secondRun->getOperations() as $operation) {
            $this->assertTrue($operation->execute(), $operation->getDescription());
        }
        $this->assertSame(7, $db->numRows($db->query('SELECT right_id FROM faqright')));
    }

    public function testUpRecordsTheFourPluginRightsForUserOneWhileHeIsCalledAdmin(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createRightTables();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $recorded = [];
        foreach ($recorder->getOperations() as $operation) {
            if ($operation instanceof PermissionGrantOperation && str_starts_with($operation->getPermissionName(), 'plugin_')) {
                $recorded[$operation->getPermissionName()] = $operation->toArray();
            }
        }

        $this->assertEqualsCanonicalizing(
            ['plugin_install', 'plugin_activate', 'plugin_uninstall', 'plugin_settings'],
            array_keys($recorded),
        );
        foreach ($recorded as $name => $operation) {
            $this->assertSame(1, $operation['userId'], $name);
            $this->assertSame('admin', $operation['requiredLogin'], $name);
            $this->assertNotSame('', $operation['permissionDescription'], $name);
        }
    }

    public function testUpGrantsThePluginRightsToUserOneOnlyWhileHeIsCalledAdmin(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();
        $this->createRightTables();
        $this->createAdministrator('somebody-else');

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);
        foreach ($recorder->getOperations() as $operation) {
            $this->assertTrue($operation->execute(), $operation->getDescription());
        }

        $db = $this->configuration->getDb();
        $created = $db->fetchAll($db->query("SELECT name FROM faqright WHERE name LIKE 'plugin\\_%' ESCAPE '\\' ORDER BY name"));
        $this->assertSame(
            ['plugin_activate', 'plugin_install', 'plugin_settings', 'plugin_uninstall'],
            array_column($created ?? [], 'name'),
            'The rights exist, so that a super admin can hand them out.',
        );
        $this->assertSame(
            0,
            $db->numRows($db->query(
                "SELECT ur.right_id FROM faquser_right ur JOIN faqright r ON r.right_id = ur.right_id WHERE r.name LIKE 'plugin\\_%' ESCAPE '\\'",
            )),
            'Nobody holds them: the account with the id 1 is not called admin.',
        );
    }

    public function testUpDoesNotCountADayTwiceWhenAnEarlierRunStoppedBeforeTheSessionTableWasDropped(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();
        $this->createSessionTable([(int) mktime(hour: 12, minute: 0, second: 0, month: 3, day: 10, year: 2026)]);
        $this->configuration->getDb()->query("INSERT INTO faqvisitsdaily (day, visits) VALUES ('2026-03-10', 1)");

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame(['DROP TABLE faqsessions'], array_values($recorder->getSqlQueries()));
    }

    public function testUpRemovesTheUserTrackingSetting(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);
        $this->assertSame([], $recorder->getOperationsByType('config_delete'));

        $this->configuration->getDb()->query(
            "INSERT INTO faqconfig (config_name, config_value) VALUES ('main.enableUserTracking', 'true')",
        );
        $this->configuration->getAll();

        $second = new OperationRecorder($this->configuration);
        $this->migration->up($second);
        $this->assertStringContainsString(
            'main.enableUserTracking',
            json_encode(array_values($second->getOperationsByType('config_delete'))[0]->toArray(), JSON_THROW_ON_ERROR),
        );
    }

    public function testUpDeletesTheTrackingFilesAndNothingElse(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();

        $dataDirectory = PMF_CONTENT_DIR . '/core/data';
        if (!is_dir($dataDirectory)) {
            mkdir($dataDirectory, 0o777, recursive: true);
        }

        $trackingFile = $dataDirectory . '/tracking10032026';
        $otherFile = $dataDirectory . '/tracking-notes.txt';
        file_put_contents($trackingFile, "1;article_view;7;192.168.0.0;;;Mozilla;1773140400;\n");
        file_put_contents($otherFile, 'keep me');

        try {
            $recorder = new OperationRecorder($this->configuration);
            $this->migration->up($recorder);

            $deletions = array_values($recorder->getOperationsByType('file_delete'));
            $this->assertCount(1, $deletions);
            $this->assertTrue($deletions[0]->execute());
            $this->assertFileDoesNotExist($trackingFile);
            $this->assertFileExists($otherFile);

            $secondRun = new OperationRecorder($this->configuration);
            $this->migration->up($secondRun);
            $this->assertSame([], $secondRun->getOperationsByType('file_delete'));
        } finally {
            @unlink($trackingFile);
            @unlink($otherFile);
        }
    }

    public function testUpRemovesTheApiV1ConfigurationFileOfReadingTimeWhenItIsTheShippedOne(): void
    {
        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $removals = array_values($recorder->getOperationsByType('obsolete_file_delete'));
        $this->assertCount(1, $removals);
        $this->assertSame(
            PMF_CONTENT_DIR . '/plugins/ReadingTime/ReadingTimePluginConfiguration.php',
            $removals[0]->toArray()['path'],
        );
        $this->assertContains(
            hash_file(
                'sha256',
                __DIR__ . '/../../../../fixtures/obsolete-plugin-files/ReadingTimePluginConfiguration.php',
            ),
            $removals[0]->toArray()['releasedHashes'],
        );
    }

    public function testUpCreatesThePluginRegistryWhenItIsMissing(): void
    {
        $this->configuration->getDb()->query('DROP TABLE faqplugins');
        $this->createCurrentQueueTables();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();
        $this->createCurrentFaqUserTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([self::CREATE_PLUGINS_TABLE], array_values($recorder->getSqlQueries()));
        foreach ($recorder->getOperationsByType('sql') as $operation) {
            $this->assertTrue($operation->execute(), $operation->getDescription());
        }

        $db = $this->configuration->getDb();
        $this->assertNotFalse($db->query(
            "INSERT INTO faqplugins (name, version, state, installed_at, updated_at, manifest_hash) VALUES ('Demo', '1.0.0', 'installed', 'now', 'now', 'abc')",
        ));
        $row = $db->fetchObject($db->query("SELECT load_failures FROM faqplugins WHERE name = 'Demo'"));
        $this->assertSame(0, (int) $row->load_failures);
    }

    public function testUpLeavesAnExistingPluginRegistryAlone(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentContentGapTables();
        $this->createCurrentVisitsTable();
        $this->createCurrentFaqTemplatesTable();
        $this->createCurrentFaqUserTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([], $recorder->getSqlQueries());
    }

    public function testThePluginRegistryIsCreatedWithTheMysqlTableOptions(): void
    {
        $databaseType = new \ReflectionProperty(Database::class, 'dbType');
        $previous = $databaseType->getValue();
        $databaseType->setValue(null, 'mysqli');

        try {
            $migration = new Migration430Dev($this->configuration);
            $sql = new \ReflectionMethod($migration, 'createPluginsTable')->invoke($migration);
        } finally {
            $databaseType->setValue(null, $previous);
        }

        $this->assertStringStartsWith('CREATE TABLE faqplugins (name VARCHAR(64) NOT NULL,', $sql);
        $this->assertStringEndsWith(
            'PRIMARY KEY (name)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB',
            $sql,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function faqTemplateTables(): iterable
    {
        $columns = 'CREATE TABLE faqtemplates (id %s NOT NULL, name %s NOT NULL, content %s NOT NULL, PRIMARY KEY (id))';
        $mysql =
            sprintf($columns, 'INT', 'VARCHAR(255)', 'LONGTEXT')
            . ' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB';

        yield 'MySQL' => ['mysqli', $mysql];
        yield 'MySQL with PDO' => ['pdo_mysql', $mysql];
        yield 'PostgreSQL' => ['pgsql', sprintf($columns, 'INTEGER', 'VARCHAR(255)', 'TEXT')];
        yield 'SQLite' => ['sqlite3', sprintf($columns, 'INTEGER', 'VARCHAR(255)', 'TEXT')];
        yield 'SQL Server' => ['sqlsrv', sprintf($columns, 'INTEGER', 'NVARCHAR(255)', 'NVARCHAR(MAX)')];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('faqTemplateTables')]
    public function testTheFaqTemplatesTableIsCreatedLikeTheInstallerCreatesIt(
        string $dbType,
        string $expected,
    ): void {
        $databaseType = new \ReflectionProperty(Database::class, 'dbType');
        $previous = $databaseType->getValue();
        $databaseType->setValue(null, $dbType);

        try {
            $migration = new Migration430Dev($this->configuration);
            $sql = new \ReflectionMethod($migration, 'createFaqTemplatesTable')->invoke($migration);
        } finally {
            $databaseType->setValue(null, $previous);
        }

        $this->assertSame($expected, $sql);
    }

    public function testUpAddsThePageTypeColumnsToA42PagesTable(): void
    {
        $this->replaceWith42PagesTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame(
            [
                "ALTER TABLE faqcustompages ADD COLUMN page_type VARCHAR(10) NOT NULL DEFAULT 'page'",
                'ALTER TABLE faqcustompages ADD COLUMN published TIMESTAMP NULL',
                'ALTER TABLE faqcustompages ADD COLUMN expires TIMESTAMP NULL',
                'ALTER TABLE faqcustompages ADD COLUMN link VARCHAR(255) NULL',
                'ALTER TABLE faqcustompages ADD COLUMN link_title VARCHAR(255) NULL',
                'ALTER TABLE faqcustompages ADD COLUMN link_target VARCHAR(255) NULL',
                'ALTER TABLE faqcustompages ADD COLUMN allow_comments INTEGER NOT NULL DEFAULT 0',
                'ALTER TABLE faqcustompages ADD COLUMN legacy_news_id INTEGER NULL',
                'CREATE INDEX IF NOT EXISTS idx_custompages_type ON faqcustompages (page_type, lang)',
            ],
            $this->pageQueries($recorder),
        );
    }

    public function testThePageStepsAreANoOpOnACurrentPagesTable(): void
    {
        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([], $this->pageQueries($recorder));
    }

    public function testUpFinishesAPagesTableThatAnInterruptedRunLeftHalfExtended(): void
    {
        $this->replaceWith42PagesTable();
        $this->configuration
            ->getDb()
            ->query("ALTER TABLE faqcustompages ADD COLUMN page_type VARCHAR(10) NOT NULL DEFAULT 'page'");

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $queries = $this->pageQueries($recorder);
        $this->assertCount(8, $queries);
        $this->assertStringContainsString('ADD COLUMN published', $queries[0]);
    }

    public function testUpRecordsTheNewsConversionWhenTheNewsTableExists(): void
    {
        $this->configuration->getDb()->query(self::CREATE_42_NEWS_TABLE);

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertCount(1, $recorder->getOperationsByType('news_to_pages'));
        $this->assertContainsOnlyInstancesOf(
            NewsToPagesOperation::class,
            $recorder->getOperationsByType('news_to_pages'),
        );
    }

    public function testUpRecordsNoNewsConversionWithoutANewsTable(): void
    {
        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([], $recorder->getOperationsByType('news_to_pages'));
        $this->assertSame([], $recorder->getOperationsByType('permission_backfill'));
        $this->assertSame([], $recorder->getOperationsByType('scope_rename'));
    }

    public function testUpMirrorsTheNewsRightsOntoThePageRights(): void
    {
        $this->configuration->getDb()->query(self::CREATE_42_NEWS_TABLE);

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $pairs = array_map(static fn(PermissionBackfillOperation $operation): array => [
            $operation->getPermissionName(),
            $operation->getMirrorFrom(),
        ], array_values($recorder->getOperationsByType('permission_backfill')));
        $this->assertSame(
            [
                ['addpage',  'addnews'],
                ['editpage', 'editnews'],
                ['delpage',  'delnews'],
            ],
            $pairs,
        );
    }

    public function testUpRenamesTheNewsScopes(): void
    {
        $this->configuration->getDb()->query(self::CREATE_42_NEWS_TABLE);

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $renames = array_map(static fn(ScopeRenameOperation $operation): array => [
            $operation->toArray()['oldScope'],
            $operation->toArray()['newScope'],
        ], array_values($recorder->getOperationsByType('scope_rename')));
        $this->assertSame(
            [
                ['news.read',  'page.read'],
                ['news.write', 'page.write'],
            ],
            $renames,
        );
    }

    public function testUpRemovesTheNewsRightsAndTheNewsTableAfterTheConversion(): void
    {
        $this->createCurrentSchema();
        $this->configuration->getDb()->query(self::CREATE_42_NEWS_TABLE);

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $types = array_map(
            static fn(OperationInterface $operation): string => $operation->getType(),
            $recorder->getOperations(),
        );
        $conversion = array_search('news_to_pages', $types, strict: true);
        $lastBackfill = max(array_keys($types, 'permission_backfill', strict: true));
        $drop = $this->positionOfQuery($recorder, 'DROP TABLE faqnews');

        $this->assertNotFalse($conversion);
        // The removal is recorded after the conversion and after the last grant
        $this->assertGreaterThan($lastBackfill, $drop);
        $this->assertGreaterThan($conversion, $drop);
        $this->assertGreaterThan(
            $lastBackfill,
            $this->positionOfQuery($recorder, 'DELETE FROM faqright WHERE right_id = 101'),
        );
    }

    public function testUpRemovesEveryAssignmentOfTheNewsRightsBeforeTheRightsThemselves(): void
    {
        $this->createCurrentSchema();
        $this->configuration->getDb()->query(self::CREATE_42_NEWS_TABLE);

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        foreach (['addnews' => 101, 'editnews' => 102, 'delnews' => 103, 'view_news' => 104] as $right => $rightId) {
            $right = $this->positionOfQuery($recorder, sprintf('DELETE FROM faqright WHERE right_id = %d', $rightId));
            foreach ([
                'faquser_right',
                'faqgroup_right',
                'faquser_right_language',
                'faqgroup_right_language',
                'faqgroup_right_category',
            ] as $table) {
                $assignment = $this->positionOfQuery(
                    $recorder,
                    sprintf('DELETE FROM %s WHERE right_id = %d', $table, $rightId),
                );
                $this->assertLessThan($right, $assignment, $table);
            }

            $this->assertLessThan($this->positionOfQuery($recorder, 'DROP TABLE faqnews'), $right);
        }
    }

    public function testUpRecordsNoRemovalWithoutANewsTableAndWithoutNewsRights(): void
    {
        $this->createCurrentSchema(withNewsRights: false);

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([], $this->removals($recorder));
        $this->assertSame([], $recorder->getOperationsByType('permission_backfill'));
    }

    public function testUpRemovesLeftoverNewsRightsEvenWhenTheNewsTableIsAlreadyGone(): void
    {
        $this->createCurrentSchema();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $removals = $this->removals($recorder);
        $this->assertContains('DELETE FROM faqright WHERE right_id = 101', $removals);
        $this->assertNotContains('DROP TABLE faqnews', $removals);

        // Without the conversion in this run the page rights are granted before the news rights are removed
        $types = array_map(
            static fn(OperationInterface $operation): string => $operation->getType(),
            $recorder->getOperations(),
        );
        $this->assertSame([], array_keys($types, 'news_to_pages', strict: true));
        $this->assertLessThan(
            $this->positionOfQuery($recorder, 'DELETE FROM faqright WHERE right_id = 101'),
            max(array_keys($types, 'permission_backfill', strict: true)),
        );
    }

    public function testAfterTheFullUpdateNewsArePagesCommentsMovedRightsGrantedAndTheTableIsGone(): void
    {
        $configuration = new Configuration($this->connectToTestDatabaseCopy(new Sqlite3()));
        $db = $configuration->getDb();

        // The 4.2 state: pages without the page type, the news table, the news rights and what refers to them
        $db->query('DROP TABLE faqcustompages');
        $db->query(self::CREATE_42_PAGES_TABLE);
        $db->query('DROP TABLE IF EXISTS faqnews');
        $db->query(self::CREATE_42_NEWS_TABLE);
        $db->query("DELETE FROM faqright WHERE name IN ('addnews', 'editnews', 'delnews', 'view_news', 'addpage', 'editpage', 'delpage')");
        $db->query("DELETE FROM faquser_right WHERE user_id = 2");
        $db->query('DELETE FROM faqgroup_right');
        $db->query('DELETE FROM faqcomments');
        foreach (['addnews' => 101, 'editnews' => 102, 'delnews' => 103, 'view_news' => 104] as $name => $rightId) {
            $db->query(sprintf("INSERT INTO faqright (right_id, name, description) VALUES (%d, '%s', '%s')", $rightId, $name, $name));
        }
        $db->query('INSERT INTO faquser_right (user_id, right_id) VALUES (2, 102)');
        $db->query('INSERT INTO faqgroup_right (group_id, right_id) VALUES (1, 102)');
        $db->query('INSERT INTO faqgroup_right (group_id, right_id) VALUES (1, 104)');
        $db->query("INSERT INTO faqnews (id, lang, header, artikel, datum, author_name, author_email, active, comment, link, linktitel, target) VALUES (1, 'en', 'Hello', 'Body one', '20260102030405', 'A', 'a@example.org', 'y', 'y', NULL, NULL, '_blank')");
        $db->query("INSERT INTO faqnews (id, lang, header, artikel, datum, author_name, author_email, active, comment, link, linktitel, target) VALUES (2, 'de', 'Hallo', 'Inhalt zwei', '20250607080910', 'B', 'b@example.org', 'n', 'n', NULL, NULL, '_blank')");
        $db->query("INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum) VALUES (1, 1, 'news', 'u', 'u@example.org', 'first', '1')");
        $db->query("INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum) VALUES (2, 2, 'news', 'u', 'u@example.org', 'second', '2')");
        $db->query("DELETE FROM faqapi_keys");
        $db->query("INSERT INTO faqapi_keys (id, user_id, api_key, name, scopes) VALUES (1, 1, 'k1', 'key', '[\"news.read\"]')");

        $migration = new Migration430Dev($configuration);
        $recorder = new OperationRecorder($configuration);
        $migration->up($recorder);
        foreach ($recorder->getOperations() as $operation) {
            $this->assertTrue($operation->execute(), $operation->getDescription());
        }

        $pages = $db->fetchAll($db->query(
            'SELECT id, lang, page_title, content, created, page_type, legacy_news_id FROM faqcustompages ORDER BY legacy_news_id',
        )) ?? [];
        $this->assertCount(2, $pages);
        $this->assertSame(['en', 'Hello', 'Body one', '2026-01-02 03:04:05', 'news'], [
            $pages[0]->lang,
            $pages[0]->page_title,
            $pages[0]->content,
            $pages[0]->created,
            $pages[0]->page_type,
        ]);
        $this->assertSame(['de', 'Hallo', 'Inhalt zwei', '2025-06-07 08:09:10'], [
            $pages[1]->lang,
            $pages[1]->page_title,
            $pages[1]->content,
            $pages[1]->created,
        ]);

        foreach ([[1, 0, 'first'], [2, 1, 'second']] as [$commentId, $pageIndex, $text]) {
            $comment = $db->fetchObject($db->query(sprintf(
                'SELECT id, type FROM faqcomments WHERE id_comment = %d',
                $commentId,
            )));
            $this->assertSame('page', $comment->type, $text);
            $this->assertSame((int) $pages[$pageIndex]->id, (int) $comment->id, $text);
        }

        $editPage = (int) $db->fetchObject($db->query("SELECT right_id FROM faqright WHERE name = 'editpage'"))->right_id;
        $this->assertSame(
            1,
            $db->numRows($db->query(sprintf('SELECT 1 FROM faquser_right WHERE user_id = 2 AND right_id = %d', $editPage))),
        );
        $this->assertSame(
            1,
            $db->numRows($db->query(sprintf('SELECT 1 FROM faqgroup_right WHERE group_id = 1 AND right_id = %d', $editPage))),
        );

        $this->assertSame(
            0,
            $db->numRows($db->query("SELECT 1 FROM faqright WHERE name IN ('addnews', 'editnews', 'delnews', 'view_news')")),
        );
        foreach (['faquser_right', 'faqgroup_right'] as $table) {
            $this->assertSame(
                0,
                $db->numRows($db->query(sprintf('SELECT 1 FROM %s WHERE right_id IN (101, 102, 103, 104)', $table))),
                $table,
            );
        }

        $this->assertFalse($this->migrationTableExists($configuration, 'faqnews'));
        $key = $db->fetchObject($db->query('SELECT scopes FROM faqapi_keys WHERE id = 1'));
        $this->assertSame('["page.read"]', $key->scopes);

        $secondRun = new OperationRecorder($configuration);
        $migration->up($secondRun);
        $this->assertSame([], $secondRun->getSqlQueries());
        // The other steps of the migration record their no-op grants every time; nothing of the news is left
        foreach (['news_to_pages', 'permission_backfill', 'scope_rename'] as $type) {
            $this->assertSame([], $secondRun->getOperationsByType($type), $type);
        }
    }

    public function testUpDeletesTheNewsCommentsLeftAfterTheConversionAndBeforeTheNewsIsRemoved(): void
    {
        $this->createCurrentSchema();
        $this->createCommentsTable();
        $this->configuration->getDb()->query(self::CREATE_42_NEWS_TABLE);
        $this->insertComment(1, 3, 'news');

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $types = array_map(
            static fn(OperationInterface $operation): string => $operation->getType(),
            $recorder->getOperations(),
        );
        $conversion = array_search('news_to_pages', $types, strict: true);
        $delete = $this->positionOfQuery($recorder, "DELETE FROM faqcomments WHERE type = 'news'");

        $this->assertNotFalse($conversion);
        $this->assertGreaterThan($conversion, $delete);
        $this->assertLessThan($this->positionOfQuery($recorder, 'DELETE FROM faquser_right WHERE right_id = 101'), $delete);
        $this->assertLessThan($this->positionOfQuery($recorder, 'DELETE FROM faqright WHERE right_id = 101'), $delete);
        $this->assertLessThan($this->positionOfQuery($recorder, 'DROP TABLE faqnews'), $delete);
    }

    public function testUpRecordsNoCommentDeletionWhenThereIsNoNewsComment(): void
    {
        $this->createCurrentSchema();
        $this->createCommentsTable();
        $this->configuration->getDb()->query(self::CREATE_42_NEWS_TABLE);
        $this->insertComment(1, 3, 'faq');
        $this->insertComment(2, 3, 'page');

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertNotContains("DELETE FROM faqcomments WHERE type = 'news'", $recorder->getSqlQueries());
    }

    public function testUpDeletesLeftoverNewsCommentsEvenWhenTheNewsTableIsAlreadyGone(): void
    {
        $this->createCurrentSchema(withNewsRights: false);
        $this->createCommentsTable();
        $this->insertComment(1, 3, 'news');
        $this->insertComment(2, 3, 'faq');

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame(["DELETE FROM faqcomments WHERE type = 'news'"], $this->removals($recorder));
        $delete = $this->positionOfQuery($recorder, "DELETE FROM faqcomments WHERE type = 'news'");
        $this->assertTrue($recorder->getOperations()[$delete]->execute());

        $db = $this->configuration->getDb();
        $this->assertSame(0, $db->numRows($db->query("SELECT 1 FROM faqcomments WHERE type = 'news'")));
        $this->assertSame(1, $db->numRows($db->query("SELECT 1 FROM faqcomments WHERE id_comment = 2")));
    }

    public function testAfterTheUpdateACommentOfAnExistingNewsIsAPageCommentAndACommentOfADeletedNewsIsGone(): void
    {
        $configuration = new Configuration($this->connectToTestDatabaseCopy(new Sqlite3()));
        $db = $configuration->getDb();
        $db->query('DROP TABLE IF EXISTS faqnews');
        $db->query(self::CREATE_42_NEWS_TABLE);
        $db->query('DELETE FROM faqcomments');
        $db->query("INSERT INTO faqnews (id, lang, header, artikel, datum, author_name, author_email, active, comment, link, linktitel, target) VALUES (1, 'en', 'Hello', 'Body', '20260102030405', 'A', 'a@example.org', 'y', 'y', NULL, NULL, '_blank')");
        // News 2 was deleted in 4.2, its comment stayed behind
        $db->query("INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum) VALUES (1, 1, 'news', 'u', 'u@example.org', 'kept', '1')");
        $db->query("INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum) VALUES (2, 2, 'news', 'u', 'u@example.org', 'orphan', '2')");
        $db->query("INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum) VALUES (3, 2, 'faq', 'u', 'u@example.org', 'faq', '3')");

        $migration = new Migration430Dev($configuration);
        $recorder = new OperationRecorder($configuration);
        $migration->up($recorder);
        foreach ($recorder->getOperations() as $operation) {
            $this->assertTrue($operation->execute(), $operation->getDescription());
        }

        $page = $db->fetchObject($db->query('SELECT id FROM faqcustompages WHERE legacy_news_id = 1'));
        $kept = $db->fetchObject($db->query('SELECT id, type FROM faqcomments WHERE id_comment = 1'));
        $this->assertSame(['page', (int) $page->id], [$kept->type, (int) $kept->id]);
        $this->assertSame(0, $db->numRows($db->query('SELECT 1 FROM faqcomments WHERE id_comment = 2')));
        $this->assertSame(1, $db->numRows($db->query('SELECT 1 FROM faqcomments WHERE id_comment = 3')));
    }

    /**
     * The conversion fails for a real cause: the database refuses every new page row. The update has to stop there
     * and leave the news, the news rights and their assignments as they were, and must not count as applied.
     */
    public function testAFailedConversionLeavesTheNewsAndTheNewsRightsAndIsNotRecordedAsApplied(): void
    {
        $configuration = new Configuration($this->connectToTestDatabaseCopy(new Sqlite3()));
        $db = $configuration->getDb();
        $db->query('DROP TABLE IF EXISTS faqnews');
        $db->query(self::CREATE_42_NEWS_TABLE);
        $db->query("DELETE FROM faqright WHERE name IN ('addnews', 'editnews', 'delnews', 'view_news')");
        $db->query('DELETE FROM faqcomments');
        foreach (['addnews' => 101, 'editnews' => 102, 'delnews' => 103, 'view_news' => 104] as $name => $rightId) {
            $db->query(sprintf("INSERT INTO faqright (right_id, name, description) VALUES (%d, '%s', '%s')", $rightId, $name, $name));
            $db->query(sprintf('INSERT INTO faquser_right (user_id, right_id) VALUES (2, %d)', $rightId));
            $db->query(sprintf('INSERT INTO faqgroup_right (group_id, right_id) VALUES (1, %d)', $rightId));
        }
        $db->query("INSERT INTO faqnews (id, lang, header, artikel, datum, author_name, author_email, active, comment, link, linktitel, target) VALUES (1, 'en', 'Hello', 'Body', '20260102030405', 'A', 'a@example.org', 'y', 'y', NULL, NULL, '_blank')");
        $db->query("INSERT INTO faqnews (id, lang, header, artikel, datum, author_name, author_email, active, comment, link, linktitel, target) VALUES (2, 'de', 'Hallo', 'Inhalt', '20250607080910', 'B', 'b@example.org', 'y', 'n', NULL, NULL, '_blank')");
        $db->query("INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum) VALUES (1, 1, 'news', 'u', 'u@example.org', 'first', '1')");
        $db->query("CREATE TRIGGER refuse_new_pages BEFORE INSERT ON faqcustompages BEGIN SELECT RAISE(ABORT, 'no new pages'); END");

        $tracker = new MigrationTracker($configuration);
        $tracker->ensureTableExists();
        $migration = new Migration430Dev($configuration);

        $result = new MigrationExecutor($configuration, $tracker)->executeMigration($migration);

        $this->assertFalse($result->isSuccess());
        $this->assertSame(
            'Failed at operation: ' . new NewsToPagesOperation($configuration)->getDescription(),
            $result->getErrorMessage(),
        );
        $this->assertFalse($tracker->isApplied($migration->getVersion()));
        $this->assertTrue($this->migrationTableExists($configuration, 'faqnews'));
        $this->assertSame(2, $db->numRows($db->query('SELECT id FROM faqnews')));
        $this->assertSame(1, $db->numRows($db->query("SELECT 1 FROM faqcomments WHERE id_comment = 1 AND type = 'news' AND id = 1")));
        $this->assertSame(
            4,
            $db->numRows($db->query("SELECT 1 FROM faqright WHERE name IN ('addnews', 'editnews', 'delnews', 'view_news')")),
        );
        foreach (['faquser_right' => 'user_id = 2', 'faqgroup_right' => 'group_id = 1'] as $table => $holder) {
            $this->assertSame(
                4,
                $db->numRows($db->query(sprintf('SELECT 1 FROM %s WHERE %s AND right_id IN (101, 102, 103, 104)', $table, $holder))),
                $table,
            );
        }
    }

    private function createCommentsTable(): void
    {
        $this->configuration->getDb()->query(
            'CREATE TABLE faqcomments (id_comment INTEGER NOT NULL, id INTEGER NOT NULL, type VARCHAR(10) NOT NULL, usr VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, comment TEXT NOT NULL, datum VARCHAR(64) NOT NULL, helped TEXT NULL, PRIMARY KEY (id_comment))',
        );
    }

    private function insertComment(int $commentId, int $recordId, string $type): void
    {
        $this->configuration->getDb()->query(sprintf(
            "INSERT INTO faqcomments (id_comment, id, type, usr, email, comment, datum) VALUES (%d, %d, '%s', 'u', 'u@example.org', 'c', '1')",
            $commentId,
            $recordId,
            $type,
        ));
    }

    public function testUpDropsTheNewsCategoryTableAfterTheNewsTable(): void
    {
        $this->createCurrentSchema();
        $this->configuration->getDb()->query(self::CREATE_42_NEWS_TABLE);
        $this->createNewsCategoryTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $categoryDrop = $this->positionOfQuery($recorder, 'DROP TABLE faqcategory_news');
        $this->assertGreaterThan($this->positionOfQuery($recorder, 'DROP TABLE faqnews'), $categoryDrop);
        $this->assertSame(array_key_last($recorder->getOperations()) ?? 0, $categoryDrop);

        foreach ($recorder->getOperations() as $operation) {
            $operation->execute();
        }
        $this->assertFalse($this->migrationTableExists($this->configuration, 'faqcategory_news'));
    }

    public function testUpDropsTheNewsCategoryTableEvenWhenTheNewsTableIsGone(): void
    {
        $this->createCurrentSchema(withNewsRights: false);
        $this->createNewsCategoryTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame(['DROP TABLE faqcategory_news'], $this->removals($recorder));
        foreach ($recorder->getOperations() as $operation) {
            $operation->execute();
        }
        $this->assertFalse($this->migrationTableExists($this->configuration, 'faqcategory_news'));
    }

    public function testUpRecordsNothingForTheNewsCategoryTableWhenItDoesNotExist(): void
    {
        $this->createCurrentSchema();
        $this->configuration->getDb()->query(self::CREATE_42_NEWS_TABLE);

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertNotContains('DROP TABLE faqcategory_news', $recorder->getSqlQueries());
    }

    private function createNewsCategoryTable(): void
    {
        $this->configuration->getDb()->query(
            'CREATE TABLE faqcategory_news (category_id INTEGER NOT NULL, news_id INTEGER NOT NULL, PRIMARY KEY (category_id, news_id))',
        );
    }

    /**
     * The index of the SQL operation with this query among all recorded operations; fails when it is missing.
     */
    private function positionOfQuery(OperationRecorder $recorder, string $query): int
    {
        foreach ($recorder->getOperations() as $position => $operation) {
            if ($operation->getType() === 'sql' && ($operation->toArray()['query'] ?? null) === $query) {
                return $position;
            }
        }

        self::fail(sprintf('The query "%s" was not recorded.', $query));
    }

    /**
     * @return list<string> the recorded DELETE and DROP statements
     */
    private function removals(OperationRecorder $recorder): array
    {
        return array_values(array_filter(
            $recorder->getSqlQueries(),
            static fn(string $query): bool => str_starts_with($query, 'DELETE') || str_starts_with($query, 'DROP'),
        ));
    }

    private function migrationTableExists(Configuration $configuration, string $table): bool
    {
        $db = $configuration->getDb();

        return $db->numRows($db->query(sprintf(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '%s'",
            $table,
        ))) > 0;
    }

    /**
     * The rights tables of the current schema, with the four news rights 101 to 104 unless told otherwise.
     */
    private function createCurrentSchema(bool $withNewsRights = true): void
    {
        $this->createRightTables();
        $db = $this->configuration->getDb();
        $db->query('CREATE TABLE faqgroup_right (group_id INTEGER NOT NULL, right_id INTEGER NOT NULL, PRIMARY KEY (group_id, right_id))');
        $db->query('CREATE TABLE faqgroup_right_category (group_id INTEGER NOT NULL, right_id INTEGER NOT NULL, category_id INTEGER NOT NULL, PRIMARY KEY (group_id, right_id, category_id))');
        $db->query('CREATE TABLE faquser_right_language (user_id INTEGER NOT NULL, right_id INTEGER NOT NULL, language VARCHAR(5) NOT NULL, PRIMARY KEY (user_id, right_id, language))');
        $db->query('CREATE TABLE faqgroup_right_language (group_id INTEGER NOT NULL, right_id INTEGER NOT NULL, language VARCHAR(5) NOT NULL, PRIMARY KEY (group_id, right_id, language))');

        if (!$withNewsRights) {
            return;
        }

        foreach (['addnews' => 101, 'editnews' => 102, 'delnews' => 103, 'view_news' => 104] as $name => $rightId) {
            $db->query(sprintf("INSERT INTO faqright (right_id, name, description) VALUES (%d, '%s', '%s')", $rightId, $name, $name));
        }
    }

    public function testTheRecordedPageQueriesApplyToSqlite(): void
    {
        $this->replaceWith42PagesTable();

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $db = $this->configuration->getDb();
        foreach ($this->pageQueries($recorder) as $query) {
            $this->assertNotFalse($db->query($query), $query);
        }

        $this->assertNotFalse($db->query(
            "INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email, active, page_type, published, expires, link, link_title, link_target, allow_comments, legacy_news_id) VALUES (1, 'en', 'T', 't', 'C', '', '', 'y', 'news', '2026-01-01 00:00:00', '2027-01-01 00:00:00', 'https://example.org', 'More', 'blank', 1, 7)",
        ));
        $row = $db->fetchObject($db->query(
            'SELECT page_type, allow_comments, legacy_news_id FROM faqcustompages WHERE id = 1',
        ));
        $this->assertSame('news', $row->page_type);
        $this->assertSame(7, (int) $row->legacy_news_id);

        $this->assertNotFalse($db->query(
            "INSERT INTO faqcustompages (id, lang, page_title, slug, content, author_name, author_email) VALUES (2, 'en', 'T', 'u', 'C', '', '')",
        ));
        $row = $db->fetchObject($db->query(
            'SELECT page_type, allow_comments, published FROM faqcustompages WHERE id = 2',
        ));
        $this->assertSame('page', $row->page_type);
        $this->assertSame(0, (int) $row->allow_comments);
        $this->assertNull($row->published);
    }

    /**
     * @param list<int> $sessionTimes
     */
    private function createSessionTable(array $sessionTimes): void
    {
        $db = $this->configuration->getDb();
        $db->query('CREATE TABLE faqsessions (sid INTEGER PRIMARY KEY, user_id INTEGER, ip VARCHAR(64), time INTEGER)');
        foreach ($sessionTimes as $sid => $time) {
            $db->query(sprintf("INSERT INTO faqsessions (sid, user_id, ip, time) VALUES (%d, 0, '192.168.0.0', %d)", $sid + 1, $time));
        }
    }

    /**
     * The pages table as the installer creates it, with the columns of the page type.
     */
    private function createCurrentPagesTable(): void
    {
        $db = $this->configuration->getDb();
        $db->query(self::CREATE_42_PAGES_TABLE);
        foreach ([
            "page_type VARCHAR(10) NOT NULL DEFAULT 'page'",
            'published TIMESTAMP NULL',
            'expires TIMESTAMP NULL',
            'link VARCHAR(255) NULL',
            'link_title VARCHAR(255) NULL',
            'link_target VARCHAR(255) NULL',
            'allow_comments INTEGER NOT NULL DEFAULT 0',
            'legacy_news_id INTEGER NULL',
        ] as $column) {
            $db->query('ALTER TABLE faqcustompages ADD COLUMN ' . $column);
        }
        $db->query('CREATE INDEX idx_custompages_type ON faqcustompages (page_type, lang)');
    }

    /**
     * @return list<string> the recorded statements that change the pages table
     */
    private function pageQueries(OperationRecorder $recorder): array
    {
        return array_values(array_filter($recorder->getSqlQueries(), static fn(string $query): bool => str_contains(
            $query,
            'faqcustompages',
        )));
    }

    private function replaceWith42PagesTable(): void
    {
        $db = $this->configuration->getDb();
        $db->query('DROP TABLE faqcustompages');
        $db->query(self::CREATE_42_PAGES_TABLE);
    }

    private function createCurrentPluginsTable(): void
    {
        $this->configuration->getDb()->query(self::CREATE_PLUGINS_TABLE);
    }

    private function createCurrentFaqTemplatesTable(): void
    {
        $this->configuration
            ->getDb()
            ->query('CREATE TABLE faqtemplates (id INTEGER NOT NULL, name VARCHAR(255) NOT NULL, content TEXT NOT NULL, PRIMARY KEY (id))');
    }

    /**
     * The tables a granted right is written to; the migration grants the rights for FAQ templates.
     */
    private function createRightTables(): void
    {
        $db = $this->configuration->getDb();
        $db->query('CREATE TABLE faqright (right_id INTEGER NOT NULL, name VARCHAR(50), description TEXT, '
        . 'for_users INTEGER DEFAULT 1, for_groups INTEGER DEFAULT 1, for_sections INTEGER DEFAULT 1, '
        . 'PRIMARY KEY (right_id))');
        $db->query('CREATE TABLE faquser_right (user_id INTEGER NOT NULL, right_id INTEGER NOT NULL, '
        . 'PRIMARY KEY (user_id, right_id))');
        // A right is granted through the permission level of the installation.
        $db->query("INSERT INTO faqconfig (config_name, config_value) VALUES ('security.permLevel', 'basic')");
        $this->configuration->getAll();
    }

    /**
     * The account with the id 1 as the installer creates it, under the given login: the migration
     * reads its login before it grants a right that lets its holder run plugin code.
     */
    private function createAdministrator(string $login): void
    {
        $db = $this->configuration->getDb();
        $db->query('ALTER TABLE faquser ADD COLUMN login VARCHAR(128)');
        $db->query('ALTER TABLE faquser ADD COLUMN account_status VARCHAR(50)');
        $db->query('ALTER TABLE faquser ADD COLUMN is_superadmin INTEGER DEFAULT 0');
        $db->query('ALTER TABLE faquser ADD COLUMN auth_source VARCHAR(100)');
        $db->query('CREATE TABLE faquserdata (user_id INTEGER NOT NULL, last_modified VARCHAR(14), display_name VARCHAR(128), '
        . 'email VARCHAR(128), is_visible INTEGER DEFAULT 0, twofactor_enabled INTEGER DEFAULT 0, secret VARCHAR(128))');
        $db->query(sprintf(
            "INSERT INTO faquser (user_id, login, account_status, is_superadmin, auth_source) VALUES (1, '%s', 'active', 1, 'local')",
            $db->escape($login),
        ));
    }

    private function createCurrentVisitsTable(): void
    {
        $this->configuration
            ->getDb()
            ->query('CREATE TABLE faqvisitsdaily (day VARCHAR(10) NOT NULL, visits INTEGER NOT NULL, PRIMARY KEY (day))');
    }

    private function createCurrentContentGapTables(): void
    {
        $db = $this->configuration->getDb();
        $db->query('CREATE TABLE faqsearches (id INTEGER, lang VARCHAR(5), searchterm VARCHAR(255), '
        . 'searchdate DATETIME, results INTEGER, category_id INTEGER)');
        $db->query('CREATE INDEX idx_faqsearches_results_date ON faqsearches (results, searchdate)');
        $db->query('CREATE TABLE faqrating_feedback (id INTEGER PRIMARY KEY, faq_id INTEGER, lang VARCHAR(5), '
        . 'reason VARCHAR(32), comment TEXT, created TIMESTAMP)');
        $db->query('CREATE INDEX idx_faqrating_feedback_faq ON faqrating_feedback (faq_id, lang)');
    }

    private function createCurrentQueueTables(): void
    {
        $db = $this->configuration->getDb();
        $db->query(
            'CREATE TABLE faqjobs (id INTEGER PRIMARY KEY, queue VARCHAR(100), body TEXT, headers TEXT, '
            . 'available_at TIMESTAMP, delivered_at TIMESTAMP, created TIMESTAMP, attempts INTEGER, '
            . 'priority INTEGER, failed_at TIMESTAMP, last_error TEXT)',
        );
        $db->query('CREATE INDEX idx_faqjobs_failed_at ON faqjobs (failed_at)');
        $db->query('CREATE TABLE faqscheduler_tasks (name VARCHAR(100) PRIMARY KEY, last_run_at INTEGER, '
        . 'last_status VARCHAR(20))');
    }

    private function createCurrentFaqUserTable(): void
    {
        $this->configuration
            ->getDb()
            ->query(
                'CREATE TABLE faquser (user_id INTEGER, remember_me_previous VARCHAR(150), '
                . 'remember_me_rotated INTEGER, remember_me_series VARCHAR(64))',
            );
    }
}
