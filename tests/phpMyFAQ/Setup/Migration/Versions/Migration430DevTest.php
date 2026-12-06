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
        $this->configuration
            ->getDb()
            ->query(
                'CREATE TABLE faquser (user_id INTEGER, remember_me_previous VARCHAR(150), '
                . 'remember_me_rotated INTEGER, remember_me_series VARCHAR(64))',
            );

        $recorder = new OperationRecorder($this->configuration);
        $this->migration->up($recorder);

        $this->assertSame([], $recorder->getSqlQueries());
    }

    public function testRecordedQueriesApplyToSqlite(): void
    {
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
}
