<?php

namespace phpMyFAQ\Search;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Strings;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Class SearchDatabaseTest
 */
#[AllowMockObjectsWithoutExpectations]
class SearchDatabaseTest extends TestCase
{
    /** @var SearchDatabase */
    private $searchDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Strings::init('en');

        $dbHandle = new Sqlite3();
        $configuration = new Configuration($dbHandle);
        $this->searchDatabase = new SearchDatabase($configuration);
    }

    protected function tearDown(): void
    {
        $this->searchDatabase = null;
        parent::tearDown();
    }

    public function testSetAndGetTable()
    {
        $this->searchDatabase->setTable('faqdata');
        $this->assertEquals('faqdata', $this->searchDatabase->getTable());
        $this->assertIsString($this->searchDatabase->getTable());
    }

    public function testSetAndGetTableWithoutTable()
    {
        $this->assertEquals('', $this->searchDatabase->getTable());
    }

    public function testSetAndGetJoinedTable()
    {
        $this->searchDatabase->setJoinedTable('faqcategoryrelations');
        $this->assertEquals(' LEFT JOIN faqcategoryrelations ON ', $this->searchDatabase->getJoinedTable());
        $this->assertIsString($this->searchDatabase->getJoinedTable());
    }

    public function testSetAndGetJoinedTableWithoutJoinedTable()
    {
        $this->assertEquals('', $this->searchDatabase->getJoinedTable());
    }

    public function testSetAndGetResultColumns()
    {
        $resultColumns = [
            'faqdata.id AS id',
            'faqdata.lang AS lang',
            'faqdata.thema AS question',
            'faqdata.content AS answer',
        ];

        $this->searchDatabase->setResultColumns($resultColumns);
        $this->assertEquals(
            'faqdata.id AS id, faqdata.lang AS lang, faqdata.thema AS question, faqdata.content AS answer',
            $this->searchDatabase->getResultColumns(),
        );
        $this->assertIsString($this->searchDatabase->getResultColumns());
    }

    public function testSetAndGetResultColumnsWithoutResultColumns()
    {
        $this->searchDatabase->setResultColumns([]);
        $this->assertEquals('', $this->searchDatabase->getResultColumns());
    }

    public function testSetAndGetJoinedColumns()
    {
        $joinedColumns = [
            'faqdata.id = faqcategoryrelations.record_id',
            'faqdata.lang = faqcategoryrelations.record_lang',
        ];

        $this->searchDatabase->setJoinedColumns($joinedColumns);
        $this->assertEquals(
            'faqdata.id = faqcategoryrelations.record_id AND faqdata.lang = faqcategoryrelations.record_lang ',
            $this->searchDatabase->getJoinedColumns(),
        );
        $this->assertIsString($this->searchDatabase->getJoinedColumns());
    }

    public function testSetAndGetJoinedColumnsWithoutJoinedColumns()
    {
        $this->searchDatabase->setJoinedColumns([]);
        $this->assertEquals('', $this->searchDatabase->getJoinedColumns());
    }

    public function testSetAndGetMatchingColumns()
    {
        $matchingColumns = [
            'faqdata.thema',
            'faqdata.content',
            'faqdata.keywords',
        ];

        $this->searchDatabase->setMatchingColumns($matchingColumns);
        $this->assertEquals(
            'faqdata.thema, faqdata.content, faqdata.keywords',
            $this->searchDatabase->getMatchingColumns(),
        );
        $this->assertIsString($this->searchDatabase->getMatchingColumns());
    }

    public function testSetAndGetMatchingColumnsWithoutColums()
    {
        $this->searchDatabase->setMatchingColumns([]);
        $this->assertEquals('', $this->searchDatabase->getMatchingColumns());
    }

    public function testSetAndGetConditions()
    {
        $conditions = [
            'faqdata.active' => 'yes',
            'faqcategoryrelations.category_id' => 1,
        ];

        $this->searchDatabase->setConditions($conditions);
        $this->assertEquals(
            " AND faqdata.active = 'yes' AND faqcategoryrelations.category_id = 1",
            $this->searchDatabase->getConditions(),
        );
        $this->assertIsString($this->searchDatabase->getConditions());
    }

    public function testSetAndGetConditionsWithoutConditions()
    {
        $this->searchDatabase->setConditions([]);
        $this->assertEquals('', $this->searchDatabase->getConditions());
    }

    public function testSearchSubstringUsesLikeMatchClauseWithConditions(): void
    {
        $dbHandle = $this->getMockBuilder(Sqlite3::class)->onlyMethods(['query', 'escape'])->getMock();
        $dbHandle->method('escape')->willReturnCallback(static fn(string $value): string => $value);
        $dbHandle
            ->expects($this->once())
            ->method('query')
            ->with($this->callback(static function (string $query): bool {
                return str_contains($query, "fd.thema LIKE '%rein%' ESCAPE '='")
                    && str_contains($query, "fd.content LIKE '%rein%' ESCAPE '='")
                    && str_contains($query, "AND fd.active = 'yes'")
                    && !str_contains($query, 'MATCH');
            }))
            ->willReturn(true);

        $searchDatabase = new SearchDatabase(new Configuration($dbHandle));
        $searchDatabase
            ->setTable('faqdata AS fd')
            ->setResultColumns(['fd.id AS id'])
            ->setMatchingColumns(['fd.thema', 'fd.content'])
            ->setConditions(['fd.active' => 'yes']);

        $this->assertTrue($searchDatabase->searchSubstring('rein'));
    }

    public function testGetMatchClause()
    {
        $this->searchDatabase->setMatchingColumns(['faqdata.author']);
        $this->assertEquals(
            " (faqdata.author LIKE '%Thorsten%' ESCAPE '=')",
            $this->searchDatabase->getMatchClause('Thorsten'),
        );
        $this->assertIsString($this->searchDatabase->getMatchClause('Thorsten'));
    }

    public function testGetMatchClauseWithTwoSearchTerms()
    {
        $this->searchDatabase->setMatchingColumns(['faqdata.author']);
        $this->assertEquals(
            " ((faqdata.author LIKE '%Thorsten%' ESCAPE '=') OR (faqdata.author LIKE '%Rinne%' ESCAPE '='))",
            $this->searchDatabase->getMatchClause('Thorsten Rinne'),
        );
        $this->assertIsString($this->searchDatabase->getMatchClause('Thorsten'));
    }

    public function testGetMatchClauseWithTwoColumns()
    {
        $this->searchDatabase->setMatchingColumns(['faqdata.author', 'faqdata.thema']);
        $this->assertEquals(
            " (faqdata.author LIKE '%Thorsten%' ESCAPE '=' OR faqdata.thema LIKE '%Thorsten%' ESCAPE '=')",
            $this->searchDatabase->getMatchClause('Thorsten'),
        );
        $this->assertIsString($this->searchDatabase->getMatchClause('Thorsten'));
    }

    /**
     * A user-supplied LIKE wildcard must be neutralised with the '=' escape
     * character declared in the ESCAPE clause, otherwise it stays an active
     * wildcard and broadens the match (LIKE wildcard injection).
     */
    public function testGetMatchClauseNeutralisesUserWildcards()
    {
        $this->searchDatabase->setMatchingColumns(['faqdata.author']);
        $this->assertEquals(
            " (faqdata.author LIKE '%100=%%' ESCAPE '=')",
            $this->searchDatabase->getMatchClause('100%'),
        );
        $this->assertEquals(
            " (faqdata.author LIKE '%a=_b%' ESCAPE '=')",
            $this->searchDatabase->getMatchClause('a_b'),
        );
    }

    /**
     * The escape character itself must be doubled so it cannot smuggle in an
     * escape sequence of the attacker's choosing.
     */
    public function testGetMatchClauseEscapesTheEscapeCharacter()
    {
        $this->searchDatabase->setMatchingColumns(['faqdata.author']);
        $this->assertEquals(
            " (faqdata.author LIKE '%a==b%' ESCAPE '=')",
            $this->searchDatabase->getMatchClause('a=b'),
        );
    }

    /**
     * Quote escaping and wildcard escaping must compose: the quote is doubled by
     * the driver escape and the '%' is still neutralised.
     */
    public function testGetMatchClauseComposesQuoteAndWildcardEscaping()
    {
        $this->searchDatabase->setMatchingColumns(['faqdata.author']);
        $this->assertEquals(
            " (faqdata.author LIKE '%O''Brien=%%' ESCAPE '=')",
            $this->searchDatabase->getMatchClause("O'Brien%"),
        );
    }

    /**
     * The visibility conditions are appended with AND after the match clause.
     * The whole match clause must be wrapped, otherwise AND binds only to the
     * last search word and inactive records leak for multi-word searches.
     */
    public function testMultiWordSearchDoesNotBypassConditions()
    {
        $dbHandle = new Sqlite3();
        $dbHandle->connect(':memory:', '', '');
        $dbHandle->query("CREATE TABLE faqdata (id INTEGER, thema TEXT, active TEXT)");
        $dbHandle->query("INSERT INTO faqdata VALUES (1, 'SECRETDRAFT question', 'no')");
        $dbHandle->query("INSERT INTO faqdata VALUES (2, 'public question', 'yes')");

        $search = new \phpMyFAQ\Search\Database\Sqlite3(new Configuration($dbHandle));
        $search->setTable('faqdata fd');
        $search->setResultColumns(['fd.id', 'fd.thema']);
        $search->setMatchingColumns(['fd.thema']);
        $search->setConditions(['fd.active' => 'yes']);

        foreach (['SECRETDRAFT', 'SECRETDRAFT zzzz', 'zzzz SECRETDRAFT'] as $term) {
            $result = $search->search($term);
            $this->assertSame([], $dbHandle->fetchAll($result), sprintf('Search "%s" leaked an inactive FAQ', $term));
        }

        $result = $search->search('public zzzz');
        $this->assertCount(1, $dbHandle->fetchAll($result));
    }

    public function testGetConditionsSupportsRangeOperators()
    {
        $this->searchDatabase->setConditions([
            'fd.active' => 'yes',
            'fd.date_start <=' => '20260101000000',
            'fd.date_end >=' => '20260101000000',
            'fd.id; DROP TABLE faqdata --' => 'x',
            'fd.id <>' => '1',
        ]);

        $this->assertEquals(
            " AND fd.active = 'yes' AND fd.date_start <= '20260101000000' AND fd.date_end >= '20260101000000'",
            $this->searchDatabase->getConditions(),
        );
    }
}
