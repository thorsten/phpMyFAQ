<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use phpMyFAQ\Database;
use phpMyFAQ\Setup\Installation\DatabaseSchema;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\SqliteDialect;
use phpMyFAQ\Setup\Migration\QueryBuilder\TableBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TableKeys::class)]
#[UsesClass(Database::class)]
#[UsesClass(DatabaseSchema::class)]
#[UsesClass(TableBuilder::class)]
#[UsesClass(SqliteDialect::class)]
final class TableKeysTest extends TestCase
{
    public function testKeysComeFromTheInstallationSchema(): void
    {
        $keys = TableKeys::fromSchema(new DatabaseSchema(new SqliteDialect()));

        $this->assertSame(['id'], $keys->primaryKey('faqbackup'));
        $this->assertSame([], $keys->primaryKey('faqforms'));
        $this->assertSame([], $keys->primaryKey('table_of_a_plugin'));
        $this->assertSame('id', $keys->autoIncrementColumn('faqchat_messages'));
        $this->assertNull($keys->autoIncrementColumn('faqbackup'));
    }
}
