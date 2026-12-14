<?php

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Versions;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Records the schema migrations that branch on the database dialect without touching the
 * database, for every supported dialect, and pins the statement each dialect receives.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass(Migration323::class)]
#[CoversClass(Migration400Alpha2::class)]
#[CoversClass(Migration400Alpha3::class)]
#[CoversClass(Migration400Beta2::class)]
#[CoversClass(Migration405::class)]
#[CoversClass(Migration430Dev::class)]
#[UsesNamespace('phpMyFAQ')]
final class MigrationVersionsDialectsTest extends TestCase
{
    private const array DIALECTS = [
        'mysqli',
        'pdo_mysql',
        'pgsql',
        'pdo_pgsql',
        'sqlite3',
        'pdo_sqlite',
        'sqlsrv',
        'pdo_sqlsrv',
    ];

    private mixed $previousDatabaseType = null;

    private string $previousTablePrefix = '';

    protected function setUp(): void
    {
        $this->previousDatabaseType = new ReflectionProperty(Database::class, 'dbType')->getValue();
        $this->previousTablePrefix = Database::getTablePrefix();
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Database::class, 'dbType')->setValue(null, $this->previousDatabaseType);
        Database::setTablePrefix($this->previousTablePrefix);
    }

    /**
     * Expected fragments per migration and dialect family.
     *
     * @return iterable<string, array{class-string, string, list<string>}>
     */
    public static function dialectStatementProvider(): iterable
    {
        $expectations = [
            Migration323::class => [
                'mysql' => ['ALTER TABLE pmf_faquser CHANGE ip ip VARCHAR(64)'],
                'pgsql' => ['ALTER TABLE pmf_faquser ALTER COLUMN ip TYPE VARCHAR(64)'],
                'sqlite' => [
                    'CREATE TABLE pmf_faquser_new',
                    'INSERT INTO pmf_faquser_new SELECT * FROM pmf_faquser',
                    'ALTER TABLE pmf_faquser_new RENAME TO pmf_faquser',
                ],
                'sqlsrv' => ['ALTER TABLE pmf_faquser ALTER COLUMN ip VARCHAR(64)'],
            ],
            Migration400Alpha2::class => [
                'mysql' => ['CREATE TABLE IF NOT EXISTS pmf_faqforms', 'form_id INT(1) NOT NULL'],
                'pgsql' => ['pmf_faqforms'],
                'sqlite' => ['pmf_faqforms'],
                'sqlsrv' => ['CREATE TABLE pmf_faqforms', 'input_type NVARCHAR(1000) NOT NULL'],
            ],
            Migration400Alpha3::class => [
                'mysql' => ['CREATE TABLE IF NOT EXISTS pmf_faqseo', 'ENGINE = InnoDB'],
                'pgsql' => ['pmf_faqseo'],
                'sqlite' => ['CREATE TABLE IF NOT EXISTS pmf_faqseo'],
                'sqlsrv' => ['CREATE TABLE pmf_faqseo', 'DEFAULT GETDATE()'],
            ],
            Migration400Beta2::class => [
                'mysql' => ['ALTER TABLE pmf_faquser ADD webauthnkeys TEXT NULL DEFAULT NULL'],
                'pgsql' => ['ALTER TABLE pmf_faquser ADD COLUMN IF NOT EXISTS webauthnkeys TEXT NULL DEFAULT NULL'],
                'sqlite' => ['ALTER TABLE pmf_faquser ADD COLUMN webauthnkeys TEXT NULL DEFAULT NULL'],
                'sqlsrv' => ['ALTER TABLE pmf_faquser ADD webauthnkeys TEXT NULL DEFAULT NULL'],
            ],
            Migration405::class => [
                'mysql' => ['ALTER TABLE pmf_faqforms CHANGE input_label input_label VARCHAR(500) NOT NULL'],
                'pgsql' => [
                    'ALTER TABLE pmf_faqforms ALTER COLUMN input_label TYPE VARCHAR(500)',
                    'ALTER COLUMN input_label SET NOT NULL',
                ],
                'sqlite' => ['ALTER TABLE pmf_faqforms RENAME TO pmf_faqforms_old', 'DROP TABLE pmf_faqforms_old'],
                'sqlsrv' => ['ALTER TABLE pmf_faqforms ALTER COLUMN input_label NVARCHAR(500) NOT NULL'],
            ],
            Migration430Dev::class => [
                'mysql' => [
                    'ALTER TABLE pmf_faqjobs ADD COLUMN attempts INT NOT NULL DEFAULT 0',
                    'ALTER TABLE pmf_faqjobs ADD COLUMN failed_at TIMESTAMP NULL',
                    'ALTER TABLE pmf_faqjobs ADD COLUMN last_error TEXT NULL',
                    'CREATE INDEX idx_faqjobs_failed_at ON pmf_faqjobs (failed_at)',
                    'CREATE TABLE IF NOT EXISTS pmf_faqscheduler_tasks (name VARCHAR(100) NOT NULL',
                    'last_run_at INT NULL',
                ],
                'pgsql' => [
                    'ALTER TABLE pmf_faqjobs ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE pmf_faqjobs ADD COLUMN failed_at TIMESTAMP NULL',
                    'ALTER TABLE pmf_faqjobs ADD COLUMN last_error TEXT NULL',
                    'CREATE INDEX IF NOT EXISTS idx_faqjobs_failed_at_pmf_ ON pmf_faqjobs (failed_at)',
                    'CREATE TABLE IF NOT EXISTS pmf_faqscheduler_tasks (name VARCHAR(100) NOT NULL',
                    'last_run_at INTEGER NULL',
                ],
                'sqlite' => [
                    'ALTER TABLE pmf_faqjobs ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE pmf_faqjobs ADD COLUMN failed_at TIMESTAMP NULL',
                    'CREATE INDEX IF NOT EXISTS idx_faqjobs_failed_at_pmf_ ON pmf_faqjobs (failed_at)',
                    'CREATE TABLE IF NOT EXISTS pmf_faqscheduler_tasks (name VARCHAR(100) NOT NULL',
                    'last_run_at INTEGER NULL',
                ],
                'sqlsrv' => [
                    'ALTER TABLE pmf_faqjobs ADD attempts INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE pmf_faqjobs ADD failed_at DATETIME NULL',
                    'ALTER TABLE pmf_faqjobs ADD last_error NVARCHAR(MAX) NULL',
                    "name = 'idx_faqjobs_failed_at' AND object_id = OBJECT_ID('pmf_faqjobs')",
                    'CREATE INDEX idx_faqjobs_failed_at ON pmf_faqjobs (failed_at)',
                    'CREATE TABLE pmf_faqscheduler_tasks (name NVARCHAR(100) NOT NULL',
                    'last_run_at INTEGER NULL',
                ],
            ],
        ];

        foreach ($expectations as $migration => $byFamily) {
            foreach (self::DIALECTS as $dialect) {
                $family = match (true) {
                    str_contains($dialect, 'mysql') => 'mysql',
                    str_contains($dialect, 'pgsql') => 'pgsql',
                    str_contains($dialect, 'sqlite') => 'sqlite',
                    default => 'sqlsrv',
                };

                yield substr($migration, strrpos($migration, '\\') + 1) . ' on ' . $dialect => [
                    $migration,
                    $dialect,
                    $byFamily[$family],
                ];
            }
        }
    }

    /**
     * @param class-string $migrationClass
     * @param list<string> $expectedFragments
     */
    #[DataProvider('dialectStatementProvider')]
    public function testEveryDialectReceivesItsOwnStatements(
        string $migrationClass,
        string $dialect,
        array $expectedFragments,
    ): void {
        new ReflectionProperty(Database::class, 'dbType')->setValue(null, $dialect);
        Database::setTablePrefix('pmf_');

        $configuration = $this->createStub(Configuration::class);
        $recorder = new OperationRecorder($configuration);
        new $migrationClass($configuration)->up($recorder);

        $queries = $recorder->getSqlQueries();
        $this->assertNotEmpty($queries);
        $joined = implode("\n", $queries);

        foreach ($expectedFragments as $fragment) {
            $this->assertStringContainsString($fragment, $joined, $migrationClass . ' on ' . $dialect);
        }

        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression(
                '/(?<![\w.])faq(?!_id\b)[a-z_]+/',
                $query,
                'Every table is addressed with the prefix: ' . $query,
            );
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dialectProvider(): iterable
    {
        foreach (self::DIALECTS as $dialect) {
            yield $dialect => [$dialect];
        }
    }

    #[DataProvider('dialectProvider')]
    public function testMigration430DevRecreatesASchedulerTableWithATimestampRunTime(string $dialect): void
    {
        new ReflectionProperty(Database::class, 'dbType')->setValue(null, $dialect);
        Database::setTablePrefix('pmf_');

        $issued = [];
        $driver = $this->createStub(DatabaseDriver::class);
        $driver
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$issued): string {
                $issued[] = $query;

                return $query;
            });
        // Every column and index exists, but last_run_at is not an integer column.
        $driver->method('numRows')->willReturnCallback(static fn(mixed $result): int => str_contains(
            strtolower((string) $result),
            "like '%int%'",
        )
                ? 0
                : 1);
        $driver->method('fetchObject')->willReturn((object) ['idx_count' => 1]);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($driver);
        $configuration->method('get')->willReturn('set');

        $recorder = new OperationRecorder($configuration);
        new Migration430Dev($configuration)->up($recorder);

        $queries = $recorder->getSqlQueries();
        // The stub reports every table as existing, the session table, the news tables and a news comment of an older
        // installation included
        $this->assertCount(6, $queries);
        $this->assertSame('DROP TABLE pmf_faqsessions', $queries[2]);
        $this->assertSame(
            ["DELETE FROM pmf_faqcomments WHERE type = 'news'", 'DROP TABLE pmf_faqnews', 'DROP TABLE pmf_faqcategory_news'],
            array_slice(array_values($queries), -3),
        );
        $this->assertSame('DROP TABLE pmf_faqscheduler_tasks', $queries[0]);
        $this->assertStringContainsString('pmf_faqscheduler_tasks', $queries[1]);
        $this->assertMatchesRegularExpression('/last_run_at INT(EGER)? NULL/', $queries[1]);

        $probes = array_values(array_filter($issued, static fn(string $query): bool => str_contains(
            $query,
            "'last_run_at'",
        )));
        $this->assertCount(1, $probes);
        $this->assertStringContainsString('pmf_faqscheduler_tasks', $probes[0]);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function pageTypeColumnProvider(): iterable
    {
        yield 'mysql' => [
            'pdo_mysql',
            [
                "ALTER TABLE pmf_faqcustompages ADD COLUMN page_type VARCHAR(10) NOT NULL DEFAULT 'page'",
                'ALTER TABLE pmf_faqcustompages ADD COLUMN published TIMESTAMP NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN expires TIMESTAMP NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link_title VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link_target VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN allow_comments TINYINT(1) NOT NULL DEFAULT 0',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN legacy_news_id INT NULL',
                'CREATE INDEX idx_custompages_type ON pmf_faqcustompages (page_type, lang)',
            ],
        ];
        yield 'mysqli' => [
            'mysqli',
            [
                "ALTER TABLE pmf_faqcustompages ADD COLUMN page_type VARCHAR(10) NOT NULL DEFAULT 'page'",
                'ALTER TABLE pmf_faqcustompages ADD COLUMN published TIMESTAMP NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN expires TIMESTAMP NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link_title VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link_target VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN allow_comments TINYINT(1) NOT NULL DEFAULT 0',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN legacy_news_id INT NULL',
                'CREATE INDEX idx_custompages_type ON pmf_faqcustompages (page_type, lang)',
            ],
        ];
        yield 'pgsql' => [
            'pdo_pgsql',
            [
                "ALTER TABLE pmf_faqcustompages ADD COLUMN page_type VARCHAR(10) NOT NULL DEFAULT 'page'",
                'ALTER TABLE pmf_faqcustompages ADD COLUMN published TIMESTAMP NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN expires TIMESTAMP NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link_title VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link_target VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN allow_comments SMALLINT NOT NULL DEFAULT 0',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN legacy_news_id INTEGER NULL',
                'CREATE INDEX IF NOT EXISTS idx_custompages_type_pmf_ ON pmf_faqcustompages (page_type, lang)',
            ],
        ];
        yield 'sqlite' => [
            'pdo_sqlite',
            [
                "ALTER TABLE pmf_faqcustompages ADD COLUMN page_type VARCHAR(10) NOT NULL DEFAULT 'page'",
                'ALTER TABLE pmf_faqcustompages ADD COLUMN published TIMESTAMP NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN expires TIMESTAMP NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link_title VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN link_target VARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN allow_comments INTEGER NOT NULL DEFAULT 0',
                'ALTER TABLE pmf_faqcustompages ADD COLUMN legacy_news_id INTEGER NULL',
                'CREATE INDEX IF NOT EXISTS idx_custompages_type_pmf_ ON pmf_faqcustompages (page_type, lang)',
            ],
        ];
        yield 'sqlsrv' => [
            'pdo_sqlsrv',
            [
                "ALTER TABLE pmf_faqcustompages ADD page_type NVARCHAR(10) NOT NULL DEFAULT 'page'",
                'ALTER TABLE pmf_faqcustompages ADD published DATETIME NULL',
                'ALTER TABLE pmf_faqcustompages ADD expires DATETIME NULL',
                'ALTER TABLE pmf_faqcustompages ADD link NVARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD link_title NVARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD link_target NVARCHAR(255) NULL',
                'ALTER TABLE pmf_faqcustompages ADD allow_comments TINYINT NOT NULL DEFAULT 0',
                'ALTER TABLE pmf_faqcustompages ADD legacy_news_id INTEGER NULL',
                "IF NOT EXISTS (SELECT * FROM sys.indexes WHERE name = 'idx_custompages_type' AND object_id = OBJECT_ID('pmf_faqcustompages')) CREATE INDEX idx_custompages_type ON pmf_faqcustompages (page_type, lang)",
            ],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('pageTypeColumnProvider')]
    public function testMigration430DevAddsThePageTypeColumnsOnEveryDialect(string $dialect, array $expected): void
    {
        new ReflectionProperty(Database::class, 'dbType')->setValue(null, $dialect);
        Database::setTablePrefix('pmf_');

        $driver = $this->createStub(DatabaseDriver::class);
        $driver->method('escape')->willReturnArgument(0);
        $driver->method('query')->willReturnArgument(0);
        // Every table exists, but the pages table has none of the new columns and no index
        $driver->method('numRows')->willReturnCallback(static fn(mixed $result): int => str_contains(
            (string) $result,
            'faqcustompages',
        )
                ? 0
                : 1);
        $driver
            ->method('fetchObject')
            ->willReturnCallback(static fn(mixed $result): object => (object) [
                'idx_count' => str_contains((string) $result, 'faqcustompages') ? 0 : 1,
            ]);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($driver);
        $configuration->method('get')->willReturn('set');

        $recorder = new OperationRecorder($configuration);
        new Migration430Dev($configuration)->up($recorder);

        $queries = array_values(array_filter($recorder->getSqlQueries(), static fn(string $query): bool => str_contains(
            $query,
            'faqcustompages',
        )));
        $this->assertSame($expected, $queries);
        foreach ($queries as $query) {
            $this->assertStringNotContainsString('NULL NULL', $query);
        }
    }
}
