<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use DateTimeImmutable;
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
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Environment;
use phpMyFAQ\Plugin\PluginDiscovery;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\System;
use phpMyFAQ\Translation;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseRestorer::class)]
#[UsesClass(SqlStatementReader::class)]
#[UsesClass(BackupManifest::class)]
#[UsesClass(BackupId::class)]
#[UsesClass(InsertStatement::class)]
#[UsesClass(DatabaseFamily::class)]
#[UsesClass(TableKeys::class)]
#[UsesClass(BackupException::class)]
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
final class DatabaseRestorerTest extends TestCase
{
    use TestDatabaseTrait;

    private const string ENGINE_QUERY = 'SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES '
        . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('resta')";

    private Configuration $configuration;

    private RecordingDriver $recordingDriver;

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();
        $db = $this->configuration->getDb();
        $db->query('CREATE TABLE resta (id INTEGER NOT NULL, body TEXT NULL, PRIMARY KEY (id))');
        $db->query('CREATE TABLE restb (id INTEGER NOT NULL, PRIMARY KEY (id))');
        $db->query("INSERT INTO resta (id, body) VALUES (1, 'old')");
        $db->query('INSERT INTO restb (id) VALUES (9)');
    }

    private function restorer(): DatabaseRestorer
    {
        return new DatabaseRestorer($this->configuration, DatabaseFamily::Sqlite, new TableKeys([], []));
    }

    /**
     * @param list<string> $tables
     * @param int|null $statements the statement count of the manifest; by default the INSERT lines of $sql
     */
    private function restore(string $sql, array $tables, string $prefix = '', ?int $statements = null): int
    {
        $manifest = new BackupManifest(
            BackupId::fromString('20261208-133005-0a1b2c3d'),
            new DateTimeImmutable('2026-12-08T13:30:05+00:00'),
            '4.3.0',
            '4.3.0',
            DatabaseFamily::Sqlite,
            $prefix,
            $tables,
            $statements ?? preg_match_all('/^INSERT INTO /m', $sql),
            false,
            [],
        );

        return $this->restorer()->restore($this->dump($sql), $manifest);
    }

    /**
     * Restores into a server that is not there: the driver records the statements.
     *
     * @param array<string, list<array<string, mixed>>> $answers
     */
    private function restoreWithRecordingDriver(
        DatabaseFamily $family,
        bool $backslashEscapes,
        array $answers,
        string $sql = '',
    ): RecordingDriver {
        $driver = new RecordingDriver($answers);
        $this->recordingDriver = $driver;
        $this->configuration->setDatabase($driver);
        $manifest = new BackupManifest(
            BackupId::fromString('20261208-133005-0a1b2c3d'),
            new DateTimeImmutable('2026-12-08T13:30:05+00:00'),
            '4.3.0',
            '4.3.0',
            $family,
            '',
            ['resta'],
            preg_match_all('/^INSERT INTO /m', $sql),
            $backslashEscapes,
            [],
        );

        new DatabaseRestorer($this->configuration, $family, new TableKeys([], []))->restore($this->dump($sql), $manifest);

        return $driver;
    }

    /** @return resource */
    private function dump(string $sql): mixed
    {
        $stream = fopen('php://memory', 'rb+');
        fwrite($stream, $sql);
        rewind($stream);

        return $stream;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query('SELECT * FROM ' . $table . ' ORDER BY id');
        $rows = [];
        while (($row = $db->fetchArray($result)) !== false && $row !== null && $row !== []) {
            $rows[] = array_filter($row, is_string(...), ARRAY_FILTER_USE_KEY);
        }

        return $rows;
    }

    public function testTheTablesOfTheManifestAreReplacedByTheDump(): void
    {
        $dump = "-- Table: resta\nINSERT INTO resta (id,body) VALUES (5,'new');\nINSERT INTO resta (id,body) VALUES (6,NULL);\n-- Table: restb\n";

        $inserted = $this->restore($dump, ['resta', 'restb']);

        $this->assertSame(2, $inserted);
        $this->assertEquals([['id' => 5, 'body' => 'new'], ['id' => 6, 'body' => null]], $this->rows('resta'));
        $this->assertSame([], $this->rows('restb'));
    }

    public function testAFailingStatementRollsEverythingBack(): void
    {
        $dump = "INSERT INTO resta (id,body) VALUES (5,'new');\nINSERT INTO resta (id,body) VALUES (5,'duplicate key');\n";

        try {
            $this->restore($dump, ['resta', 'restb']);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('rolled back', $exception->getMessage());
        }

        $this->assertEquals([['id' => 1, 'body' => 'old']], $this->rows('resta'));
        $this->assertEquals([['id' => 9]], $this->rows('restb'));
    }

    public function testAnythingButAnInsertIntoAManifestTableIsRefusedAndRolledBack(): void
    {
        $statements = [
            'DROP TABLE resta;',
            "UPDATE resta SET body = 'x';",
            'INSERT INTO faquser (user_id) VALUES (99);',
            "INSERT INTO resta (id,body) VALUES (5,'a'); DELETE FROM restb;",
            "INSERT INTO resta (id) VALUES (1) -- '\n; DELETE FROM restb; -- '",
            'INSERT INTO resta (id,body) VALUES (1,"\'"); DELETE FROM restb; -- \'',
            'INSERT INTO resta (id) SELECT id FROM restb',
            "INSERT INTO resta (id) EXEC('DELETE FROM restb')",
            "INSERT INTO resta (id,body) VALUES (1,lower('X'))",
            'INSERT INTO resta (id) VALUES (1) ON CONFLICT DO NOTHING',
        ];

        foreach ($statements as $statement) {
            try {
                $this->restore($statement . "\n", ['resta', 'restb']);
                $this->fail('Expected a BackupException for: ' . $statement);
            } catch (BackupException) {
                $this->assertEquals([['id' => 1, 'body' => 'old']], $this->rows('resta'), $statement);
                $this->assertEquals([['id' => 9]], $this->rows('restb'), $statement);
            }
        }
    }

    public function testADifferentTablePrefixIsAlignedWithoutTouchingTheData(): void
    {
        $db = $this->configuration->getDb();
        $db->query('CREATE TABLE new_resta (id INTEGER NOT NULL, body TEXT NULL, PRIMARY KEY (id))');
        $dump = "INSERT INTO old_resta (id,body) VALUES (1,'INSERT INTO old_resta stays old_resta');\n";

        Database::setTablePrefix('new_');
        try {
            $this->restore($dump, ['old_resta'], 'old_');
        } finally {
            Database::setTablePrefix('');
        }

        $this->assertEquals(
            [['id' => 1, 'body' => 'INSERT INTO old_resta stays old_resta']],
            $this->rows('new_resta'),
        );
        $this->assertEquals([['id' => 1, 'body' => 'old']], $this->rows('resta'));
    }

    public function testAnEmptyDumpEmptiesTheTables(): void
    {
        $this->assertSame(0, $this->restore('', ['resta', 'restb']));
        $this->assertSame([], $this->rows('resta'));
        $this->assertSame([], $this->rows('restb'));
    }

    public function testADumpWithFewerStatementsThanTheManifestIsRolledBack(): void
    {
        $dump = "INSERT INTO resta (id,body) VALUES (5,'new');\n";

        try {
            $this->restore($dump, ['resta', 'restb'], statements: 2);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('2 statements', $exception->getMessage());
            $this->assertStringContainsString('1', $exception->getMessage());
            $this->assertStringContainsString('rolled back', $exception->getMessage());
        }

        $this->assertEquals([['id' => 1, 'body' => 'old']], $this->rows('resta'));
        $this->assertEquals([['id' => 9]], $this->rows('restb'));
    }

    public function testPostgresqlPinsStandardConformingStringsInsideTheTransaction(): void
    {
        $driver = $this->restoreWithRecordingDriver(DatabaseFamily::Pgsql, false, []);

        $this->assertSame(
            ['BEGIN', 'SET LOCAL standard_conforming_strings = on', 'DELETE FROM resta', 'COMMIT'],
            $driver->queries,
        );
    }

    public function testTheMysqlSessionIsSwitchedToTheBackslashEscapesOfTheDump(): void
    {
        $driver = $this->restoreWithRecordingDriver(DatabaseFamily::Mysql, true, [
            'SELECT @@SESSION.sql_mode' => [['mode' => 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES']],
        ]);

        $this->assertSame(
            [
                self::ENGINE_QUERY,
                'START TRANSACTION',
                'SELECT @@SESSION.sql_mode',
                "SET SESSION sql_mode = 'STRICT_TRANS_TABLES'",
                'DELETE FROM resta',
                'COMMIT',
            ],
            $driver->queries,
        );
    }

    public function testTheMysqlSessionIsSwitchedToADumpWithoutBackslashEscapes(): void
    {
        $driver = $this->restoreWithRecordingDriver(DatabaseFamily::Mysql, false, [
            'SELECT @@SESSION.sql_mode' => [['mode' => 'STRICT_TRANS_TABLES']],
        ]);

        $this->assertContains("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES'", $driver->queries);
    }

    public function testAMariaDbModeNameWithDigitsIsAccepted(): void
    {
        $driver = $this->restoreWithRecordingDriver(DatabaseFamily::Mysql, false, [
            'SELECT @@SESSION.sql_mode' => [['mode' => 'MYSQL40,DB2']],
        ]);

        $this->assertContains("SET SESSION sql_mode = 'MYSQL40,DB2,NO_BACKSLASH_ESCAPES'", $driver->queries);
    }

    public function testAMysqlSessionThatMatchesTheDumpIsLeftAlone(): void
    {
        $driver = $this->restoreWithRecordingDriver(DatabaseFamily::Mysql, true, [
            'SELECT @@SESSION.sql_mode' => [['mode' => 'STRICT_TRANS_TABLES']],
        ]);

        $this->assertSame(
            [self::ENGINE_QUERY, 'START TRANSACTION', 'SELECT @@SESSION.sql_mode', 'DELETE FROM resta', 'COMMIT'],
            $driver->queries,
        );
    }

    public function testTheStatementsAreReadWithTheBackslashEscapesOfTheDump(): void
    {
        $sql = "INSERT INTO resta (id,body) VALUES (1,'it\\'s');\n";
        $answers = ['SELECT @@SESSION.sql_mode' => [['mode' => '']]];

        $driver = $this->restoreWithRecordingDriver(DatabaseFamily::Mysql, true, $answers, $sql);
        $this->assertContains("INSERT INTO resta (id,body) VALUES (1,'it\\'s')", $driver->queries);

        $this->expectException(BackupException::class);
        $this->restoreWithRecordingDriver(DatabaseFamily::Mysql, false, $answers, $sql);
    }

    public function testAMysqlTableThatCannotBeRolledBackIsRefusedBeforeTheTransaction(): void
    {
        try {
            $this->restoreWithRecordingDriver(DatabaseFamily::Mysql, true, [
                'SELECT TABLE_NAME' => [['table_name' => 'resta', 'engine' => 'MyISAM']],
            ]);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('resta', $exception->getMessage());
            $this->assertStringContainsString('ALTER TABLE resta ENGINE=InnoDB', $exception->getMessage());
        }

        $this->assertSame([self::ENGINE_QUERY], $this->recordingDriver->queries);
    }

    public function testInnodbTablesAreRestored(): void
    {
        $driver = $this->restoreWithRecordingDriver(DatabaseFamily::Mysql, true, [
            'SELECT TABLE_NAME' => [['table_name' => 'resta', 'engine' => 'InnoDB']],
            'SELECT @@SESSION.sql_mode' => [['mode' => '']],
        ]);

        $this->assertContains('COMMIT', $driver->queries);
    }

    public function testATableThatDoesNotCarryTheSourcePrefixIsRefused(): void
    {
        $this->expectException(BackupException::class);
        $this->restore('', ['resta'], 'old_');
    }

    public function testAPostgresqlSequenceIsRaisedButNeverLowered(): void
    {
        $driver = new RecordingDriver();
        $this->recordingDriver = $driver;
        $this->configuration->setDatabase($driver);
        $manifest = new BackupManifest(
            BackupId::fromString('20261208-133005-0a1b2c3d'),
            new DateTimeImmutable('2026-12-08T13:30:05+00:00'),
            '4.3.0',
            '4.3.0',
            DatabaseFamily::Pgsql,
            '',
            ['resta'],
            0,
            false,
            [],
        );

        new DatabaseRestorer($this->configuration, DatabaseFamily::Pgsql, new TableKeys([], ['resta' => 'id']))->restore(
            $this->dump(''),
            $manifest,
        );

        // setval() survives a rollback: with GREATEST the old rows that a failed restore leaves are still covered.
        $this->assertContains(
            "SELECT setval(pg_get_serial_sequence('resta', 'id'), GREATEST(COALESCE((SELECT MAX(id) FROM resta), 1), "
            . "pg_sequence_last_value(pg_get_serial_sequence('resta', 'id')::regclass)))",
            $driver->queries,
        );
    }

    /**
     * A SQLite driver that throws on chosen statements and, with $fake, answers every other statement
     * that is not listed in $instead with a harmless SELECT, so a MySQL session can be played on SQLite.
     */
    private function scriptedDriver(): Sqlite3
    {
        return new class extends Sqlite3 {
            /** @var list<string> */
            public array $throwOn = [];

            /** @var array<string, string> */
            public array $instead = [];

            public bool $fake = false;

            /** @var list<string> */
            public array $seen = [];

            public function query(string $query, int $offset = 0, int $rowcount = 0): \SQLite3Result|bool
            {
                $this->seen[] = $query;
                foreach ($this->throwOn as $prefix) {
                    if (str_starts_with($query, $prefix)) {
                        throw new \RuntimeException('boom');
                    }
                }

                foreach ($this->instead as $prefix => $sql) {
                    if (str_starts_with($query, $prefix)) {
                        return parent::query($sql);
                    }
                }

                return parent::query($this->fake ? 'SELECT 1' : $query);
            }
        };
    }

    /**
     * @param list<string> $tables
     */
    private function restoreInto(
        DatabaseDriver $driver,
        DatabaseFamily $family,
        TableKeys $keys,
        array $tables,
        string $sql = '',
    ): int {
        $this->configuration->setDatabase($driver instanceof Sqlite3 ? $this->connectToTestDatabaseCopy($driver) : $driver);
        $manifest = new BackupManifest(
            BackupId::fromString('20261208-133005-0a1b2c3d'),
            new DateTimeImmutable('2026-12-08T13:30:05+00:00'),
            '4.3.0',
            '4.3.0',
            $family,
            '',
            $tables,
            preg_match_all('/^INSERT INTO /m', $sql),
            false,
            [],
        );

        return new DatabaseRestorer($this->configuration, $family, $keys)->restore($this->dump($sql), $manifest);
    }

    public function testAThrowingEngineCheckRefusesTheRestore(): void
    {
        $driver = $this->scriptedDriver();
        $driver->throwOn = ['SELECT TABLE_NAME'];

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('the storage engines of the tables cannot be read: boom');
        $this->restoreInto($driver, DatabaseFamily::Mysql, new TableKeys([], []), ['resta']);
    }

    public function testAFailingEngineCheckRefusesTheRestore(): void
    {
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('Nothing was restored: the storage engines of the tables cannot be read');
        $this->restoreInto($this->scriptedDriver(), DatabaseFamily::Mysql, new TableKeys([], []), ['resta']);
    }

    public function testASessionModeThatCannotBeQueriedRollsTheRestoreBack(): void
    {
        $driver = $this->scriptedDriver();
        $driver->fake = true;
        $driver->instead = ['SELECT TABLE_NAME' => "SELECT 'resta' AS table_name, 'InnoDB' AS engine"];
        $driver->throwOn = ['SELECT @@SESSION'];

        try {
            $this->restoreInto($driver, DatabaseFamily::Mysql, new TableKeys([], []), ['resta']);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('boom. Statement: SELECT @@SESSION.sql_mode', $exception->getMessage());
        }

        $this->assertContains('ROLLBACK', $driver->seen);
    }

    public function testASessionModeThatIsNoTextIsRefused(): void
    {
        $driver = $this->scriptedDriver();
        $driver->fake = true;
        $driver->instead = [
            'SELECT TABLE_NAME' => "SELECT 'resta' AS table_name, 'InnoDB' AS engine",
            'SELECT @@SESSION' => "SELECT 'STRICT;DROP TABLE x' AS sql_mode",
        ];

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('the SQL mode of the session cannot be read');
        $this->restoreInto($driver, DatabaseFamily::Mysql, new TableKeys([], []), ['resta']);
    }

    public function testSqlServerSwitchesIdentityInsertForOneTableAtATime(): void
    {
        $driver = new RecordingDriver();
        $sql = "INSERT INTO resta (id,body) VALUES (1,'a');\nINSERT INTO resta (id,body) VALUES (2,'b');\n"
            . "INSERT INTO restb (id) VALUES (3);\n";

        $inserted = $this->restoreInto($driver, DatabaseFamily::Sqlsrv, new TableKeys([], ['resta' => 'id']), [
            'resta',
            'restb',
        ], $sql);

        $this->assertSame(3, $inserted);
        $this->assertSame(
            ['SET IDENTITY_INSERT resta ON', 'SET IDENTITY_INSERT resta OFF'],
            array_values(array_filter(
                $driver->queries,
                static fn(string $query): bool => str_starts_with($query, 'SET IDENTITY_INSERT'),
            )),
        );
        $this->assertSame('COMMIT', end($driver->queries));
    }

    public function testAFailedRollbackDoesNotHideTheFailureThatCausedIt(): void
    {
        $driver = $this->scriptedDriver();
        $driver->throwOn = ['DELETE FROM resta', 'ROLLBACK'];

        try {
            $this->restoreInto($driver, DatabaseFamily::Sqlite, new TableKeys([], []), ['resta']);
            $this->fail('Expected a BackupException.');
        } catch (BackupException $exception) {
            $this->assertStringContainsString('a statement failed: boom. Statement: DELETE FROM resta', $exception->getMessage());
        }

        $this->assertContains('ROLLBACK', $driver->seen);
    }
}
