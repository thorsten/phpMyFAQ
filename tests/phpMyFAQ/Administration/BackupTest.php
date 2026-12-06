<?php

namespace phpMyFAQ\Administration;

use phpMyFAQ\Administration\Backup\BackupExportResult;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Database\DatabaseHelper;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\System;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use SodiumException;
use stdClass;
use ZipArchive;

/**
 * Class BackupTest
 *
 * @package phpMyFAQ
 */
#[AllowMockObjectsWithoutExpectations]
class BackupTest extends TestCase
{
    /** @var Configuration */
    protected Configuration $configuration;

    /** @var DatabaseHelper */
    protected DatabaseHelper $databaseHelper;

    /** @var Backup */
    protected Backup $backup;

    private Configuration $mockConfiguration;
    private DatabaseHelper $mockDatabaseHelper;
    private DatabaseDriver $mockDb;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Database::setTablePrefix('');

        // Mock Configuration class
        $this->mockConfiguration = $this->createStub(Configuration::class);

        // Mock DatabaseHelper class
        $this->mockDatabaseHelper = $this->createMock(DatabaseHelper::class);

        // Mock Database class
        $this->mockDb = $this->createStub(DatabaseDriver::class);

        // Setup Configuration to return mocked database
        $this->mockConfiguration->method('getDb')->willReturn($this->mockDb);
        $this->mockConfiguration->method('getVersion')->willReturn('4.0.0');

