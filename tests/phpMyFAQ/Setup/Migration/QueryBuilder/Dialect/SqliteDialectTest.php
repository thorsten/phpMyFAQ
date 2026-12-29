<?php

namespace phpMyFAQ\Setup\Migration\QueryBuilder\Dialect;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class SqliteDialectTest extends TestCase
{
    private SqliteDialect $dialect;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dialect = new SqliteDialect();
    }

    public function testGetType(): void
    {
        $this->assertSame('sqlite3', $this->dialect->getType());
    }

    public function testInteger(): void
    {
        $this->assertSame('INTEGER', $this->dialect->integer());
    }

    public function testBigInteger(): void
    {
        // SQLite stores all integers as INTEGER
        $this->assertSame('INTEGER', $this->dialect->bigInteger());
    }

    public function testSmallInteger(): void
    {
        $this->assertSame('INTEGER', $this->dialect->smallInteger());
    }

    public function testVarchar(): void
    {
        $this->assertSame('VARCHAR(255)', $this->dialect->varchar(255));
    }

    public function testText(): void
    {
        $this->assertSame('TEXT', $this->dialect->text());
    }

    public function testBoolean(): void
    {
        $this->assertSame('INTEGER', $this->dialect->boolean());
    }

    public function testTimestamp(): void
    {
        $this->assertSame('DATETIME', $this->dialect->timestamp());
    }

    public function testCurrentTimestamp(): void
    {
        $this->assertSame('CURRENT_TIMESTAMP', $this->dialect->currentTimestamp());
    }

    public function testCurrentDate(): void
    {
        $this->assertSame("(date('now'))", $this->dialect->currentDate());
    }

    public function testAutoIncrement(): void
    {
        $this->assertSame('id INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT', $this->dialect->autoIncrement('id'));
    }

    public function testCreateTablePrefix(): void
    {
        $this->assertSame('CREATE TABLE test_table', $this->dialect->createTablePrefix('test_table'));
    }

    public function testCreateTablePrefixWithIfNotExists(): void
    {
        $this->assertSame('CREATE TABLE IF NOT EXISTS test_table', $this->dialect->createTablePrefix(
            'test_table',
            true,
        ));
    }

    public function testCreateTableSuffix(): void
    {
        $this->assertSame('', $this->dialect->createTableSuffix());
    }

    public function testAddColumn(): void
    {
        $result = $this->dialect->addColumn('test_table', 'new_column', 'TEXT');
        $this->assertSame('ALTER TABLE test_table ADD COLUMN new_column TEXT', $result);
    }

    public function testModifyColumnThrowsException(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SQLite does not support modifying columns');

        $this->dialect->modifyColumn('test_table', 'column', 'TEXT');
    }

    public function testCreateIndex(): void
    {
        $result = $this->dialect->createIndex('idx_test', 'test_table', ['column1']);
        $this->assertSame('CREATE INDEX idx_test ON test_table (column1)', $result);
    }

    public function testCreateIndexWithIfNotExists(): void
    {
        $result = $this->dialect->createIndex('idx_test', 'test_table', ['column1'], true);
        $this->assertSame('CREATE INDEX IF NOT EXISTS idx_test ON test_table (column1)', $result);
    }

    public function testDropIndex(): void
    {
        $result = $this->dialect->dropIndex('idx_test', 'test_table');
        $this->assertSame('DROP INDEX IF EXISTS idx_test', $result);
    }

    public function testSupportsColumnPositioning(): void
    {
        $this->assertFalse($this->dialect->supportsColumnPositioning());
    }

    public function testDate(): void
    {
        $this->assertSame('DATE', $this->dialect->date());
    }

    public function testSupportsCombinedAlter(): void
    {
        $this->assertFalse($this->dialect->supportsCombinedAlter());
    }

    public function testQuoteIdentifier(): void
    {
        $this->assertSame('"column_name"', $this->dialect->quoteIdentifier('column_name'));
    }
}
