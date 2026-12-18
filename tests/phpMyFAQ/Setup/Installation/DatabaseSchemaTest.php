<?php

namespace phpMyFAQ\Setup\Installation;

use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\MysqlDialect;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\PostgresDialect;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\SqliteDialect;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\SqlServerDialect;
use phpMyFAQ\Setup\Migration\QueryBuilder\DialectInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DatabaseSchemaTest extends TestCase
{
    private const EXPECTED_TABLE_COUNT = 58;

    /**
     * @return array<string, array{DialectInterface}>
     */
    public static function dialectProvider(): array
    {
        return [
            'mysql' => [new MysqlDialect()],
            'postgres' => [new PostgresDialect()],
            'sqlite' => [new SqliteDialect()],
            'sqlserver' => [new SqlServerDialect()],
        ];
    }

    #[DataProvider('dialectProvider')]
    public function testGetAllTablesReturnsExpectedCount(DialectInterface $dialect): void
    {
        $schema = new DatabaseSchema($dialect);
        $tables = $schema->getAllTables();
        $this->assertCount(self::EXPECTED_TABLE_COUNT, $tables);
    }

    #[DataProvider('dialectProvider')]
    public function testGetTableNamesReturnsCorrectNames(DialectInterface $dialect): void
    {
        $schema = new DatabaseSchema($dialect);
        $names = $schema->getTableNames();

        $this->assertContains('faqadminlog', $names);
        $this->assertContains('faqdata', $names);
        $this->assertContains('faquser', $names);
        $this->assertContains('faqconfig', $names);
        $this->assertContains('faqgroup_right_category', $names);
        $this->assertContains('faquser_right_language', $names);
        $this->assertContains('faqgroup_right_language', $names);
        $this->assertContains('faqapi_keys', $names);
        $this->assertContains('faqoauth_clients', $names);
        $this->assertContains('faqoauth_access_tokens', $names);
        $this->assertContains('faqchat_messages', $names);
        $this->assertContains('faqcustompages', $names);
        $this->assertContains('faqjobs', $names);
        $this->assertContains('faqseo', $names);
    }

    #[DataProvider('dialectProvider')]
    public function testAllTablesBuildValidSql(DialectInterface $dialect): void
    {
        $schema = new DatabaseSchema($dialect);
        foreach ($schema->getAllTables() as $name => $builder) {
            $sql = $builder->build();
            $this->assertStringContainsString('CREATE TABLE', $sql, "Table $name should produce CREATE TABLE SQL");
            $this->assertNotEmpty($sql, "Table $name should produce non-empty SQL");
        }
    }

    public function testFaqdataHasFulltextIndexForMysql(): void
    {
        $schema = new DatabaseSchema(new MysqlDialect());
        $sql = $schema->faqdata()->build();
        $this->assertStringContainsString('FULLTEXT (keywords,thema,content)', $sql);
    }

    public function testFaqdataHasNoFulltextIndexForPostgres(): void
    {
        $schema = new DatabaseSchema(new PostgresDialect());
        $sql = $schema->faqdata()->build();
        $this->assertStringNotContainsString('FULLTEXT', $sql);
    }

    public function testFaqattachmentFileUsesBlobForMysql(): void
    {
        $schema = new DatabaseSchema(new MysqlDialect());
        $sql = $schema->attachmentFile()->build();
        $this->assertStringContainsString('BLOB', $sql);
    }

    public function testFaqattachmentFileUsesByteaForPostgres(): void
    {
        $schema = new DatabaseSchema(new PostgresDialect());
        $sql = $schema->attachmentFile()->build();
        $this->assertStringContainsString('BYTEA', $sql);
    }

    public function testFaqdataUsesLongtextForMysql(): void
    {
        $schema = new DatabaseSchema(new MysqlDialect());
        $sql = $schema->faqdata()->build();
        $this->assertStringContainsString('LONGTEXT', $sql);
    }

    public function testFaqdataUsesTextForPostgres(): void
    {
        $schema = new DatabaseSchema(new PostgresDialect());
        $sql = $schema->faqdata()->build();
        // content should be TEXT (longText maps to TEXT in PostgreSQL)
        $this->assertStringContainsString('content TEXT', $sql);
    }

    public function testFaqchatMessagesHasAutoIncrement(): void
    {
        $schema = new DatabaseSchema(new MysqlDialect());
        $sql = $schema->faqchatMessages()->build();
        $this->assertStringContainsString('AUTO_INCREMENT', $sql);
    }

    public function testFaqchatMessagesHasIndexes(): void
    {
        $schema = new DatabaseSchema(new MysqlDialect());
        $sql = $schema->faqchatMessages()->build();
        $this->assertStringContainsString('idx_chat_sender', $sql);
        $this->assertStringContainsString('idx_chat_recipient', $sql);
        $this->assertStringContainsString('idx_chat_conversation', $sql);
        $this->assertStringContainsString('idx_chat_created', $sql);
    }

    public function testFaqvisitsdailyStoresOneCounterPerDay(): void
    {
        $schema = new DatabaseSchema(new PostgresDialect());
        $builder = $schema->faqvisitsdaily();
        $sql = $builder->build();
        $this->assertStringContainsString('faqvisitsdaily', $sql);
        $this->assertStringContainsString('day VARCHAR(10) NOT NULL', $sql);
        $this->assertStringContainsString('visits INTEGER NOT NULL', $sql);
        $this->assertStringContainsString('PRIMARY KEY (day)', $sql);
        $this->assertSame([], $builder->buildIndexStatements());
    }

    public function testSessionsTableIsNoLongerPartOfTheSchema(): void
    {
        $tableNames = new DatabaseSchema(new PostgresDialect())->getTableNames();
        $this->assertNotContains('faqsessions', $tableNames);
        $this->assertContains('faqvisitsdaily', $tableNames);
    }

    public function testFaqsearchesHasMultipleIndexes(): void
    {
        $schema = new DatabaseSchema(new PostgresDialect());
        $builder = $schema->faqsearches();
        $indexStatements = $builder->buildIndexStatements();
        $this->assertCount(4, $indexStatements);
    }

    public function testFaqsearchesRecordsResultCountAndCategory(): void
    {
        $sql = new DatabaseSchema(new SqliteDialect())->faqsearches()->build();

        $this->assertMatchesRegularExpression('/\bresults\b[^,]*NULL/i', $sql);
        $this->assertDoesNotMatchRegularExpression('/\bresults\b[^,]*NOT NULL/i', $sql);
        $this->assertMatchesRegularExpression('/\bcategory_id\b/i', $sql);
    }

    #[DataProvider('dialectProvider')]
    public function testFaqratingFeedbackStoresNoPersonalData(DialectInterface $dialect): void
    {
        $schema = new DatabaseSchema($dialect);
        $sql = $schema->faqratingFeedback()->build();

        $this->assertContains('faqrating_feedback', $schema->getTableNames());
        foreach (['faq_id', 'lang', 'reason', 'comment', 'created'] as $column) {
            $this->assertStringContainsString($column, $sql);
        }
        foreach (['ip', 'user_id', 'usr', 'session'] as $forbidden) {
            $this->assertDoesNotMatchRegularExpression('/\b' . $forbidden . '\b/i', $sql);
        }

        // MySQL inlines indexes into CREATE TABLE, the other dialects need a separate statement.
        $isMysql = in_array($dialect->getType(), ['mysqli', 'pdo_mysql'], true);
        $this->assertCount($isMysql ? 0 : 1, $schema->faqratingFeedback()->buildIndexStatements());
        $this->assertStringContainsString('idx_faqrating_feedback_faq', $isMysql
            ? $sql
            : $schema->faqratingFeedback()->buildIndexStatements()[0]);
    }

    public function testFaqcategoryrelationsHasIndex(): void
    {
        $schema = new DatabaseSchema(new MysqlDialect());
        $sql = $schema->faqcategoryrelations()->build();
        $this->assertStringContainsString('idx_records', $sql);
    }

    #[DataProvider('dialectProvider')]
    public function testFaqconfigHasPrimaryKeyOnConfigName(DialectInterface $dialect): void
    {
        $schema = new DatabaseSchema($dialect);
        $sql = $schema->faqconfig()->build();
        $this->assertStringContainsString('PRIMARY KEY (config_name)', $sql);
    }

    #[DataProvider('dialectProvider')]
    public function testFaqcategoriesHasCompositePrimaryKey(DialectInterface $dialect): void
    {
        $schema = new DatabaseSchema($dialect);
        $sql = $schema->faqcategories()->build();
        $this->assertStringContainsString('PRIMARY KEY (id, lang)', $sql);
    }

    public function testFaqgroupHasNameIndex(): void
    {
        $schema = new DatabaseSchema(new MysqlDialect());
        $sql = $schema->faqgroup()->build();
        $this->assertStringContainsString('idx_name', $sql);
    }

    #[DataProvider('dialectProvider')]
    public function testFaqbookmarksHasNoPrimaryKey(DialectInterface $dialect): void
    {
        $schema = new DatabaseSchema($dialect);
        $sql = $schema->faqbookmarks()->build();
        $this->assertStringNotContainsString('PRIMARY KEY', $sql);
    }

    #[DataProvider('dialectProvider')]
    public function testFaqformsHasNoPrimaryKey(DialectInterface $dialect): void
    {
        $schema = new DatabaseSchema($dialect);
        $sql = $schema->faqforms()->build();
        $this->assertStringNotContainsString('PRIMARY KEY', $sql);
    }

    /**
     * A fresh installation has to end up with the indexes the migrations create for an
     * updated one.
     */
    #[DataProvider('dialectProvider')]
    public function testIdentityAndKeyIndexesAreUnique(DialectInterface $dialect): void
    {
        $schema = new DatabaseSchema($dialect);
        $isMysql = $dialect instanceof MysqlDialect;

        $expectations = [
            'idx_faquserdata_keycloak_sub' => $schema->faquserdata(),
            'idx_faquserdata_entra_oid' => $schema->faquserdata(),
            'idx_faquserdata_oidc_identity' => $schema->faquserdata(),
            'idx_api_key_unique' => $schema->faqapiKeys(),
            'idx_push_endpoint_hash' => $schema->faqpushSubscriptions(),
        ];

        foreach ($expectations as $indexName => $table) {
            $sql = $isMysql ? $table->build() : implode("\n", $table->buildIndexStatements());
            $this->assertMatchesRegularExpression(
                $isMysql ? '/UNIQUE INDEX ' . $indexName . ' \\(/' : '/CREATE UNIQUE INDEX ' . $indexName . ' ON /',
                $sql,
                $indexName,
            );
        }

        if ($dialect instanceof SqlServerDialect) {
            $this->assertContains(
                'CREATE UNIQUE INDEX idx_faquserdata_keycloak_sub ON faquserdata (keycloak_sub) '
                . 'WHERE keycloak_sub IS NOT NULL',
                $schema->faquserdata()->buildIndexStatements(),
            );
            $this->assertContains(
                'CREATE UNIQUE INDEX idx_api_key_unique ON faqapi_keys (api_key)',
                $schema->faqapiKeys()->buildIndexStatements(),
            );
        }
    }

    #[DataProvider('dialectProvider')]
    public function testAdminLogHasHashIndex(DialectInterface $dialect): void
    {
        $table = new DatabaseSchema($dialect)->adminLog();
        $sql = $dialect instanceof MysqlDialect ? $table->build() : implode("\n", $table->buildIndexStatements());

        $this->assertMatchesRegularExpression('/INDEX idx_hash (ON faqadminlog )?\\(hash\\)/', $sql);
    }
}
