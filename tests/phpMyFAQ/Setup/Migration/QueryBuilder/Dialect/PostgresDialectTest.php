<?php

namespace phpMyFAQ\Setup\Migration\QueryBuilder\Dialect;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class PostgresDialectTest extends TestCase
{
    private PostgresDialect $dialect;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dialect = new PostgresDialect();
    }

    public function testGetType(): void
    {
        $this->assertSame('pgsql', $this->dialect->getType());
    }

    public function testInteger(): void
    {
        $this->assertSame('INTEGER', $this->dialect->integer());
    }

    public function testBigInteger(): void
    {
        $this->assertSame('BIGINT', $this->dialect->bigInteger());
    }

    public function testSmallInteger(): void
    {
        $this->assertSame('SMALLINT', $this->dialect->smallInteger());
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
        $this->assertSame('SMALLINT', $this->dialect->boolean());
    }

    public function testTimestamp(): void
    {
        $this->assertSame('TIMESTAMP', $this->dialect->timestamp());
    }

    public function testCurrentTimestamp(): void
    {
        $this->assertSame('CURRENT_TIMESTAMP', $this->dialect->currentTimestamp());
    }

    public function testCurrentDate(): void
    {
        $this->assertSame('CURRENT_DATE', $this->dialect->currentDate());
    }

    public function testAutoIncrement(): void
    {
        $this->assertSame('id SERIAL NOT NULL', $this->dialect->autoIncrement('id'));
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
        $result = $this->dialect->addColumn('test_table', 'new_column', 'VARCHAR(255)');
        $this->assertSame('ALTER TABLE test_table ADD COLUMN new_column VARCHAR(255)', $result);
    }

    public function testAddColumnIgnoresAfter(): void
    {
        // PostgreSQL doesn't support AFTER clause
        $result = $this->dialect->addColumn('test_table', 'new_column', 'INT', 'existing_column');
        $this->assertSame('ALTER TABLE test_table ADD COLUMN new_column INT', $result);
    }

    public function testModifyColumn(): void
    {
        $result = $this->dialect->modifyColumn('test_table', 'column', 'TEXT');
        $this->assertSame('ALTER TABLE test_table ALTER COLUMN column TYPE TEXT', $result);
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
        $this->assertSame('DROP INDEX idx_test', $result);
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

    public function testCatalogNameIsTheLowerCaseNameOfAnUnquotedIdentifier(): void
    {
        $this->assertSame('pmf_faqdata', PostgresDialect::catalogName('PMF_faqdata'));
        $this->assertSame('idx_hash_pmf_', PostgresDialect::catalogName('idx_hash_PMF_'));
        $this->assertSame('pmf_faqdata', PostgresDialect::catalogName('pmf_faqdata'));
    }

    public function testQuoteIdentifier(): void
    {
        $this->assertSame('"column_name"', $this->dialect->quoteIdentifier('column_name'));
        $this->assertSame('"table""name"', $this->dialect->quoteIdentifier('table"name'));
    }
}