        // Create Backup instance
        $this->backup = new Backup($this->mockConfiguration, $this->mockDatabaseHelper);
    }

    /**
     * @throws SodiumException
     */
    public function testCreateBackup(): void
    {
        $tableNames = 'faqconfig faqinstances';
        $backupQueries = $this->backup->generateBackupQueries($tableNames);
        $dataBackup = $this->backup->createBackup(BackupType::BACKUP_TYPE_DATA->value, $backupQueries);
        $this->assertMatchesRegularExpression(
            '/^phpmyfaq-data\.\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}\.sql$/',
            $dataBackup,
        );

        $tableNames = 'faqadminlog faqsessions';
        $backupQueries = $this->backup->generateBackupQueries($tableNames);
        $logsBackup = $this->backup->createBackup(BackupType::BACKUP_TYPE_LOGS->value, $backupQueries);
        $this->assertMatchesRegularExpression(
            '/^phpmyfaq-logs\.\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}\.sql$/',
            $logsBackup,
        );
    }

    /**
     * @throws SodiumException
     */
    public function testVerifyBackup(): void
    {
        // Use the mocked backup instance instead of the original one
        $tableNames = 'faqconfig faqinstances';

        // Mock the generateBackupQueries method
        $this->mockDatabaseHelper
            ->method('buildInsertQueries')
            ->willReturn(['INSERT INTO faqconfig VALUES (1, "test");']);
        $backupQueries = $this->backup->generateBackupQueries($tableNames);

        // Mock createBackup method
        $this->mockDb->method('nextId')->willReturn(1);
        $this->mockDb->method('escape')->willReturnArgument(0);
        $this->mockDb->method('query')->willReturn(true);

        $dataBackup = $this->backup->createBackup(BackupType::BACKUP_TYPE_DATA->value, $backupQueries);

        // Create a mock database result for verification
        $mockResult = new stdClass();
        $mockResult->id = 1;
        $mockResult->filename = $dataBackup;
        $mockResult->authkey = sodium_bin2hex(sodium_crypto_auth_keygen());

        // Generate valid auth code for the backup content
        $authKey = sodium_hex2bin($mockResult->authkey);
        $mockResult->authcode = sodium_bin2hex(sodium_crypto_auth($backupQueries, $authKey));

        // Mock the database calls for verification
        $this->mockDb->method('numRows')->willReturn(1);
        $this->mockDb->method('fetchObject')->willReturn($mockResult);

        $result = $this->backup->verifyBackup($backupQueries, $dataBackup);

        $this->assertTrue($result);
    }

    public function testHeaderAndTableQueriesAddUpToTheFullBackup(): void
    {
        $tableNames = $this->backup->getBackupTableNames(BackupType::BACKUP_TYPE_DATA);

        $assembled = $this->backup->backupHeader($tableNames);
        foreach (explode(' ', $tableNames) as $tableName) {
            if ($tableName === '') {
                continue;
            }

            $assembled .= $this->backup->tableBackupQueries($tableName);
        }

        $this->assertSame($this->backup->generateBackupQueries($tableNames), $assembled);
    }

    public function testBackupHasTheDocumentedLayout(): void
    {
        $this->mockDatabaseHelper
            ->method('buildInsertQueries')
            ->willReturnCallback(static fn(string $query, string $table): array => [
                'INSERT INTO ' . $table . ' VALUES (1);',
                'INSERT INTO ' . $table . ' VALUES (2);',
            ]);

        $expected =
            "-- pmf4.0: t1 t2 \r\n-- DO NOT REMOVE THE FIRST LINE!\r\n-- pmftableprefix: \r\n"
            . "-- DO NOT REMOVE THE LINES ABOVE!\r\n-- Otherwise this backup will be broken."
            . "INSERT INTO t1 VALUES (1);\r\nINSERT INTO t1 VALUES (2);"
            . "INSERT INTO t2 VALUES (1);\r\nINSERT INTO t2 VALUES (2);";

        $this->assertSame($expected, $this->backup->generateBackupQueries('t1 t2 '));
    }

    public function testGenerateBackupQueries(): void
    {
        $tableNames = 'faqconfig faqinstances';
        $queries = $this->backup->generateBackupQueries($tableNames);

        $this->assertStringContainsString('DO NOT REMOVE THE FIRST LINE!', $queries);
    }

    /**
     * @throws SodiumException
     */
    public function testCreateBackupWithTablePrefix(): void
    {
        $this->mockDb->method('nextId')->willReturn(1);
        $this->mockDb->method('escape')->willReturnArgument(0);
        $this->mockDb->method('query')->willReturn(true);

        $result = $this->backup->createBackup('data', 'test backup content');

        $this->assertStringStartsWith('phpmyfaq-data.', $result);
        $this->assertStringEndsWith('.sql', $result);
    }

    /**
     * @throws SodiumException
     */
    public function testCreateBackupWithoutTablePrefix(): void
    {
        $this->mockDb->method('nextId')->willReturn(1);
        $this->mockDb->method('escape')->willReturnArgument(0);
        $this->mockDb->method('query')->willReturn(true);

        $result = $this->backup->createBackup('logs', 'test backup content');

        $this->assertStringStartsWith('phpmyfaq-logs.', $result);
        $this->assertStringEndsWith('.sql', $result);
    }

    /**
     * @throws SodiumException
     */
    public function testCreateBackupEscapesInput(): void
    {
        $this->mockDb->method('nextId')->willReturn(1);
        $this->mockDb
            ->method('escape')
            ->willReturnCallback(function ($input) {
                return str_replace("'", "\\'", $input);
            });
        $this->mockDb->method('query')->willReturn(true);

        $maliciousContent = "'; DROP TABLE users; --";
        $result = $this->backup->createBackup('data', $maliciousContent);

        $this->assertIsString($result);
    }

    /**
     * @throws SodiumException
     */
    public function testDeleteBackupRecordRemovesTheMetadataRowOfTheFile(): void
    {
        $queries = [];
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('query')->willReturnCallback(static function (string $query) use (&$queries): bool {
            $queries[] = $query;

            return true;
        });
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);

        $deleted = new Backup($configuration, $this->mockDatabaseHelper)->deleteBackupRecord('phpmyfaq-data.sql');

        $this->assertTrue($deleted);
        $this->assertSame(["DELETE FROM faqbackup WHERE filename = 'phpmyfaq-data.sql'"], $queries);
    }

    public function testVerifyBackupWithNonExistentFile(): void
    {
        $this->mockDb->method('escape')->willReturnArgument(0);
        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('numRows')->willReturn(0);

        $result = $this->backup->verifyBackup('content', 'nonexistent.sql');

        $this->assertFalse($result);
    }

    /**
     * @throws SodiumException
     */
    public function testVerifyBackupWithValidData(): void
    {
        // Create mock database result
        $mockResult = new stdClass();
        $mockResult->id = 1;
        $mockResult->filename = 'test.sql';
        $mockResult->authkey = sodium_bin2hex(sodium_crypto_auth_keygen());

        // Generate valid auth code
        $content = 'test backup content';
        $authKey = sodium_hex2bin($mockResult->authkey);
        $mockResult->authcode = sodium_bin2hex(sodium_crypto_auth($content, $authKey));

        $this->mockDb->method('escape')->willReturnArgument(0);
        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('numRows')->willReturn(1);
        $this->mockDb->method('fetchObject')->willReturn($mockResult);

        $result = $this->backup->verifyBackup($content, 'test.sql');

        $this->assertTrue($result);
    }

    public function testGenerateBackupQueriesWithEmptyTableNames(): void
    {
        $this->mockDatabaseHelper->method('buildInsertQueries')->willReturn([]);

        $result = $this->backup->generateBackupQueries('');

        $this->assertStringContainsString('DO NOT REMOVE THE FIRST LINE!', $result);
        $this->assertStringContainsString('pmftableprefix:', $result);
    }

    public function testGenerateBackupQueriesWithMultipleTables(): void
    {
        $this->mockDatabaseHelper
            ->method('buildInsertQueries')
            ->willReturn(['INSERT INTO table1 VALUES (1);', 'INSERT INTO table2 VALUES (2);']);

        $result = $this->backup->generateBackupQueries('table1 table2');

        $this->assertStringContainsString('INSERT INTO table1 VALUES (1);', $result);
        $this->assertStringContainsString('INSERT INTO table2 VALUES (2);', $result);
    }

    public function testGenerateBackupQueriesWithSingleTable(): void
    {
        $this->mockDatabaseHelper
            ->method('buildInsertQueries')
            ->willReturn(['INSERT INTO faqconfig VALUES (1, "test");']);

        $result = $this->backup->generateBackupQueries('faqconfig');

        $this->assertStringContainsString('INSERT INTO faqconfig VALUES (1, "test");', $result);
        $this->assertStringContainsString('4.0', $result); // Version should be in header
    }

    /**
     * @throws \Exception
     */
    public function testGetBackupTableNamesForDataBackup(): void
    {
        $mockTables = [
            'faqconfig',
            'faqdata',
            'faqadminlog', // Should be excluded for DATA backup
            'faqsessions', // Should be excluded for DATA backup
            'faqcategories',
        ];

        $this->mockDb->method('getTableNames')->willReturn($mockTables);

        $result = $this->backup->getBackupTableNames(BackupType::BACKUP_TYPE_DATA);

        $this->assertStringContainsString('faqconfig', $result);
        $this->assertStringContainsString('faqdata', $result);
        $this->assertStringContainsString('faqcategories', $result);
        $this->assertStringNotContainsString('faqadminlog', $result);
        $this->assertStringNotContainsString('faqsessions', $result);
    }

    /**
     * Queued jobs would run again after a restore, and restored OAuth tokens and authorization
     * codes would revive revoked or expired access. Clients and scopes are configuration and stay.
     *
     * @throws \Exception
     */
    public function testGetBackupTableNamesForDataBackupLeavesOutJobsAndOauthTokens(): void
    {
        $this->mockDb
            ->method('getTableNames')
            ->willReturn([
                'faqapi_keys',
                'faqjobs',
                'faqoauth_access_tokens',
                'faqoauth_auth_codes',
                'faqoauth_clients',
                'faqoauth_refresh_tokens',
                'faqoauth_scopes',
                'faquser_right_language',
            ]);

        $this->assertSame(
            'faqapi_keys faqoauth_clients faqoauth_scopes faquser_right_language ',
            $this->backup->getBackupTableNames(BackupType::BACKUP_TYPE_DATA),
        );
    }

    /**
     * @throws \Exception
     */
    public function testGetBackupTableNamesForLogsBackup(): void
    {
        $mockTables = [
            'faqconfig',
            'faqdata',
            'faqadminlog', // Should be included for LOGS backup
            'faqsessions', // Should be included for LOGS backup
            'faqcategories',
        ];

        $this->mockDb->method('getTableNames')->willReturn($mockTables);

        $result = $this->backup->getBackupTableNames(BackupType::BACKUP_TYPE_LOGS);

        $this->assertStringContainsString('faqadminlog', $result);
        $this->assertStringContainsString('faqsessions', $result);
        $this->assertStringNotContainsString('faqconfig', $result);
        $this->assertStringNotContainsString('faqdata', $result);
        $this->assertStringNotContainsString('faqcategories', $result);
    }

    /**
     * @throws \Exception
     */
    public function testGetBackupTableNamesWithEmptyTableList(): void
    {
        $this->mockDb->method('getTableNames')->willReturn([]);

        $result = $this->backup->getBackupTableNames(BackupType::BACKUP_TYPE_DATA);

        $this->assertEquals('', $result);
    }

    /**
     * @throws \Exception
     */
    public function testGetBackupTableNamesWithWhitespaceInTableNames(): void
    {
        $mockTables = [
            '  faqconfig  ', // With whitespace
            'faqdata',
            '  faqcategories  ',
        ];

        $this->mockDb->method('getTableNames')->willReturn($mockTables);

        $result = $this->backup->getBackupTableNames(BackupType::BACKUP_TYPE_DATA);

        // Should still include tables despite whitespace
        $this->assertStringContainsString('faqconfig', $result);
        $this->assertStringContainsString('faqdata', $result);
        $this->assertStringContainsString('faqcategories', $result);
    }

    public function testBackupHeaderGeneration(): void
    {
        $this->mockDatabaseHelper->method('buildInsertQueries')->willReturn([]);

        $result = $this->backup->generateBackupQueries('test_table');

        $expectedHeaderElements = [
            'pmf4.0: test_table',
            'DO NOT REMOVE THE FIRST LINE!',
            'pmftableprefix:',
            'DO NOT REMOVE THE LINES ABOVE!',
            'Otherwise this backup will be broken.',
        ];

        foreach ($expectedHeaderElements as $element) {
            $this->assertStringContainsString($element, $result);
        }
    }

    /**
     * @throws SodiumException
     */
    public function testCreateBackupDateFormat(): void
    {
        $this->mockDb->method('nextId')->willReturn(1);
        $this->mockDb->method('escape')->willReturnArgument(0);
        $this->mockDb->method('query')->willReturn(true);

        $result = $this->backup->createBackup('data', 'test content');

        // Check date format: YYYY-MM-DD-HH-MM-SS
        $this->assertMatchesRegularExpression('/phpmyfaq-data\.\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}\.sql/', $result);
    }

    public function testGenerateBackupQueriesIntegration(): void
    {
        // Test full integration with DatabaseHelper
        $mockQueries = [
            'INSERT INTO faqconfig (meta_key, meta_value) VALUES ("main.language", "en");',
            'INSERT INTO faqconfig (meta_key, meta_value) VALUES ("main.currentVersion", "4.0.0");',
        ];

        $this->mockDatabaseHelper->expects($this->exactly(2))->method('buildInsertQueries')->willReturn($mockQueries);

        $result = $this->backup->generateBackupQueries('table1 table2');

        foreach ($mockQueries as $query) {
            $this->assertStringContainsString($query, $result);
        }
    }

    public function testGetLastBackupInfoWithNoBackups(): void
    {
        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('numRows')->willReturn(0);
        $this->mockDb->method('fetchAll')->willReturn([]);

        $result = $this->backup->getLastBackupInfo();

        $this->assertNull($result['lastBackupDate']);
        $this->assertTrue($result['isBackupOlderThan30Days']);
    }

    public function testGetLastBackupInfoWithRecentBackup(): void
    {
        $recentDate = date('Y-m-d H:i:s');
        $mockBackup = (object) [
            'id' => 1,
            'filename' => 'backup.sql',
            'created' => $recentDate,
        ];

        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('numRows')->willReturn(1);
        $this->mockDb->method('fetchAll')->willReturn([$mockBackup]);

        $result = $this->backup->getLastBackupInfo();

        $this->assertEquals($recentDate, $result['lastBackupDate']);
        $this->assertFalse($result['isBackupOlderThan30Days']);
    }

    public function testGetLastBackupInfoWithOldBackup(): void
    {
        $oldDate = date('Y-m-d H:i:s', strtotime('-35 days'));
        $mockBackup = (object) [
            'id' => 1,
            'filename' => 'backup.sql',
            'created' => $oldDate,
        ];

        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('numRows')->willReturn(1);
        $this->mockDb->method('fetchAll')->willReturn([$mockBackup]);

        $result = $this->backup->getLastBackupInfo();

        $this->assertEquals($oldDate, $result['lastBackupDate']);
        $this->assertTrue($result['isBackupOlderThan30Days']);
    }

    public function testGetLastBackupInfoWithInvalidDate(): void
    {
        $mockBackup = (object) [
            'id' => 1,
            'filename' => 'backup.sql',
            'created' => 'invalid-date',
        ];

        $this->mockDb->method('query')->willReturn(true);
        $this->mockDb->method('numRows')->willReturn(1);
        $this->mockDb->method('fetchAll')->willReturn([$mockBackup]);

        $result = $this->backup->getLastBackupInfo();

        $this->assertNull($result['lastBackupDate']);
        $this->assertTrue($result['isBackupOlderThan30Days']);
    }

    public function testParseBackupFile(): void
    {
        $backupFile = PMF_TEST_DIR . '/test-backup.sql';
        $content =
            "-- pmf4.0: faqconfig faqdata\n"
            . "-- DO NOT REMOVE THE FIRST LINE!\n"
            . "-- pmftableprefix: pmf_\n"
            . "-- DO NOT REMOVE THE LINES ABOVE!\n"
            . "INSERT INTO faqconfig VALUES (1, 'test');\n"
            . "INSERT INTO faqdata VALUES (2, 'data');";

        file_put_contents($backupFile, $content);

        $result = $this->backup->parseBackupFile($backupFile, '4.0.0');

        $this->assertTrue($result->versionMatches);
        $this->assertEquals('-- pmf4.0', $result->versionFound);
        $this->assertEquals('-- pmf4.0', $result->versionExpected);
        $this->assertEquals('pmf_', $result->tablePrefix);
        $this->assertGreaterThan(0, count($result->queries));

        unlink($backupFile);
    }

    public function testParseBackupFileWithMultiLineStatement(): void
    {
        $backupFile = PMF_TEST_DIR . '/test-backup-multiline.sql';
        $content =
            "-- pmf4.0: faqconfig\n"
            . "-- DO NOT REMOVE THE FIRST LINE!\n"
            . "-- pmftableprefix: pmf_\n"
            . "INSERT INTO faqconfig VALUES (1, 'line1\n"
            . "line2\n"
            . "line3');";

        file_put_contents($backupFile, $content);

        $result = $this->backup->parseBackupFile($backupFile, '4.0.0');

        // Should have 2 queries: DELETE FROM faqconfig and the INSERT
        $this->assertCount(2, $result->queries);
        $this->assertEquals('DELETE FROM faqconfig', $result->queries[0]);
        $this->assertStringContainsString("line1\nline2\nline3", $result->queries[1]);

        unlink($backupFile);
    }

    public function testParseBackupFileWithHashInData(): void
    {
        $backupFile = PMF_TEST_DIR . '/test-backup-hash.sql';
        $content =
            "-- pmf4.0: faqconfig\n"
            . "-- DO NOT REMOVE THE FIRST LINE!\n"
            . "-- pmftableprefix: pmf_\n"
            . "# This is a MySQL comment\n"
            . "INSERT INTO faqconfig VALUES (1, 'Text with # hash symbol');\n"
            . "INSERT INTO faqconfig VALUES (2, 'C# programming');";

        file_put_contents($backupFile, $content);

        $result = $this->backup->parseBackupFile($backupFile, '4.0.0');

        // Should have 3 queries: DELETE + 2 INSERTs (comment line skipped)
        $this->assertCount(3, $result->queries);
        $this->assertStringContainsString('# hash symbol', $result->queries[1]);
        $this->assertStringContainsString('C#', $result->queries[2]);

        unlink($backupFile);
    }

    public function testParseBackupFileWithEscapedQuotes(): void
    {
        $backupFile = PMF_TEST_DIR . '/test-backup-quotes.sql';
        $content =
            "-- pmf4.0: faqconfig\n"
            . "-- DO NOT REMOVE THE FIRST LINE!\n"
            . "-- pmftableprefix: pmf_\n"
            . "INSERT INTO faqconfig VALUES (1, 'It''s a test');\n"
            . "INSERT INTO faqconfig VALUES (2, 'He said \"hello\"');";

        file_put_contents($backupFile, $content);

        $result = $this->backup->parseBackupFile($backupFile, '4.0.0');

        // Should have 3 queries: DELETE + 2 INSERTs
        $this->assertCount(3, $result->queries);
        $this->assertStringContainsString("It''s a test", $result->queries[1]);

        unlink($backupFile);
    }

    public function testParseBackupFileWithSemicolonInData(): void
    {
        $backupFile = PMF_TEST_DIR . '/test-backup-semicolon.sql';
        $content =
            "-- pmf4.0: faqconfig\n"
            . "-- DO NOT REMOVE THE FIRST LINE!\n"
            . "-- pmftableprefix: pmf_\n"
            . "INSERT INTO faqconfig VALUES (1, 'Text with; semicolon');\n"
            . "INSERT INTO faqconfig VALUES (2, 'normal');";

        file_put_contents($backupFile, $content);

        $result = $this->backup->parseBackupFile($backupFile, '4.0.0');

        // Should have 3 queries: DELETE + 2 INSERTs
        $this->assertCount(3, $result->queries);
        $this->assertStringContainsString('with; semicolon', $result->queries[1]);

        unlink($backupFile);
    }

    public function testParseBackupFileWithVersionMismatch(): void
    {
        $backupFile = PMF_TEST_DIR . '/test-backup-old.sql';
        $content =
            "-- pmf3.2: faqconfig\n"
            . "-- DO NOT REMOVE THE FIRST LINE!\n"
            . "-- pmftableprefix: \n"
            . "INSERT INTO faqconfig VALUES (1, 'test');";

        file_put_contents($backupFile, $content);

        $result = $this->backup->parseBackupFile($backupFile, '4.0.0');

        $this->assertFalse($result->versionMatches);
        $this->assertEquals('-- pmf3.2', $result->versionFound);
        $this->assertEquals('-- pmf4.0', $result->versionExpected);

        unlink($backupFile);
    }

    public function testParseBackupFileWithNonExistentFile(): void
    {
        $this->expectException(\phpMyFAQ\Core\Exception::class);
        $this->expectExceptionMessage('Cannot open backup file');

        // Suppress expected fopen warning
        @$this->backup->parseBackupFile('/nonexistent/file.sql', '4.0.0');
    }

    public function testParseBackupFileWithEmptyFile(): void
    {
        $backupFile = PMF_TEST_DIR . '/empty-backup.sql';
        file_put_contents($backupFile, '');

        $this->expectException(\phpMyFAQ\Core\Exception::class);
        $this->expectExceptionMessage('Empty backup file');

        try {
            $this->backup->parseBackupFile($backupFile, '4.0.0');
        } finally {
            unlink($backupFile);
        }
    }

    public function testExecuteBackupQueries(): void
    {
        $queries = [];

        $result = $this->backup->executeBackupQueries($queries, 'pmf_');

        $this->assertEquals(0, $result->queriesOk);
        $this->assertEquals(0, $result->queriesFailed);
    }

    public function testExecuteBackupQueriesWithFailures(): void
    {
        // Mock the database to simulate query failures
        $mockDb = $this->createMock(DatabaseDriver::class);
        $mockDb->method('query')->willReturn(false);
        $mockDb->method('error')->willReturn('Mocked SQL error');

        $mockConfig = $this->createStub(Configuration::class);
        $mockConfig->method('getDb')->willReturn($mockDb);

        $databaseHelper = new DatabaseHelper($mockConfig);
        $backup = new Backup($mockConfig, $databaseHelper);

        $queries = ['SELECT 1', 'SELECT 2'];
        $result = $backup->executeBackupQueries($queries, 'pmf_');

        // All queries should fail with mocked error
        $this->assertEquals(0, $result->queriesOk);
        $this->assertEquals(2, $result->queriesFailed);
        $this->assertNotNull($result->lastErrorQuery);
        $this->assertEquals('Mocked SQL error', $result->lastErrorReason);
    }

    public function testExecuteBackupQueriesWithEmptyArray(): void
    {
        $result = $this->backup->executeBackupQueries([], 'pmf_');

        $this->assertEquals(0, $result->queriesOk);
        $this->assertEquals(0, $result->queriesFailed);
    }

    public function testExecuteBackupQueriesWithDifferentTablePrefix(): void
    {
        // Mock database to return success for queries
        $mockDb = $this->createMock(DatabaseDriver::class);
        $mockDb->method('query')->willReturn(true);

        $mockConfig = $this->createStub(Configuration::class);
        $mockConfig->method('getDb')->willReturn($mockDb);

        $databaseHelper = new DatabaseHelper($mockConfig);
        $backup = new Backup($mockConfig, $databaseHelper);

        $queries = ['SELECT 1'];
        $result = $backup->executeBackupQueries($queries, 'old_prefix_');

        // Query should execute successfully with mocked database
        $this->assertEquals(1, $result->queriesOk);
        $this->assertEquals(0, $result->queriesFailed);
    }

    /**
     * @throws SodiumException
     */
    public function testExportForDataBackup(): void
    {
        $mockTables = ['faqconfig', 'faqdata'];
        $mockQueries = ['INSERT INTO faqconfig VALUES (1);'];

        $this->mockDb->method('getTableNames')->willReturn($mockTables);
        $this->mockDb->method('nextId')->willReturn(1);
        $this->mockDb->method('escape')->willReturnArgument(0);
        $this->mockDb->method('query')->willReturn(true);

        $this->mockDatabaseHelper->method('buildInsertQueries')->willReturn($mockQueries);

        $result = $this->backup->export(BackupType::BACKUP_TYPE_DATA);

        $this->assertInstanceOf(BackupExportResult::class, $result);
        $this->assertStringContainsString('phpmyfaq-data', $result->fileName);
        $this->assertStringContainsString('pmf4.0', $result->content);
        $this->assertStringContainsString('DO NOT REMOVE', $result->content);
    }

    /**
     * @throws SodiumException
     */
    public function testExportForLogsBackup(): void
    {
        $mockTables = ['faqadminlog', 'faqsessions'];
        $mockQueries = ['INSERT INTO faqadminlog VALUES (1);'];

        $this->mockDb->method('getTableNames')->willReturn($mockTables);
        $this->mockDb->method('nextId')->willReturn(1);
        $this->mockDb->method('escape')->willReturnArgument(0);
        $this->mockDb->method('query')->willReturn(true);

        $this->mockDatabaseHelper->method('buildInsertQueries')->willReturn($mockQueries);

        $result = $this->backup->export(BackupType::BACKUP_TYPE_LOGS);

        $this->assertInstanceOf(BackupExportResult::class, $result);
        $this->assertStringContainsString('phpmyfaq-logs', $result->fileName);
    }

    /**
     * @throws SodiumException
     */
    public function testExportForContentBackupThrowsException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('To be implemented');

        $this->mockDb->method('getTableNames')->willReturn([]);

        $this->backup->export(BackupType::BACKUP_TYPE_CONTENT);
    }

    /**
     * The content archive must never be created inside the document root, where it would be
     * publicly downloadable without authentication.
     *
     * @throws \Exception
     */
    public function testCreateContentFolderBackupIsCreatedOutsideOfDocumentRoot(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZIP extension is not available.');
        }

        $zipFile = $this->backup->createContentFolderBackup();

        try {
            $this->assertFileExists($zipFile);
            $this->assertStringStartsWith(realpath(sys_get_temp_dir()), realpath($zipFile));
            $this->assertStringStartsNotWith(realpath(PMF_ROOT_DIR), realpath($zipFile));
            $this->assertFileDoesNotExist(PMF_ROOT_DIR . DIRECTORY_SEPARATOR . 'content.zip');

            $zipArchive = new ZipArchive();
            $this->assertTrue($zipArchive->open($zipFile));
            $zipArchive->close();
        } finally {
            unlink($zipFile);
        }
    }

    public function testGetLastBackupInfoTreatsRepositoryFailureAsOutdated(): void
    {
        $this->mockDb->method('query')->willThrowException(new \RuntimeException('database gone'));

        $result = $this->backup->getLastBackupInfo();

        $this->assertNull($result['lastBackupDate']);
        $this->assertTrue($result['isBackupOlderThan30Days']);
    }

    /**
     * A dangling symlink is a leaf without a real path; the backup must skip it instead of failing.
     *
     * @throws \Exception
     */
    public function testCreateContentFolderBackupSkipsEntriesWithoutRealPath(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZIP extension is not available.');
        }

        $danglingLink = PMF_CONTENT_DIR . '/dangling-link-' . uniqid('', true);
        if (!@symlink(PMF_CONTENT_DIR . '/does-not-exist', $danglingLink)) {
            $this->markTestSkipped('Symlinks are not supported here.');
        }

        try {
            $zipFile = $this->backup->createContentFolderBackup();
        } finally {
            unlink($danglingLink);
        }

        try {
            $zipArchive = new ZipArchive();
            $this->assertTrue($zipArchive->open($zipFile));
            $this->assertFalse($zipArchive->locateName(basename($danglingLink)));
            $zipArchive->close();
        } finally {
            unlink($zipFile);
        }
    }

    public function testParseBackupFileSkipsEmptyTableNamesAndBlankLines(): void
    {
        $backupFile = PMF_TEST_DIR . '/test-backup-blank-lines.sql';
        $content =
            "-- pmf4.0: faqconfig  faqinstances \n"
            . "-- DO NOT REMOVE THE FIRST LINE!\n"
            . "-- pmftableprefix: \n"
            . "\n"
            . "INSERT INTO faqconfig VALUES (1, 'test');\n"
            . "   \n";

        file_put_contents($backupFile, $content);

        try {
            $result = $this->backup->parseBackupFile($backupFile, '4.0.0');
        } finally {
            unlink($backupFile);
        }

        $this->assertSame(
            ['DELETE FROM faqconfig', 'DELETE FROM faqinstances', "INSERT INTO faqconfig VALUES (1, 'test')"],
            $result->queries,
        );
    }

    public function testParseBackupFileKeepsAnUnterminatedTrailingStatement(): void
    {
        $backupFile = PMF_TEST_DIR . '/test-backup-unterminated.sql';
        $content =
            "-- pmf4.0: faqconfig\n"
            . "-- DO NOT REMOVE THE FIRST LINE!\n"
            . "-- pmftableprefix: \n"
            . "INSERT INTO faqconfig VALUES (1, 'test');\n"
            . "INSERT INTO faqconfig VALUES (2, 'no semicolon')";

        file_put_contents($backupFile, $content);

        try {
            $result = $this->backup->parseBackupFile($backupFile, '4.0.0');
        } finally {
            unlink($backupFile);
        }

        $this->assertCount(3, $result->queries);
        $this->assertSame("INSERT INTO faqconfig VALUES (2, 'no semicolon')", $result->queries[2]);
    }

    public function testParseBackupFileHandlesBackslashEscapedQuotes(): void
    {
        $backupFile = PMF_TEST_DIR . '/test-backup-backslash-quotes.sql';
        $content =
            "-- pmf4.0: faqconfig\n"
            . "-- DO NOT REMOVE THE FIRST LINE!\n"
            . "-- pmftableprefix: \n"
            . "INSERT INTO faqconfig VALUES (1, 'it\\'s; escaped');\n"
            . "INSERT INTO faqconfig VALUES (2, 'plain');";

        file_put_contents($backupFile, $content);

        // Only MySQL and MariaDB escape with backslashes
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($this->createStub(\phpMyFAQ\Database\Mysqli::class));
        $backup = new Backup($configuration, $this->mockDatabaseHelper);

        try {
            $result = $backup->parseBackupFile($backupFile, '4.0.0');
        } finally {
            unlink($backupFile);
        }

        $this->assertCount(3, $result->queries);
        $this->assertSame("INSERT INTO faqconfig VALUES (1, 'it\\'s; escaped')", $result->queries[1]);
        $this->assertSame("INSERT INTO faqconfig VALUES (2, 'plain')", $result->queries[2]);
    }

    /**
     * @return string[]
     */
    private function parseBackupContent(Backup $backup, string $content): array
    {
        $backupFile = (string) tempnam(sys_get_temp_dir(), 'pmf-backup-');
        file_put_contents($backupFile, $content);

        try {
            return $backup->parseBackupFile($backupFile, '4.0.0')->queries;
        } finally {
            unlink($backupFile);
        }
    }

    public function testParseBackupFileKeepsCommentLikeAndBlankLinesInsideAStringLiteral(): void
    {
        $insert = "INSERT INTO faqdata VALUES (1, 'First line\n\n# Heading\n-- not a comment\n   \nlast; line')";

        $queries = $this->parseBackupContent(
            $this->backup,
            "-- pmf4.0: faqdata\n-- pmftableprefix: \n"
            . $insert
            . ";\n# a comment\n\nINSERT INTO faqdata VALUES (2, 'plain');\n",
        );

        $this->assertSame(['DELETE FROM faqdata', $insert, "INSERT INTO faqdata VALUES (2, 'plain')"], $queries);
    }

    public function testParseBackupFileTreatsATrailingBackslashAsDataOutsideMySql(): void
    {
        // PostgreSQL, SQLite and SQL Server only double the quote: the backslash is the last character
        $queries = $this->parseBackupContent(
            $this->backup,
            "-- pmf4.0: faqconfig\n-- pmftableprefix: \n"
            . "INSERT INTO faqconfig VALUES (1, 'C:\\temp\\');\n"
            . "INSERT INTO faqconfig VALUES (2, 'plain');\n",
        );

        $this->assertSame(
            [
                'DELETE FROM faqconfig',
                "INSERT INTO faqconfig VALUES (1, 'C:\\temp\\')",
                "INSERT INTO faqconfig VALUES (2, 'plain')",
            ],
            $queries,
        );
    }

    public function testParseBackupFileCountsConsecutiveBackslashesOnMySql(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($this->createStub(\phpMyFAQ\Database\PdoMysql::class));
        $backup = new Backup($configuration, $this->mockDatabaseHelper);

        // An escaped backslash in front of the closing quote, and an escaped quote after one
        $queries = $this->parseBackupContent(
            $backup,
            "-- pmf4.0: faqconfig\n-- pmftableprefix: \n"
            . "INSERT INTO faqconfig VALUES (1, 'C:\\\\temp\\\\');\n"
            . "INSERT INTO faqconfig VALUES (2, 'a\\\\\\'; b');\n",
        );

        $this->assertSame(
            [
                'DELETE FROM faqconfig',
                "INSERT INTO faqconfig VALUES (1, 'C:\\\\temp\\\\')",
                "INSERT INTO faqconfig VALUES (2, 'a\\\\\\'; b')",
            ],
            $queries,
        );
    }
}
