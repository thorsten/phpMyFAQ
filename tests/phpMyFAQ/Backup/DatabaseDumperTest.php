<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use phpMyFAQ\Configuration;
use phpMyFAQ\Configuration\ConfigurationRepository;
use phpMyFAQ\Configuration\LayoutSettings;
use phpMyFAQ\Configuration\LdapSettings;
use phpMyFAQ\Configuration\MailSettings;
use phpMyFAQ\Configuration\SearchSettings;
use phpMyFAQ\Configuration\SecuritySettings;
use phpMyFAQ\Configuration\Storage\ConfigurationStorageSettings;
use phpMyFAQ\Configuration\Storage\ConfigurationStorageSettingsResolver;
use phpMyFAQ\Configuration\Storage\DatabaseConfigurationStore;
use phpMyFAQ\Configuration\Storage\FilesystemConfigurationCache;
use phpMyFAQ\Configuration\Storage\HybridConfigurationStore;
use phpMyFAQ\Configuration\UrlSettings;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseHelper;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Environment;
use phpMyFAQ\Plugin\PluginDiscovery;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\System;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseDumper::class)]
#[UsesClass(TableKeys::class)]
#[UsesClass(BackupPart::class)]
#[UsesClass(DatabaseFamily::class)]
#[CoversClass(DatabaseDump::class)]
#[UsesClass(GzipWriter::class)]
#[UsesClass(BackupException::class)]
#[UsesClass(DatabaseHelper::class)]
#[UsesClass(Configuration::class)]
#[UsesClass(ConfigurationRepository::class)]
#[UsesClass(LayoutSettings::class)]
#[UsesClass(LdapSettings::class)]
#[UsesClass(MailSettings::class)]
#[UsesClass(SearchSettings::class)]
#[UsesClass(SecuritySettings::class)]
#[UsesClass(ConfigurationStorageSettings::class)]
#[UsesClass(ConfigurationStorageSettingsResolver::class)]
#[UsesClass(DatabaseConfigurationStore::class)]
#[UsesClass(FilesystemConfigurationCache::class)]
#[UsesClass(HybridConfigurationStore::class)]
#[UsesClass(UrlSettings::class)]
#[UsesClass(Database::class)]
#[UsesClass(Sqlite3::class)]
#[UsesClass(Environment::class)]
#[UsesClass(PluginDiscovery::class)]
#[UsesClass(PluginManager::class)]
#[UsesClass(\phpMyFAQ\Plugin\NonThrowingLogger::class)]
#[UsesClass(System::class)]
#[UsesClass(Translation::class)]
final class DatabaseDumperTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private string $file;

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'pmf-dump-');
        $db = $this->configuration->getDb();
        $db->query(
            'CREATE TABLE dumptest (id INTEGER NOT NULL, lang VARCHAR(5) NOT NULL, body TEXT NULL, PRIMARY KEY (id, lang))',
        );
        $db->query('CREATE TABLE dumpnokey (name VARCHAR(20) NULL)');
        $db->query('CREATE TABLE dumpsingle (code VARCHAR(10) NOT NULL, PRIMARY KEY (code))');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    private function dumper(int $pageSize = 1000): DatabaseDumper
    {
        return new DatabaseDumper(
            $this->configuration,
            new DatabaseHelper($this->configuration),
            new TableKeys(['dumptest' => ['id', 'lang'], 'dumpsingle' => ['code']], []),
            DatabaseFamily::Sqlite,
            $pageSize,
        );
    }

    /** @return list<string> */
    private function lines(): array
    {
        return explode("\n", rtrim((string) file_get_contents('compress.zlib://' . $this->file), "\n"));
    }

    private function insert(int $id, string $lang, ?string $body): void
    {
        $db = $this->configuration->getDb();
        $db->query(sprintf(
            "INSERT INTO dumptest (id, lang, body) VALUES (%d, '%s', %s)",
            $id,
            $lang,
            $body === null ? 'NULL' : "'" . $db->escape($body) . "'",
        ));
    }

    public function testRowsAreWrittenInPrimaryKeyOrderAcrossPages(): void
    {
        foreach ([5, 3, 1, 4, 2] as $id) {
            $this->insert($id, 'en', 'row ' . $id);
        }

        $part = $this->dumper(pageSize: 2)->dump(['dumptest'], $this->file)->part;

        $this->assertSame('database.sql.gz', $part->name);
        $this->assertTrue($part->matches($this->file));
        $this->assertSame(
            [
                '-- Table: dumptest',
                "INSERT INTO dumptest (id,lang,body) VALUES (1,'en','row 1');",
                "INSERT INTO dumptest (id,lang,body) VALUES (2,'en','row 2');",
                "INSERT INTO dumptest (id,lang,body) VALUES (3,'en','row 3');",
                "INSERT INTO dumptest (id,lang,body) VALUES (4,'en','row 4');",
                "INSERT INTO dumptest (id,lang,body) VALUES (5,'en','row 5');",
            ],
            $this->lines(),
        );
    }

    public function testATableWithASingleKeyIsPagedWithoutGapsOrDuplicates(): void
    {
        // Digits in a text key: compared as text, '10' sorts before '9'.
        $codes = ['9', '10', "o'brien", 'a', 'b', 'c', '00123'];
        $db = $this->configuration->getDb();
        foreach ($codes as $code) {
            $db->query(sprintf("INSERT INTO dumpsingle (code) VALUES ('%s')", $db->escape($code)));
        }

        $this->dumper(pageSize: 2)->dump(['dumpsingle'], $this->file);

        $sorted = $codes;
        sort($sorted, SORT_STRING);
        $helper = new DatabaseHelper($this->configuration);
        $expected = array_map(
            static fn(string $code): string => $helper->buildInsertQuery(['code' => $code], 'dumpsingle'),
            $sorted,
        );
        $this->assertSame(['-- Table: dumpsingle', ...$expected], $this->lines());
    }

    public function testATableWithACompositeKeyIsPagedWithoutGapsOrDuplicates(): void
    {
        foreach ([[2, 'en'], [1, 'en'], [1, 'de'], [2, 'de'], [3, 'fr'], [1, 'fr'], [2, 'zh']] as [$id, $lang]) {
            $this->insert($id, $lang, null);
        }

        $this->dumper(pageSize: 2)->dump(['dumptest'], $this->file);

        $this->assertSame(
            [
                '-- Table: dumptest',
                "INSERT INTO dumptest (id,lang,body) VALUES (1,'de',NULL);",
                "INSERT INTO dumptest (id,lang,body) VALUES (1,'en',NULL);",
                "INSERT INTO dumptest (id,lang,body) VALUES (1,'fr',NULL);",
                "INSERT INTO dumptest (id,lang,body) VALUES (2,'de',NULL);",
                "INSERT INTO dumptest (id,lang,body) VALUES (2,'en',NULL);",
                "INSERT INTO dumptest (id,lang,body) VALUES (2,'zh',NULL);",
                "INSERT INTO dumptest (id,lang,body) VALUES (3,'fr',NULL);",
            ],
            $this->lines(),
        );
    }

    public function testARowInsertedBetweenTwoPagesDoesNotDuplicateARow(): void
    {
        $driver = new class extends Sqlite3 {
            private int $pages = 0;

            public function query(string $query, int $offset = 0, int $rowcount = 0): \SQLite3Result|bool
            {
                if (str_starts_with($query, 'SELECT * FROM dumptest') && ++$this->pages === 2) {
                    // Another request adds a row in front of the page that was just read.
                    parent::query("INSERT INTO dumptest (id, lang, body) VALUES (1, 'en', 'late')");
                }

                return parent::query($query, $offset, $rowcount);
            }
        };
        $this->configuration->setDatabase($this->connectToTestDatabaseCopy($driver));
        $driver->query(
            'CREATE TABLE dumptest (id INTEGER NOT NULL, lang VARCHAR(5) NOT NULL, body TEXT NULL, PRIMARY KEY (id, lang))',
        );
        foreach ([2, 3, 4, 5] as $id) {
            $this->insert($id, 'en', null);
        }

        $this->dumper(pageSize: 2)->dump(['dumptest'], $this->file);

        $lines = $this->lines();
        $this->assertSame(array_unique($lines), $lines);
        foreach ([2, 3, 4, 5] as $id) {
            $this->assertContains(sprintf("INSERT INTO dumptest (id,lang,body) VALUES (%d,'en',NULL);", $id), $lines);
        }
    }

    public function testTheNextPageStartsAfterTheKeyOfTheLastRowWithoutARowValueComparison(): void
    {
        $driver = new RecordingDriver([
            'SELECT * FROM dumptest ORDER BY' => [
                ['id' => 1, 'lang' => 'de', 'body' => null],
                ['id' => 2, 'lang' => "e'n", 'body' => null],
            ],
        ]);
        $this->configuration->setDatabase($driver);
        $dumper = new DatabaseDumper(
            $this->configuration,
            new DatabaseHelper($this->configuration),
            new TableKeys(['dumptest' => ['id', 'lang']], []),
            DatabaseFamily::Sqlsrv,
            pageSize: 2,
        );

        $this->assertSame(2, $dumper->dump(['dumptest'], $this->file)->statements);
        $this->assertSame(
            [
                'SELECT * FROM dumptest ORDER BY id, lang',
                "SELECT * FROM dumptest WHERE ((id > '2') OR (id = '2' AND lang > 'e''n')) ORDER BY id, lang",
            ],
            $driver->queries,
        );
    }

    public function testARowCountThatIsAMultipleOfThePageSizeIsNotDuplicated(): void
    {
        foreach ([1, 2, 3, 4] as $id) {
            $this->insert($id, 'en', null);
        }

        $this->dumper(pageSize: 2)->dump(['dumptest'], $this->file);

        $this->assertCount(5, $this->lines());
    }

    public function testEmptyTablesAndAnEmptyTableListGiveAValidDump(): void
    {
        $this->dumper()->dump(['dumptest', 'dumpnokey'], $this->file);
        $this->assertSame(['-- Table: dumptest', '-- Table: dumpnokey'], $this->lines());

        $part = $this->dumper()->dump([], $this->file)->part;
        $this->assertSame('', file_get_contents('compress.zlib://' . $this->file));
        $this->assertTrue($part->matches($this->file));
    }

    public function testATableWithoutAPrimaryKeyIsReadInOnePass(): void
    {
        $db = $this->configuration->getDb();
        $db->query("INSERT INTO dumpnokey (name) VALUES ('a')");
        $db->query("INSERT INTO dumpnokey (name) VALUES ('b')");
        $db->query("INSERT INTO dumpnokey (name) VALUES ('c')");

        $this->dumper(pageSize: 2)->dump(['dumpnokey'], $this->file);

        $this->assertCount(4, $this->lines());
    }

    public function testAwkwardValuesAreWrittenAsTheDatabaseEscapesThem(): void
    {
        $long = str_repeat('ä€𝄞', 30_000);
        $this->insert(1, 'en', "it's;\n-- not a comment\n# neither");
        $this->insert(2, 'en', 'ends with a backslash\\');
        $this->insert(3, 'en', $long);
        $this->insert(4, 'en', null);
        $this->insert(5, 'en', '00123');

        $this->dumper()->dump(['dumptest'], $this->file);
        $dump = (string) file_get_contents('compress.zlib://' . $this->file);

        $this->assertStringContainsString("VALUES (1,'en','it''s;\n-- not a comment\n# neither');", $dump);
        $this->assertStringContainsString("VALUES (2,'en','ends with a backslash\\');", $dump);
        $this->assertStringContainsString("'" . $long . "'", $dump);
        $this->assertStringContainsString("VALUES (4,'en',NULL);", $dump);
        $this->assertStringContainsString("VALUES (5,'en','00123');", $dump);
    }

    public function testTheTableListLeavesOutTransientTables(): void
    {
        $tables = $this->dumper()->tables();

        $this->assertContains('faqconfig', $tables);
        $this->assertContains('faqadminlog', $tables);
        $this->assertNotContains('faqjobs', $tables);
        $this->assertNotContains('faqscheduler_tasks', $tables);
        $this->assertNotContains('faqoauth_access_tokens', $tables);
    }

    public function testTheDumpCountsItsStatements(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->insert($id, 'en', null);
        }

        $dump = $this->dumper(pageSize: 2)->dump(['dumptest', 'dumpnokey'], $this->file);

        $this->assertSame(3, $dump->statements);
        $this->assertTrue($dump->part->matches($this->file));
    }

    public function testADiskThatFillsUpFailsTheDump(): void
    {
        foreach (range(1, 20) as $id) {
            $this->insert($id, 'en', bin2hex(random_bytes(2000)));
        }

        FullDiskStream::register(capacity: 1000);
        try {
            $this->dumper()->dump(['dumptest'], FullDiskStream::PROTOCOL . '://dump');
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('disk full', $exception->getMessage());
            $this->assertStringContainsString(FullDiskStream::PROTOCOL . '://dump', $exception->getMessage());
        } finally {
            FullDiskStream::unregister();
        }
    }

    public function testAFailedFlushFailsTheDump(): void
    {
        $this->insert(1, 'en', 'row');

        FullDiskStream::register(capacity: 1_000_000, flushFails: true);
        try {
            $this->dumper()->dump(['dumptest'], FullDiskStream::PROTOCOL . '://dump');
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString(FullDiskStream::PROTOCOL . '://dump', $exception->getMessage());
        } finally {
            FullDiskStream::unregister();
        }
    }

    /**
     * @param array<string, list<array<string, mixed>>> $answers
     * @return array{DatabaseDump, list<string>}
     */
    private function dumpWithRecordingDriver(DatabaseFamily $family, array $answers): array
    {
        $driver = new RecordingDriver($answers);
        $this->configuration->setDatabase($driver);
        $dumper = new DatabaseDumper($this->configuration, new DatabaseHelper($this->configuration), new TableKeys([], []), $family);

        return [$dumper->dump([], $this->file), $driver->queries];
    }

    public function testPostgresqlDumpsWithStandardConformingStrings(): void
    {
        [$dump, $queries] = $this->dumpWithRecordingDriver(DatabaseFamily::Pgsql, []);

        $this->assertFalse($dump->backslashEscapes);
        $this->assertSame(['SET standard_conforming_strings = on'], $queries);
    }

    public function testMysqlRecordsTheBackslashEscapesOfTheSession(): void
    {
        [$withEscapes] = $this->dumpWithRecordingDriver(DatabaseFamily::Mysql, [
            'SELECT @@SESSION.sql_mode' => [['mode' => 'STRICT_TRANS_TABLES']],
        ]);
        [$withoutEscapes] = $this->dumpWithRecordingDriver(DatabaseFamily::Mysql, [
            'SELECT @@SESSION.sql_mode' => [['mode' => 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES']],
        ]);

        $this->assertTrue($withEscapes->backslashEscapes);
        $this->assertFalse($withoutEscapes->backslashEscapes);
    }

    public function testSqliteDumpsWithoutBackslashEscapes(): void
    {
        $this->assertFalse($this->dumper()->dump([], $this->file)->backslashEscapes);
    }

    public function testAMissingTableStopsTheDump(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('no_such_table');
        $this->dumper()->dump(['no_such_table'], $this->file);
    }

    public function testTheTableListSkipsNamesThatAreNoIdentifiers(): void
    {
        $driver = new class extends Sqlite3 {
            public function getTableNames(string $prefix = ''): array
            {
                return [' faqconfig ', 'faq config; DROP', 'faqjobs'];
            }
        };
        $this->configuration->setDatabase($this->connectToTestDatabaseCopy($driver));

        $this->assertSame(['faqconfig'], $this->dumper()->tables());
    }

    public function testAnUnreadableSessionModeStopsTheMysqlDump(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('the SQL mode of the session cannot be read');
        $this->dumpWithRecordingDriver(DatabaseFamily::Mysql, []);
    }

    public function testAThrowingSessionStatementStopsTheDump(): void
    {
        $driver = new class extends Sqlite3 {
            public function query(string $query, int $offset = 0, int $rowcount = 0): \SQLite3Result|bool
            {
                throw new \RuntimeException('server gone away');
            }
        };
        $this->configuration->setDatabase($this->connectToTestDatabaseCopy($driver));
        $dumper = new DatabaseDumper(
            $this->configuration,
            new DatabaseHelper($this->configuration),
            new TableKeys([], []),
            DatabaseFamily::Pgsql,
        );

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('server gone away. Statement: SET standard_conforming_strings = on');
        $dumper->dump([], $this->file);
    }

    public function testAFailingSessionStatementStopsTheDump(): void
    {
        $driver = new class extends Sqlite3 {
            public function query(string $query, int $offset = 0, int $rowcount = 0): \SQLite3Result|bool
            {
                return false;
            }
        };
        $this->configuration->setDatabase($this->connectToTestDatabaseCopy($driver));
        $dumper = new DatabaseDumper(
            $this->configuration,
            new DatabaseHelper($this->configuration),
            new TableKeys([], []),
            DatabaseFamily::Pgsql,
        );

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('The database session cannot be prepared for the dump');
        $dumper->dump([], $this->file);
    }

    public function testAThrowingTableQueryNamesTheTable(): void
    {
        $driver = new class extends Sqlite3 {
            public function query(string $query, int $offset = 0, int $rowcount = 0): \SQLite3Result|bool
            {
                throw new \RuntimeException('lock timeout');
            }
        };
        $this->configuration->setDatabase($this->connectToTestDatabaseCopy($driver));

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('The table dumptest cannot be read: lock timeout');
        $this->dumper()->dump(['dumptest'], $this->file);
    }

    public function testARowWithoutAKeyColumnStopsThePaging(): void
    {
        $driver = new RecordingDriver([
            'SELECT * FROM dumptest ORDER BY' => [['id' => 1, 'body' => null]],
        ]);
        $this->configuration->setDatabase($driver);
        $dumper = new DatabaseDumper(
            $this->configuration,
            new DatabaseHelper($this->configuration),
            new TableKeys(['dumptest' => ['id', 'lang']], []),
            DatabaseFamily::Sqlsrv,
            pageSize: 1,
        );

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('the key column lang is missing.');
        $dumper->dump(['dumptest'], $this->file);
    }
}
