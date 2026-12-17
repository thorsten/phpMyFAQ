<?php

declare(strict_types=1);

namespace phpMyFAQ\Setup\Migration\Versions;

use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Setup\Migration\Operations\OperationRecorder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(Migration430Dev::class)]
#[UsesNamespace('phpMyFAQ')]
final class Migration430DevMysqlTest extends TestCase
{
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

    public function testUpRecordsTheSchedulerTableWhenMysqlThrowsForTheMissingTable(): void
    {
        new ReflectionProperty(Database::class, 'dbType')->setValue(null, 'pdo_mysql');
        Database::setTablePrefix('');

        $driver = $this->createStub(DatabaseDriver::class);
        $driver->method('escape')->willReturnArgument(0);
        $driver
            ->method('query')
            ->willReturnCallback(static function (string $query): mixed {
                if (str_contains($query, 'SHOW COLUMNS FROM faqscheduler_tasks')) {
                    throw new Exception("Table 'faqscheduler_tasks' doesn't exist");
                }

                // An installation that is already rid of the session tracking
                if (str_contains($query, 'SHOW COLUMNS FROM faqsessions')) {
                    throw new Exception("Table 'faqsessions' doesn't exist");
                }

                return $query;
            });
        $driver->method('numRows')->willReturn(1);
        $driver->method('fetchObject')->willReturn((object) ['idx_count' => 1]);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($driver);

        $recorder = new OperationRecorder($configuration);
        new Migration430Dev($configuration)->up($recorder);

        $queries = $recorder->getSqlQueries();
        // The stub reports the news tables and a news comment as existing, so their removal is recorded last
        $this->assertCount(4, $queries);
        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS faqscheduler_tasks (', $queries[0]);
        $this->assertSame(
            ["DELETE FROM faqcomments WHERE type = 'news'", 'DROP TABLE faqnews', 'DROP TABLE faqcategory_news'],
            array_slice(array_values($queries), -3),
        );
        $this->assertCount(13, $recorder->getOperationsByType('config_add'));
    }

    public function testUpKeepsTheSessionsOfAMysqlInstallationAsVisitsPerDay(): void
    {
        new ReflectionProperty(Database::class, 'dbType')->setValue(null, 'pdo_mysql');
        Database::setTablePrefix('');

        $rows = [(object) ['day_number' => 20_000, 'visits' => 7], (object) ['day_number' => 20_001, 'visits' => 3]];
        $aggregateQuery = '';

        $driver = $this->createStub(DatabaseDriver::class);
        $driver->method('escape')->willReturnArgument(0);
        $driver
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$aggregateQuery): mixed {
                if (str_contains($query, 'SHOW COLUMNS FROM faqvisitsdaily')) {
                    throw new Exception("Table 'faqvisitsdaily' doesn't exist");
                }

                if (str_contains($query, 'day_number')) {
                    $aggregateQuery = $query;
                }

                return $query;
            });
        $driver->method('numRows')->willReturn(1);
        $driver->method('fetchObject')->willReturn((object) ['idx_count' => 1]);
        $driver
            ->method('fetchAll')
            ->willReturnCallback(static fn(mixed $result): array => str_contains((string) $result, 'day_number')
                ? $rows
                : []);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($driver);

        $recorder = new OperationRecorder($configuration);
        new Migration430Dev($configuration)->up($recorder);

        $queries = $recorder->getSqlQueries();
        $this->assertStringContainsString('FLOOR((time + ', $aggregateQuery);
        $this->assertContains("INSERT INTO faqvisitsdaily (day, visits) VALUES ('2024-10-04', 7)", $queries);
        $this->assertContains("INSERT INTO faqvisitsdaily (day, visits) VALUES ('2024-10-05', 3)", $queries);
        // The stub reports the news tables as existing, so their removal is recorded last
        $this->assertSame(
            ['DROP TABLE faqnews', 'DROP TABLE faqcategory_news'],
            array_slice(array_values($queries), -2),
        );
        $this->assertGreaterThan(
            array_search("INSERT INTO faqvisitsdaily (day, visits) VALUES ('2024-10-05', 3)", $queries, strict: true),
            array_search('DROP TABLE faqsessions', $queries, strict: true),
        );
    }
}
