<?php

namespace phpMyFAQ\Setup\Migration\QueryBuilder\Dialect;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[AllowMockObjectsWithoutExpectations]
class MysqlDialectTest extends TestCase
{
    private MysqlDialect $dialect;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dialect = new MysqlDialect();
    }

    public function testGetType(): void
    {
        $this->assertSame('mysqli', $this->dialect->getType());
    }

    public function testInteger(): void
    {
        $this->assertSame('INT', $this->dialect->integer());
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
        $this->assertSame('VARCHAR(50)', $this->dialect->varchar(50));
    }

    public function testText(): void
    {
        $this->assertSame('TEXT', $this->dialect->text());
    }

    public function testLongText(): void
    {
        $this->assertSame('LONGTEXT', $this->dialect->longText());
    }

    public function testBlob(): void
    {
        $this->assertSame('BLOB', $this->dialect->blob());
    }

    public function testBoolean(): void
    {
        $this->assertSame('TINYINT(1)', $this->dialect->boolean());
    }

    public function testTimestamp(): void
    {
        $this->assertSame('TIMESTAMP', $this->dialect->timestamp());
    }

    public function testDate(): void
    {
        $this->assertSame('DATE', $this->dialect->date());
    }

    public function testChar(): void
    {
        $this->assertSame('CHAR(1)', $this->dialect->char(1));
        $this->assertSame('CHAR(10)', $this->dialect->char(10));
    }

    public function testCurrentTimestamp(): void
    {
        $this->assertSame('CURRENT_TIMESTAMP', $this->dialect->currentTimestamp());
    }

    public function testCurrentDate(): void
    {
        $this->assertSame('CURDATE()', $this->dialect->currentDate());
    }

    public function testAutoIncrement(): void
    {
        $this->assertSame('id INT NOT NULL PRIMARY KEY AUTO_INCREMENT', $this->dialect->autoIncrement('id'));
        $this->assertSame(
            'user_id INT NOT NULL PRIMARY KEY AUTO_INCREMENT',
            $this->dialect->autoIncrement('user_id'),
        );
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
        $this->assertSame(
            'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB',
            $this->dialect->createTableSuffix(),
        );
    }

    public function testAddColumn(): void
    {
        $result = $this->dialect->addColumn('test_table', 'new_column', 'VARCHAR(255)');
        $this->assertSame('ALTER TABLE test_table ADD COLUMN new_column VARCHAR(255)', $result);
    }

    public function testAddColumnWithAfter(): void
    {
        $result = $this->dialect->addColumn('test_table', 'new_column', 'INT', 'existing_column');
        $this->assertSame('ALTER TABLE test_table ADD COLUMN new_column INT AFTER existing_column', $result);
    }

    public function testModifyColumn(): void
    {
        $result = $this->dialect->modifyColumn('test_table', 'column', 'TEXT');
        $this->assertSame('ALTER TABLE test_table MODIFY column TEXT', $result);
    }

    public function testCreateIndex(): void
    {
        $result = $this->dialect->createIndex('idx_test', 'test_table', ['column1', 'column2']);
        $this->assertSame('CREATE INDEX idx_test ON test_table (column1, column2)', $result);
    }

    public function testCreateIndexThrowsExceptionWhenIfNotExistsIsTrue(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MySQL/MariaDB does not support IF NOT EXISTS for CREATE INDEX');

        $this->dialect->createIndex('idx_test', 'test_table', ['column1'], true);
    }

    public function testDropIndex(): void
    {
        $result = $this->dialect->dropIndex('idx_test', 'test_table');
        $this->assertSame('DROP INDEX idx_test ON test_table', $result);
    }

    public function testSupportsColumnPositioning(): void
    {
        $this->assertTrue($this->dialect->supportsColumnPositioning());
    }

    public function testQuoteIdentifier(): void
    {
        $this->assertSame('`column_name`', $this->dialect->quoteIdentifier('column_name'));
        $this->assertSame('`table``name`', $this->dialect->quoteIdentifier('table`name'));
    }
}
