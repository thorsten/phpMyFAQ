<?php

namespace phpMyFAQ\Search;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Search\Database\PdoPgsql;
use phpMyFAQ\Search\Database\Pgsql;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * With search.enableRelevance the PostgreSQL match expression contains an OR
 * between the full-text and the ILIKE branch. The visibility conditions are
 * appended with AND, so the match expression must be wrapped as a whole.
 */
#[AllowMockObjectsWithoutExpectations]
class PgsqlSearchPrecedenceTest extends TestCase
{
    public static function backendProvider(): array
    {
        return [
            'Pgsql' => [Pgsql::class],
            'PdoPgsql' => [PdoPgsql::class],
        ];
    }

    #[DataProvider('backendProvider')]
    public function testConditionsApplyToTheWholeMatchExpression(string $backend): void
    {
        $capturedQuery = '';

        $db = $this->createMock(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('query')->willReturnCallback(static function (string $query) use (&$capturedQuery) {
            $capturedQuery = $query;
            return true;
        });

        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getDb')->willReturn($db);
        $configuration->method('get')->willReturnCallback(
            static fn(string $item): mixed => $item === 'search.enableRelevance' ? true : null,
        );
        $configuration->method('getDefaultLanguage')->willReturn('en');

        $search = new $backend($configuration);
        $search->setTable('faqdata fd');
        $search->setResultColumns(['fd.id']);
        $search->setMatchingColumns(['fd.thema', 'fd.content']);
        $search->setConditions(['fd.active' => 'yes']);
        $search->search('secret');

        $where = preg_replace('/\s+/', ' ', substr($capturedQuery, strpos($capturedQuery, 'WHERE')));
        $this->assertStringContainsString(' @@ query) OR (', $where);
        $this->assertMatchesRegularExpression(
            "/^WHERE \\(\\(.*@@ query\\) OR \\(.*\\) ILIKE \\('%secret%'\\) ESCAPE '\\|'\\) AND fd\\.active = 'yes'/",
            $where,
        );
    }
}
