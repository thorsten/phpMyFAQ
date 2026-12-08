<?php

namespace phpMyFAQ\Setup\Migration\QueryBuilder;

use phpMyFAQ\Database;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\MysqlDialect;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\PostgresDialect;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\SqliteDialect;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\SqlServerDialect;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class TableBuilderTest extends TestCase
{
    private TableBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new TableBuilder(new MysqlDialect());
    }

    public function testTableSetsTableName(): void
    {
        $sql = $this->builder->table('test', false)->integer('id', false)->primaryKey('id')->build();

        $this->assertStringContainsString('CREATE TABLE test', $sql);
    }

    public function testIfNotExists(): void
    {
        $sql = $this->builder
            ->table('test', false)
            ->ifNotExists()
            ->integer('id', false)
            ->primaryKey('id')
            ->build();

        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS test', $sql);
    }

    public function testIntegerColumn(): void
    {
        $sql = $this->builder->table('test', false)->integer('id', false)->primaryKey('id')->build();

        $this->assertStringContainsString('id INT NOT NULL', $sql);
    }

    public function testBooleanColumnWithoutDefault(): void
    {
        $sql = $this->builder->table('test', false)->boolean('is_active')->build();

        $this->assertStringContainsString('is_active TINYINT(1) NULL', $sql);
        $this->assertStringNotContainsString('is_active TINYINT(1) NULL DEFAULT', $sql);
    }

    public function testBooleanColumnWithFalseDefault(): void
    {
        $sql = $this->builder->table('test', false)->boolean('is_active', false, false)->build();

        $this->assertStringContainsString('is_active TINYINT(1) NOT NULL DEFAULT 0', $sql);
    }

    public function testBuildWithoutTableNameThrows(): void
    {
        $this->builder->integer('id', false);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Table name not set: call table() before build()');
        $this->builder->build();
    }

    public function testBuildIndexStatementsWithoutTableNameThrows(): void
    {
        $this->builder->varchar('email', 255)->index('idx_email', 'email');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Table name not set: call table() before buildIndexStatements()');
        $this->builder->buildIndexStatements();
    }

    public function testIntegerColumnNullable(): void
    {
        $sql = $this->builder->table('test', false)->integer('nullable_col', true)->build();

        $this->assertStringContainsString('nullable_col INT NULL', $sql);
    }

    public function testIntegerColumnWithDefault(): void
    {
        $sql = $this->builder->table('test', false)->integer('with_default', true, 0)->build();

        $this->assertStringContainsString('DEFAULT 0', $sql);
    }

    public function testVarcharColumn(): void
    {
        $sql = $this->builder->table('test', false)->varchar('name', 255, false)->build();

        $this->assertStringContainsString('name VARCHAR(255) NOT NULL', $sql);
    }

    public function testVarcharColumnWithDefault(): void
    {
        $sql = $this->builder->table('test', false)->varchar('status', 50, true, 'active')->build();

        $this->assertStringContainsString("DEFAULT 'active'", $sql);
    }

    public function testTextColumn(): void
    {
        $sql = $this->builder->table('test', false)->text('content', true)->build();

        $this->assertStringContainsString('content TEXT NULL', $sql);
    }

    public function testBooleanColumn(): void
    {
        $sql = $this->builder->table('test', false)->boolean('is_active', false, true)->build();

        $this->assertStringContainsString('is_active TINYINT(1) NOT NULL DEFAULT 1', $sql);
    }

    public function testTimestampColumn(): void
    {
        $sql = $this->builder->table('test', false)->timestamp('created_at', false, true)->build();

        $this->assertStringContainsString('created_at TIMESTAMP', $sql);
        $this->assertStringContainsString('DEFAULT CURRENT_TIMESTAMP', $sql);
    }

    public function testDateColumn(): void
    {
        $sql = $this->builder->table('test', false)->date('birth_date', true)->build();

        $this->assertStringContainsString('birth_date DATE NULL', $sql);
    }

    public function testCharColumn(): void
    {
        $sql = $this->builder->table('test', false)->char('flag', 1, false, 'Y')->build();

        $this->assertStringContainsString("flag CHAR(1) NOT NULL DEFAULT 'Y'", $sql);
    }

    public function testAutoIncrementColumn(): void
    {
        $sql = $this->builder->table('test', false)->autoIncrement('id')->build();

        $this->assertStringContainsString('id INT NOT NULL PRIMARY KEY AUTO_INCREMENT', $sql);
    }

    public function testPrimaryKey(): void
    {
        $sql = $this->builder->table('test', false)->integer('id', false)->primaryKey('id')->build();

        $this->assertStringContainsString('PRIMARY KEY (id)', $sql);
    }

    public function testCompositePrimaryKey(): void
    {
        $sql = $this->builder
            ->table('test', false)
            ->integer('id', false)
            ->varchar('lang', 5, false)
            ->primaryKey(['id', 'lang'])
            ->build();

        $this->assertStringContainsString('PRIMARY KEY (id, lang)', $sql);
    }

    public function testIndex(): void
    {
        $sql = $this->builder->table('test', false)->varchar('email', 255)->index('idx_email', 'email')->build();

        $this->assertStringContainsString('INDEX idx_email (email)', $sql);
    }

    public function testCompositeIndex(): void
    {
        $sql = $this->builder
            ->table('test', false)
            ->integer('user_id')
            ->integer('faq_id')
            ->index('idx_user_faq', ['user_id', 'faq_id'])
            ->build();

        $this->assertStringContainsString('INDEX idx_user_faq (user_id, faq_id)', $sql);
    }

    public function testUniqueIndex(): void
    {
        $sql = $this->builder->table('test', false)->varchar('slug', 255)->uniqueIndex('idx_slug', 'slug')->build();

        $this->assertStringContainsString('UNIQUE INDEX idx_slug (slug)', $sql);
    }

    public function testBuildIndexStatements(): void
    {
        // Use PostgreSQL builder since MySQL inlines indexes in CREATE TABLE
        $postgresBuilder = new TableBuilder(new PostgresDialect());
        $postgresBuilder->table('test', false)->varchar('email', 255)->index('idx_email', 'email');

        $statements = $postgresBuilder->buildIndexStatements();

        $this->assertCount(1, $statements);
        $this->assertStringContainsString('CREATE INDEX idx_email ON test', $statements[0]);
    }

    public function testBuildIndexStatementsForMySqlReturnsEmpty(): void
    {
        // MySQL should return empty array since indexes are inlined in CREATE TABLE
        $this->builder->table('test', false)->varchar('email', 255)->index('idx_email', 'email');

        $statements = $this->builder->buildIndexStatements();

        $this->assertCount(0, $statements);
    }

    public function testBigIntegerColumn(): void
    {
        $sql = $this->builder->table('test', false)->bigInteger('big_id', false)->build();

        $this->assertStringContainsString('big_id BIGINT NOT NULL', $sql);
    }

    public function testSmallIntegerColumn(): void
    {
        $sql = $this->builder->table('test', false)->smallInteger('small_val', true)->build();

        $this->assertStringContainsString('small_val SMALLINT NULL', $sql);
    }

    public function testCreateTableSuffix(): void
    {
        $sql = $this->builder->table('test', false)->integer('id', false)->build();

        $this->assertStringContainsString('ENGINE = InnoDB', $sql);
        $this->assertStringContainsString('utf8mb4', $sql);
    }

    public function testMysqlDialectIncludesInlineIndexes(): void
    {
        $builder = new TableBuilder(new MysqlDialect());
        $sql = $builder->table('test', false)->varchar('email', 255)->index('idx_email', 'email')->build();

        // MySQL should have inline INDEX in CREATE TABLE
        $this->assertStringContainsString('INDEX idx_email (email)', $sql);
    }

    public function testPostgresDialectDoesNotIncludeInlineIndexes(): void
    {
        $builder = new TableBuilder(new PostgresDialect());
        $sql = $builder->table('test', false)->varchar('email', 255)->index('idx_email', 'email')->build();

        // PostgreSQL should NOT have inline INDEX in CREATE TABLE
        $this->assertStringNotContainsString('INDEX idx_email', $sql);
    }

    public function testSqliteDialectDoesNotIncludeInlineIndexes(): void
    {
        $builder = new TableBuilder(new SqliteDialect());
        $sql = $builder->table('test', false)->varchar('email', 255)->index('idx_email', 'email')->build();

        // SQLite should NOT have inline INDEX in CREATE TABLE
        $this->assertStringNotContainsString('INDEX idx_email', $sql);
    }

    public function testBuildIndexStatementsWorksForAllDialects(): void
    {
        // Test PostgreSQL
        $postgresBuilder = new TableBuilder(new PostgresDialect());
        $postgresBuilder->table('test', false)->varchar('email', 255)->index('idx_email', 'email');

        $statements = $postgresBuilder->buildIndexStatements();
        $this->assertCount(1, $statements);
        $this->assertStringContainsString('CREATE INDEX', $statements[0]);

        // Test SQLite
        $sqliteBuilder = new TableBuilder(new SqliteDialect());
        $sqliteBuilder->table('test', false)->varchar('email', 255)->index('idx_email', 'email');

        $statements = $sqliteBuilder->buildIndexStatements();
        $this->assertCount(1, $statements);
        $this->assertStringContainsString('CREATE INDEX', $statements[0]);
    }

    public function testVarcharWithQuotesInDefault(): void
    {
        $sql = $this->builder->table('test', false)->varchar('author', 100, true, "O'Reilly")->build();

        // Single quotes should be escaped as ''
        $this->assertStringContainsString("DEFAULT 'O''Reilly'", $sql);
    }

    public function testCharWithQuotesInDefault(): void
    {
        $sql = $this->builder->table('test', false)->char('flag', 1, true, "Y'all")->build();

        // Single quotes should be escaped as ''
        $this->assertStringContainsString("DEFAULT 'Y''all'", $sql);
    }

    public function testSqliteAutoIncrementDoesNotDuplicatePrimaryKey(): void
    {
        $sqliteBuilder = new TableBuilder(new SqliteDialect());
        $sql = $sqliteBuilder->table('test', false)->autoIncrement('id')->varchar('name', 100)->build();

        // SQLite autoIncrement already includes PRIMARY KEY
        $this->assertStringContainsString('INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT', $sql);

        // Should NOT have a duplicate "PRIMARY KEY (id)" clause
        // Count occurrences of "PRIMARY KEY" - should be exactly 1
        $count = substr_count($sql, 'PRIMARY KEY');
        $this->assertEquals(1, $count, 'Should have exactly one PRIMARY KEY clause, not duplicate');
    }

    public function testAutoIncrementSkipsExplicitPrimaryKey(): void
    {
        $sqliteBuilder = new TableBuilder(new SqliteDialect());
        $sql = $sqliteBuilder
            ->table('test', false)
            ->autoIncrement('id')
            ->varchar('name', 100)
            ->primaryKey('id')
            ->build(); // This should be ignored when autoIncrement is used

        // Should still only have one PRIMARY KEY (from autoIncrement)
        $count = substr_count($sql, 'PRIMARY KEY');
        $this->assertEquals(1, $count, 'Should skip explicit PRIMARY KEY when AUTO_INCREMENT exists');
    }

    public function testLongTextColumnMysql(): void
    {
        $sql = $this->builder->table('test', false)->longText('content', true)->build();

        $this->assertStringContainsString('content LONGTEXT NULL', $sql);
    }

    public function testLongTextColumnPostgres(): void
    {
        $builder = new TableBuilder(new PostgresDialect());
        $sql = $builder->table('test', false)->longText('content', true)->build();

        $this->assertStringContainsString('content TEXT NULL', $sql);
    }

    public function testBlobColumnMysql(): void
    {
        $sql = $this->builder->table('test', false)->blob('data', false)->build();

        $this->assertStringContainsString('data BLOB NOT NULL', $sql);
    }

    public function testBlobColumnPostgres(): void
    {
        $builder = new TableBuilder(new PostgresDialect());
        $sql = $builder->table('test', false)->blob('data', false)->build();

        $this->assertStringContainsString('data BYTEA NOT NULL', $sql);
    }

    public function testBlobColumnSqlite(): void
    {
        $builder = new TableBuilder(new SqliteDialect());
        $sql = $builder->table('test', false)->blob('data', false)->build();

        $this->assertStringContainsString('data BLOB NOT NULL', $sql);
    }

    public function testBuildAddColumnStatementsOnlyEmitsColumnsMissingFromTheLiveTable(): void
    {
        $builder = new TableBuilder(new SqliteDialect())
            ->table('faquser', withPrefix: false)
            ->autoIncrement('user_id')
            ->varchar('login', 25, nullable: false)
            ->integer('remember_me_expires')
            ->integer('is_superadmin', nullable: false, default: 0)
            ->varchar('auth_source', 100, nullable: false);

        $statements = $builder->buildAddColumnStatements(['user_id', 'login']);

        // AUTO_INCREMENT columns can never be appended, and a NOT NULL column without a
        // default cannot be added to a populated table portably, so both are skipped.
        $this->assertSame([
            'ALTER TABLE faquser ADD COLUMN remember_me_expires INTEGER NULL',
            'ALTER TABLE faquser ADD COLUMN is_superadmin INTEGER NOT NULL DEFAULT 0',
        ], $statements);
    }

    public function testBuildAddColumnStatementsWithoutTableNameThrows(): void
    {
        $this->builder->integer('counter');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('call table() before buildAddColumnStatements()');

        $this->builder->buildAddColumnStatements([]);
    }

    public function testBuildAddColumnStatementsNeverAppendsAnAutoIncrementColumn(): void
    {
        $builder = new TableBuilder(new SqliteDialect())
            ->table('faqcounter', withPrefix: false)
            ->autoIncrement('id')
            ->integer('hits', nullable: false, default: 0);

        // The live table knows neither column, yet AUTO_INCREMENT can never be added afterwards.
        $this->assertSame(
            ['ALTER TABLE faqcounter ADD COLUMN hits INTEGER NOT NULL DEFAULT 0'],
            $builder->buildAddColumnStatements([]),
        );
    }

    /**
     * PostgreSQL and SQLite keep index names in one namespace per schema or database file: two
     * installations that differ only in their table prefix must not ask for the same name.
     */
    public function testBuildIndexStatementsNameTheIndexAfterTheTablePrefixWhereIndexNamesAreShared(): void
    {
        $previousPrefix = Database::getTablePrefix();
        Database::setTablePrefix('pmf_');

        try {
            foreach ([new PostgresDialect(), new SqliteDialect()] as $dialect) {
                $builder = new TableBuilder($dialect)
                    ->table('test')
                    ->varchar('slug', 255, false)
                    ->integer('owner')
                    ->uniqueIndex('idx_slug', 'slug')
                    ->index('idx_owner', 'owner');

                $this->assertSame(
                    [
                        'CREATE UNIQUE INDEX idx_slug_pmf_ ON pmf_test (slug)',
                        'CREATE INDEX idx_owner_pmf_ ON pmf_test (owner)',
                    ],
                    $builder->buildIndexStatements(),
                    $dialect->getType(),
                );
                $this->assertSame(['idx_slug', 'idx_owner'], array_keys($builder->getIndexes()));
            }

            $sqlServer = new TableBuilder(new SqlServerDialect())
                ->table('test')
                ->integer('owner')
                ->index('idx_owner', 'owner');
            $mysql = new TableBuilder(new MysqlDialect())
                ->table('test')
                ->integer('owner')
                ->index('idx_owner', 'owner');
        } finally {
            Database::setTablePrefix($previousPrefix);
        }

        $this->assertSame(['CREATE INDEX idx_owner ON pmf_test (owner)'], $sqlServer->buildIndexStatements());
        $this->assertStringContainsString('INDEX idx_owner (owner)', $mysql->build());
    }

    public function testBuildIndexStatementsKeepTheIndexNameOfATableWithoutPrefix(): void
    {
        $previousPrefix = Database::getTablePrefix();
        Database::setTablePrefix('pmf_');

        try {
            $builder = new TableBuilder(new PostgresDialect())
                ->table('test', false)
                ->integer('owner')
                ->index('idx_owner', 'owner');
        } finally {
            Database::setTablePrefix($previousPrefix);
        }

        $this->assertSame(['CREATE INDEX idx_owner ON test (owner)'], $builder->buildIndexStatements());
    }

    public function testBuildIndexStatementsHonoursTheUniqueFlag(): void
    {
        foreach ([new PostgresDialect(), new SqliteDialect()] as $dialect) {
            $statements = new TableBuilder($dialect)
                ->table('test', false)
                ->varchar('slug', 255)
                ->integer('owner')
                ->uniqueIndex('idx_slug', 'slug')
                ->index('idx_owner', 'owner')
                ->buildIndexStatements();

            $this->assertSame(
                ['CREATE UNIQUE INDEX idx_slug ON test (slug)', 'CREATE INDEX idx_owner ON test (owner)'],
                $statements,
                $dialect->getType(),
            );
        }
    }

    /**
     * SQL Server treats NULLs as equal in a unique index, so only the nullable columns of the
     * index are filtered: several rows without a value must stay possible.
     */
    public function testBuildIndexStatementsFiltersNullableColumnsOnSqlServer(): void
    {
        $statements = new TableBuilder(new \phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\SqlServerDialect())
            ->table('test', false)
            ->varchar('api_key', 64, false)
            ->varchar('oidc_iss', 255)
            ->varchar('oidc_sub', 255)
            ->uniqueIndex('idx_key', 'api_key')
            ->uniqueIndex('idx_identity', ['oidc_iss', 'oidc_sub'])
            ->buildIndexStatements();

        $this->assertSame(
            [
                'CREATE UNIQUE INDEX idx_key ON test (api_key)',
                'CREATE UNIQUE INDEX idx_identity ON test (oidc_iss, oidc_sub) '
                    . 'WHERE oidc_iss IS NOT NULL AND oidc_sub IS NOT NULL',
            ],
            $statements,
        );
    }

    public function testUniqueIndexIfNotExistsFollowsTheDialect(): void
    {
        $this->assertSame('CREATE UNIQUE INDEX IF NOT EXISTS idx_slug ON test (slug)', new PostgresDialect()->createUniqueIndex(
            'idx_slug',
            'test',
            ['slug'],
            [],
            true,
        ));
        $this->assertSame("IF NOT EXISTS (SELECT * FROM sys.indexes WHERE name = 'idx_slug' AND object_id = OBJECT_ID(N'test')) "
        . 'CREATE UNIQUE INDEX idx_slug ON test (slug) WHERE slug IS NOT NULL', new \phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\SqlServerDialect()->createUniqueIndex(
            'idx_slug',
            'test',
            ['slug'],
            ['slug'],
            true,
        ));
        $this->assertSame('CREATE UNIQUE INDEX idx_slug ON test (slug)', new MysqlDialect()->createUniqueIndex(
            'idx_slug',
            'test',
            ['slug'],
        ));

        $this->expectException(\RuntimeException::class);
        new MysqlDialect()->createUniqueIndex('idx_slug', 'test', ['slug'], [], true);
    }

    public function testThePrimaryKeyAndAutoIncrementColumnCanBeRead(): void
    {
        $composite = new TableBuilder(new SqliteDialect())
            ->table('faqdata')
            ->integer('id', false)
            ->varchar('lang', 5, false)
            ->primaryKey(['id', 'lang']);
        $automatic = new TableBuilder(new SqliteDialect())->table('faqjobs')->autoIncrement('id');
        $none = new TableBuilder(new SqliteDialect())->table('faqforms')->integer('form_id', false);

        $this->assertSame(['id', 'lang'], $composite->getPrimaryKey());
        $this->assertNull($composite->getAutoIncrementColumn());
        $this->assertSame(['id'], $automatic->getPrimaryKey());
        $this->assertSame('id', $automatic->getAutoIncrementColumn());
        $this->assertSame([], $none->getPrimaryKey());
    }
}
