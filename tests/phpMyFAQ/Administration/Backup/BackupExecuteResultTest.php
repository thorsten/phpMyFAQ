<?php

namespace phpMyFAQ\Administration\Backup;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Class BackupExecuteResultTest
 *
 * @package phpMyFAQ\Administration\Backup
 */
#[AllowMockObjectsWithoutExpectations]
class BackupExecuteResultTest extends TestCase
{
    public function testConstructorWithAllParameters(): void
    {
        $result = new BackupExecuteResult(
            queriesOk: 10,
            queriesFailed: 2,
            lastErrorQuery: 'SELECT * FROM invalid_table',
            lastErrorReason: 'Table does not exist',
        );

        $this->assertSame(10, $result->queriesOk);
        $this->assertSame(2, $result->queriesFailed);
        $this->assertSame('SELECT * FROM invalid_table', $result->lastErrorQuery);
        $this->assertSame('Table does not exist', $result->lastErrorReason);
    }

    public function testConstructorWithOnlyRequiredParameters(): void
    {
        $result = new BackupExecuteResult(queriesOk: 15, queriesFailed: 0);

        $this->assertSame(15, $result->queriesOk);
        $this->assertSame(0, $result->queriesFailed);
        $this->assertNull($result->lastErrorQuery);
        $this->assertNull($result->lastErrorReason);
    }

    public function testConstructorWithZeroQueries(): void
    {
        $result = new BackupExecuteResult(queriesOk: 0, queriesFailed: 0);

        $this->assertSame(0, $result->queriesOk);
        $this->assertSame(0, $result->queriesFailed);
    }

    public function testConstructorWithOnlyFailedQueries(): void
    {
        $result = new BackupExecuteResult(
            queriesOk: 0,
            queriesFailed: 5,
            lastErrorQuery: 'INSERT INTO locked_table VALUES (1)',
            lastErrorReason: 'Table is locked',
        );

        $this->assertSame(0, $result->queriesOk);
        $this->assertSame(5, $result->queriesFailed);
        $this->assertSame('INSERT INTO locked_table VALUES (1)', $result->lastErrorQuery);
        $this->assertSame('Table is locked', $result->lastErrorReason);
    }

    public function testConstructorWithOnlySuccessfulQueries(): void
    {
        $result = new BackupExecuteResult(
            queriesOk: 100,
            queriesFailed: 0,
            lastErrorQuery: null,
            lastErrorReason: null,
        );

        $this->assertSame(100, $result->queriesOk);
        $this->assertSame(0, $result->queriesFailed);
        $this->assertNull($result->lastErrorQuery);
        $this->assertNull($result->lastErrorReason);
    }

    public function testReadonlyProperties(): void
    {
        $result = new BackupExecuteResult(queriesOk: 5, queriesFailed: 1);

        // Verify properties are accessible
        $this->assertIsInt($result->queriesOk);
        $this->assertIsInt($result->queriesFailed);
    }

    public function testConstructorWithLargeNumbers(): void
    {
        $result = new BackupExecuteResult(queriesOk: 99999, queriesFailed: 1);

        $this->assertSame(99999, $result->queriesOk);
        $this->assertSame(1, $result->queriesFailed);
    }

    public function testConstructorWithErrorDetailsButNoErrors(): void
    {
        $result = new BackupExecuteResult(queriesOk: 10, queriesFailed: 0, lastErrorQuery: null, lastErrorReason: null);

        $this->assertSame(10, $result->queriesOk);
        $this->assertSame(0, $result->queriesFailed);
        $this->assertNull($result->lastErrorQuery);
        $this->assertNull($result->lastErrorReason);
    }

    public function testConstructorWithComplexErrorMessage(): void
    {
        $complexError = 'SQLSTATE[42S02]: Base table or view not found: 1146 Table \'db.table\' doesn\'t exist';

        $result = new BackupExecuteResult(
            queriesOk: 5,
            queriesFailed: 1,
            lastErrorQuery: 'SELECT * FROM missing_table',
            lastErrorReason: $complexError,
        );

        $this->assertEquals($complexError, $result->lastErrorReason);
    }
}
