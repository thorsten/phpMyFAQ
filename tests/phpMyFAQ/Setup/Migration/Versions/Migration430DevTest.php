<?php

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Versions;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use PHPUnit\Framework\TestCase;

class Migration430DevTest extends TestCase
{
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
            ],
            $added,
        );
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

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([], $recorder->getSqlQueries());
    }

    public function testUpAddsTheFeedbackIndexToAnExistingTableWithoutIt(): void
    {
        $this->createCurrentQueueTables();
        $this->createCurrentFaqUserTable();
        $this->createCurrentContentGapTables();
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
