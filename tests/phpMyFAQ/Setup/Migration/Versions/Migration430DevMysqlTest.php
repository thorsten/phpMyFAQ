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

                return 'result';
            });
        $driver->method('numRows')->willReturn(1);
        $driver->method('fetchObject')->willReturn((object) ['idx_count' => 1]);

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($driver);

        $recorder = new OperationRecorder($configuration);
        new Migration430Dev($configuration)->up($recorder);

        $queries = $recorder->getSqlQueries();
        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS faqscheduler_tasks (', $queries[0]);
        $this->assertCount(10, $recorder->getOperationsByType('config_add'));
    }
}
