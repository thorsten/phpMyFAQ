<?php

declare(strict_types=1);

namespace phpMyFAQ\Instance\Database;

use phpMyFAQ\Configuration;
use phpMyFAQ\Setup\Installation\DatabaseSchema;
use phpMyFAQ\Setup\Migration\QueryBuilder\Dialect\MysqlDialect;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[CoversNamespace('phpMyFAQ\Instance\Database')]
#[UsesNamespace('phpMyFAQ')]
final class CustomPagesDefinitionTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function driverProvider(): iterable
    {
        foreach (['Mysqli', 'PdoMysql', 'Pgsql', 'PdoPgsql', 'Sqlite3', 'PdoSqlite', 'Sqlsrv', 'PdoSqlsrv'] as $driver) {
            yield $driver => ['phpMyFAQ\\Instance\\Database\\' . $driver];
        }
    }

    /**
     * @param class-string $driverClass
     */
    #[DataProvider('driverProvider')]
    public function testEveryColumnOfTheInstallerDefinitionIsDefinedForAnInstance(string $driverClass): void
    {
        $statements = new ReflectionProperty($driverClass, 'createTableStatements')->getValue(
            new $driverClass($this->createStub(Configuration::class)),
        );
        self::assertIsArray($statements);
        self::assertArrayHasKey('faqcustompages', $statements);

        $columns = $this->columnsOfTheInstallerDefinition();
        self::assertContains('legacy_news_id', $columns);

        foreach ($columns as $column) {
            self::assertMatchesRegularExpression(
                '/\b' . preg_quote($column, '/') . '\b/',
                (string) $statements['faqcustompages'],
                sprintf('%s lacks the column %s of faqcustompages', $driverClass, $column),
            );
        }

        self::assertStringContainsString('idx_custompages_type', implode("\n", $statements));
    }

    /**
     * @return list<string>
     */
    private function columnsOfTheInstallerDefinition(): array
    {
        $columns = [];
        foreach (explode("\n", new DatabaseSchema(new MysqlDialect())->faqcustompages()->build()) as $line) {
            if (preg_match('/^    ([a-z_]+) [A-Z]/', $line, $match) === 1 && !in_array($match[1], ['primary', 'index'], true)) {
                $columns[] = $match[1];
            }
        }

        return $columns;
    }
}
