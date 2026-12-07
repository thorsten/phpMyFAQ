<?php

declare(strict_types=1);

namespace phpMyFAQ\Instance\Database;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class Sqlite3Test extends TestCase
{
    private Configuration $configuration;
    private DatabaseDriver $dbMock;
    private Sqlite3 $sqlite3;

    /**
     * @throws \PHPUnit\Framework\MockObject\Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->dbMock = $this->createMock(DatabaseDriver::class);
        $this->configuration = $this->createStub(Configuration::class);
        $this->configuration->method('getDb')->willReturn($this->dbMock);
        $this->sqlite3 = new Sqlite3($this->configuration);
    }

    public function testImplementsDriverInterface(): void
    {
        $this->assertInstanceOf(DriverInterface::class, $this->sqlite3);
    }

    public function testCreateTablesWithoutPrefixSucceeds(): void
    {
        $executedQueries = [];
        $this->dbMock
            ->method('query')
            ->willReturnCallback(function (string $query) use (&$executedQueries) {
                $executedQueries[] = $query;
                return true;
            });

        $result = $this->sqlite3->createTables();

        $this->assertTrue($result);
        $this->assertNotEmpty($executedQueries);
        $this->assertStringContainsString('CREATE TABLE faqadminlog', $executedQueries[0]);
    }

    public function testCreateTablesWithPrefixAppliesPrefix(): void
    {
        $executedQueries = [];
        $this->dbMock
            ->method('query')
            ->willReturnCallback(function (string $query) use (&$executedQueries) {
                $executedQueries[] = $query;
                return true;
            });

        $result = $this->sqlite3->createTables('pmf_');

        $this->assertTrue($result);

        foreach ($executedQueries as $query) {
            $this->assertMatchesRegularExpression('/pmf_faq/', $query);
        }
    }

    public function testCreateTablesIgnoresSchemaParameter(): void
    {
        $executedQueries = [];
        $this->dbMock
            ->method('query')
            ->willReturnCallback(function (string $query) use (&$executedQueries) {
                $executedQueries[] = $query;
                return true;
            });

        $result = $this->sqlite3->createTables('', 'some_schema');

        $this->assertTrue($result);
        foreach ($executedQueries as $query) {
            $this->assertStringNotContainsString('some_schema', $query);
            $this->assertStringNotContainsString('CREATE SCHEMA', $query);
        }
    }

    public function testCreateTablesReturnsFalseOnQueryFailure(): void
    {
        $this->dbMock->method('query')->willReturn(false);

        $result = $this->sqlite3->createTables();

        $this->assertFalse($result);
    }

    public function testCreateTablesStopsOnFirstFailure(): void
    {
        $queryCount = 0;
        $this->dbMock
            ->method('query')
            ->willReturnCallback(function () use (&$queryCount) {
                $queryCount++;
                return false;
            });

        $this->sqlite3->createTables();

        $this->assertSame(1, $queryCount);
    }

    public function testCreateTablesReturnsFalseOnMidwayFailure(): void
    {
        $queryCount = 0;
        $this->dbMock
            ->method('query')
            ->willReturnCallback(function () use (&$queryCount) {
                $queryCount++;
                return $queryCount <= 5 ? true : false;
            });

        $result = $this->sqlite3->createTables();

        $this->assertFalse($result);
        $this->assertSame(6, $queryCount);
    }

    public function testCreateTablesCreatesAllExpectedTables(): void
    {
        $executedQueries = [];
        $this->dbMock
            ->method('query')
            ->willReturnCallback(function (string $query) use (&$executedQueries) {
                $executedQueries[] = $query;
                return true;
            });

        $this->sqlite3->createTables();

        $expectedTableNames = [
            'faqadminlog',
            'faqattachment',
            'faqattachment_file',
            'faqbackup',
            'faqbookmarks',
            'faqcaptcha',
            'faqcategories',
            'faqcategoryrelations',
            'faqconfig',
            'faqdata',
            'faqdata_revisions',
            'faqglossary',
            'faqnews',
            'faqquestions',
            'faqright',
            'faqsearches',
            'faqseo',
            'faqstopwords',
            'faqtags',
            'faquser',
            'faquserdata',
            'faquserlogin',
            'faqvisits',
            'faqvisitsdaily',
            'faqvoting',
            'faqchat_messages',
        ];

        $allQueries = implode("\n", $executedQueries);
        foreach ($expectedTableNames as $tableName) {
            $this->assertStringContainsString($tableName, $allQueries, "Missing table: $tableName");
        }
    }

    /**
     * Regression guard for the editorial workflow migration (Task 7): a freshly created
     * multi-site instance must get the same faqdata/faqdata_revisions shape as the main
     * schema (DatabaseSchema.php) -- a "status" column, no legacy "active" column -- or
     * FaqRepository::insert()/update() fail against it with an unknown-column error.
     */
    public function testCreateTablesFaqdataAndRevisionsUseStatusNotActive(): void
    {
        $executedQueries = [];
        $this->dbMock
            ->method('query')
            ->willReturnCallback(function (string $query) use (&$executedQueries) {
                $executedQueries[] = $query;
                return true;
            });

        $this->sqlite3->createTables();

        $faqdataQuery = null;
        $faqdataRevisionsQuery = null;
        foreach ($executedQueries as $query) {
            if (str_contains($query, 'CREATE TABLE faqdata (')) {
                $faqdataQuery = $query;
            }
            if (str_contains($query, 'CREATE TABLE faqdata_revisions (')) {
                $faqdataRevisionsQuery = $query;
            }
        }

        $this->assertNotNull($faqdataQuery, 'Expected a CREATE TABLE faqdata statement.');
        $this->assertNotNull($faqdataRevisionsQuery, 'Expected a CREATE TABLE faqdata_revisions statement.');

        foreach ([$faqdataQuery, $faqdataRevisionsQuery] as $query) {
            $this->assertStringContainsString('status', $query);
            $this->assertDoesNotMatchRegularExpression('/\bactive\b/i', $query);
        }
    }

    public function testCreateTablesIncludesIndexStatements(): void
    {
        $executedQueries = [];
        $this->dbMock
            ->method('query')
            ->willReturnCallback(function (string $query) use (&$executedQueries) {
                $executedQueries[] = $query;
                return true;
            });

        $this->sqlite3->createTables();

        $allQueries = implode("\n", $executedQueries);
        $this->assertStringContainsString('CREATE INDEX', $allQueries);
        $this->assertStringContainsString('idx_records', $allQueries);
        $this->assertStringContainsString('idx_faqsearches_searchterm', $allQueries);
        $this->assertStringContainsString('faqvisitsdaily', $allQueries);
        $this->assertStringNotContainsString('faqsessions', $allQueries);
    }

    public function testCreateTablesWithPrefixOnIndexStatements(): void
    {
        $executedQueries = [];
        $this->dbMock
            ->method('query')
            ->willReturnCallback(function (string $query) use (&$executedQueries) {
                $executedQueries[] = $query;
                return true;
            });

        $this->sqlite3->createTables('test_');

        $indexQueries = array_filter($executedQueries, fn($q) => str_contains($q, 'CREATE INDEX'));
        $this->assertNotEmpty($indexQueries);

        foreach ($indexQueries as $query) {
            $this->assertStringContainsString('test_faq', $query);
        }
    }
}
