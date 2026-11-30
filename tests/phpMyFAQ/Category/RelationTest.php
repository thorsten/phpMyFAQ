<?php

namespace phpMyFAQ\Category;

use phpMyFAQ\Category;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Language;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Class RelationTest
 */
#[AllowMockObjectsWithoutExpectations]
class RelationTest extends TestCase
{
    private Relation $relation;
    private Configuration $configurationMock;
    private Category $categoryMock;
    private DatabaseDriver $databaseMock;
    private Language $languageMock;

    protected function setUp(): void
    {
        $this->databaseMock = $this->createMock(DatabaseDriver::class);
        $this->configurationMock = $this->createMock(Configuration::class);
        $this->categoryMock = $this->createMock(Category::class);
        $this->languageMock = $this->createMock(Language::class);

        $this->configurationMock->method('getDb')->willReturn($this->databaseMock);
        $this->configurationMock->method('getLanguage')->willReturn($this->languageMock);

        $this->relation = new Relation($this->configurationMock, $this->categoryMock);
    }

    public function testConstructor(): void
    {
        $this->assertInstanceOf(Relation::class, $this->relation);
    }

    public function testSetGroups(): void
    {
        $groups = [1, 2, 3];
        $result = $this->relation->setGroups($groups);

        $this->assertInstanceOf(Relation::class, $result);
        $this->assertSame($this->relation, $result);
    }

    public function testSetGroupsChaining(): void
    {
        $groups1 = [1, 2];
        $groups2 = [3, 4];

        $result = $this->relation->setGroups($groups1)->setGroups($groups2);
        $this->assertInstanceOf(Relation::class, $result);
    }

    public function testGetCategoryFaqsMatrixEmpty(): void
    {
        Database::setTablePrefix('test_');

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains('SELECT'))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->with('query_result')->willReturn(0);

        $result = $this->relation->getCategoryFaqsMatrix();
        $this->assertEquals([], $result);
    }

    public function testGetCategoryFaqsMatrixWithData(): void
    {
        Database::setTablePrefix('test_');

        $this->databaseMock->expects($this->once())->method('query')->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(2);

        $row1 = new stdClass();
        $row1->id_cat = 1;
        $row1->id = 10;

        $row2 = new stdClass();
        $row2->id_cat = 2;
        $row2->id = 20;

        $this->databaseMock
            ->expects($this->exactly(3))
            ->method('fetchObject')
            ->willReturnOnConsecutiveCalls($row1, $row2, false);

        $result = $this->relation->getCategoryFaqsMatrix();

        $expected = [
            1 => [10 => true],
            2 => [20 => true],
        ];

        $this->assertEquals($expected, $result);
    }

    public function testGetCategoryFaqsMatrixMultipleFaqsPerCategory(): void
    {
        Database::setTablePrefix('test_');

        $this->databaseMock->expects($this->once())->method('query')->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(3);

        $row1 = new stdClass();
        $row1->id_cat = 1;
        $row1->id = 10;

        $row2 = new stdClass();
        $row2->id_cat = 1;
        $row2->id = 11;

        $row3 = new stdClass();
        $row3->id_cat = 2;
        $row3->id = 20;

        $this->databaseMock
            ->expects($this->exactly(4))
            ->method('fetchObject')
            ->willReturnOnConsecutiveCalls($row1, $row2, $row3, false);

        $result = $this->relation->getCategoryFaqsMatrix();

        $expected = [
            1 => [10 => true, 11 => true],
            2 => [20 => true],
        ];

        $this->assertEquals($expected, $result);
    }

    public function testGetCategoryWithFaqsBasicPermissions(): void
    {
        Database::setTablePrefix('test_');

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.permLevel')
            ->willReturn('basic');

        $this->categoryMock->method('getUser')->willReturn(42);
        $this->languageMock->method('getLanguage')->willReturn('en');

        $this->databaseMock->expects($this->once())->method('escape')->with('en')->willReturn('en');

        // Basic mode applied no ACL at all, so user-restricted FAQs and categories were counted.
        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->logicalAnd(
                $this->stringContains("fd.lang = 'en'"),
                $this->stringContains('count(DISTINCT fcr.record_id)'),
                $this->stringContains('( fdu.user_id = -1 OR fdu.user_id = 42 )'),
                $this->stringContains('( fcu.user_id IS NULL OR fcu.user_id = -1 OR fcu.user_id = 42 )'),
                $this->logicalNot($this->stringContains('fcg.group_id')),
            ))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(1);

        $categoryRow = new stdClass();
        $categoryRow->id = 1;
        $categoryRow->parent_id = 0;
        $categoryRow->category_name = 'Test Category';
        $categoryRow->description = 'Test Description';
        $categoryRow->number = 5;

        $this->databaseMock
            ->expects($this->exactly(2))
            ->method('fetchObject')
            ->willReturnOnConsecutiveCalls($categoryRow, false);

        $result = $this->relation->getCategoryWithFaqs();

        $expected = [
            1 => [
                'category_id' => 1,
                'parent_id' => 0,
                'name' => 'Test Category',
                'description' => 'Test Description',
                'faqs' => 5,
            ],
        ];

        $this->assertEquals($expected, $result);
    }

    public function testGetCategoryWithFaqsAdvancedPermissionsWithUser(): void
    {
        Database::setTablePrefix('test_');

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.permLevel')
            ->willReturn('medium');

        $this->categoryMock->method('getUser')->willReturn(42);
        $this->categoryMock->method('getGroups')->willReturn([1, 2, 3]);
        $this->languageMock->method('getLanguage')->willReturn('de');

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->logicalAnd(
                $this->stringContains('fdg.group_id IN (1, 2, 3) AND ( fdu.user_id = -1 OR fdu.user_id = 42 )'),
                $this->stringContains('fcg.group_id IN (1, 2, 3)'),
                $this->stringContains('( fcu.user_id IS NULL OR fcu.user_id = -1 OR fcu.user_id = 42 )'),
            ))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(0);

        $result = $this->relation->getCategoryWithFaqs();
        $this->assertEquals([], $result);
    }

    public function testGetCategoryWithFaqsAdvancedPermissionsGuestUser(): void
    {
        Database::setTablePrefix('test_');

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.permLevel')
            ->willReturn('medium');

        $this->categoryMock->method('getUser')->willReturn(-1);

        $this->categoryMock->method('getGroups')->willReturn([1, 2]);

        $this->languageMock->method('getLanguage')->willReturn('');

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->logicalAnd(
                $this->stringContains('fdg.group_id IN (1, 2) AND fdu.user_id = -1'),
                $this->stringContains('fcg.group_id IN (1, 2)'),
                $this->stringContains('( fcu.user_id IS NULL OR fcu.user_id = -1 OR fcu.user_id = -1 )'),
            ))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(0);

        $result = $this->relation->getCategoryWithFaqs();
        $this->assertEquals([], $result);
    }

    public function testGetCategoryWithFaqsEscapesLanguageAndNormalizesGroups(): void
    {
        Database::setTablePrefix('test_');

        $this->configurationMock
            ->expects($this->once())
            ->method('get')
            ->with('security.permLevel')
            ->willReturn('medium');

        $this->categoryMock->method('getUser')->willReturn(-1);
        $this->categoryMock->method('getGroups')->willReturn(['1) OR 1=1 -- ', '2']);
        $this->languageMock->method('getLanguage')->willReturn("en' OR 1=1 -- ");

        $this->databaseMock
            ->expects($this->once())
            ->method('escape')
            ->with("en' OR 1=1 -- ")
            ->willReturn("en'' OR 1=1 -- ");

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->logicalAnd(
                $this->stringContains('fdg.group_id IN (1, 2)'),
                $this->stringContains("fd.lang = 'en'' OR 1=1 -- '"),
            ))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(0);

        $this->assertSame([], $this->relation->getCategoryWithFaqs());
    }

    public function testGetNumberOfFaqsPerCategoryWithoutRestriction(): void
    {
        Database::setTablePrefix('test_');

        $this->languageMock->method('getLanguage')->willReturn('en');

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains('COUNT(fcr.record_id) AS number'))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(1);

        $row = new stdClass();
        $row->category_id = 1;
        $row->number = 10;

        $this->databaseMock
            ->expects($this->exactly(2))
            ->method('fetchObject')
            ->willReturnOnConsecutiveCalls($row, false);

        $result = $this->relation->getNumberOfFaqsPerCategory();

        $expected = [1 => 10];
        $this->assertEquals($expected, $result);
    }

    public function testGetNumberOfFaqsPerCategoryWithRestriction(): void
    {
        Database::setTablePrefix('test_');

        // Set groups first
        $this->relation->setGroups([5]);

        $this->languageMock->method('getLanguage')->willReturn('de');

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains('fdg.group_id = 5'))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(2);

        $row1 = new stdClass();
        $row1->category_id = 1;
        $row1->number = 5;

        $row2 = new stdClass();
        $row2->category_id = 2;
        $row2->number = 8;

        $this->databaseMock
            ->expects($this->exactly(3))
            ->method('fetchObject')
            ->willReturnOnConsecutiveCalls($row1, $row2, false);

        $result = $this->relation->getNumberOfFaqsPerCategory(true);

        $expected = [1 => 5, 2 => 8];
        $this->assertEquals($expected, $result);
    }

    public function testGetNumberOfFaqsPerCategoryOnlyActive(): void
    {
        Database::setTablePrefix('test_');

        $this->languageMock->method('getLanguage')->willReturn('');

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains("AND fd.status = 'published'"))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(0);

        $result = $this->relation->getNumberOfFaqsPerCategory(false, true);
        $this->assertEquals([], $result);
    }

    public function testGetNumberOfFaqsPerCategoryWithRestrictionAndOnlyActive(): void
    {
        Database::setTablePrefix('test_');

        // Set groups first
        $this->relation->setGroups([3]);

        $this->languageMock->method('getLanguage')->willReturn('fr');

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->logicalAnd(
                $this->stringContains('fdg.group_id = 3'),
                $this->stringContains("fd.status = 'published'"),
            ))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(0);

        $result = $this->relation->getNumberOfFaqsPerCategory(true, true);
        $this->assertEquals([], $result);
    }

    public function testGetNumberOfFaqsPerCategoryEmptyLanguage(): void
    {
        Database::setTablePrefix('test_');

        $this->languageMock->method('getLanguage')->willReturn('');

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains('COUNT(fcr.record_id) AS number'))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('numRows')->willReturn(0);

        $result = $this->relation->getNumberOfFaqsPerCategory();
        $this->assertEquals([], $result);
    }

    public function testDeleteEscapesCategoryLanguage(): void
    {
        Database::setTablePrefix('test_');

        $this->databaseMock
            ->expects($this->once())
            ->method('escape')
            ->with("en' OR 1=1 -- ")
            ->willReturn("en'' OR 1=1 -- ");

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains("category_lang = 'en'' OR 1=1 -- '"))
            ->willReturn(true);

        $this->assertTrue($this->relation->delete(1, "en' OR 1=1 -- "));
    }

    public function testDeleteEscapesLanguageToPreventSqlInjection(): void
    {
        Database::setTablePrefix('test_');

        $malicious = "en' AND SLEEP(1)-- -";
        $escaped = "en\\' AND SLEEP(1)-- -";

        $this->databaseMock->expects($this->once())->method('escape')->with($malicious)->willReturn($escaped);

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains("category_lang = '" . $escaped . "'"))
            ->willReturn(true);

        $this->assertTrue($this->relation->delete(42, $malicious));
    }

    public function testDeleteForAllLanguagesDoesNotAppendLanguageClause(): void
    {
        Database::setTablePrefix('test_');

        $this->databaseMock->expects($this->never())->method('escape');

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->logicalAnd(
                $this->stringContains('category_id = 42'),
                $this->logicalNot($this->stringContains('category_lang')),
            ))
            ->willReturn(true);

        $this->assertTrue($this->relation->delete(42, 'en', true));
    }

    public function testGetCategoriesEscapesLanguageToPreventSqlInjection(): void
    {
        Database::setTablePrefix('test_');

        $malicious = "en' OR 1=1-- -";
        $escaped = "en\\' OR 1=1-- -";

        $this->databaseMock->expects($this->once())->method('escape')->with($malicious)->willReturn($escaped);

        $this->databaseMock
            ->expects($this->once())
            ->method('query')
            ->with($this->stringContains("record_lang = '" . $escaped . "'"))
            ->willReturn('query_result');

        $this->databaseMock->expects($this->once())->method('fetchObject')->willReturn(false);

        $this->assertSame([], $this->relation->getCategories(1, $malicious));
    }

    public function testGetCategoriesReturnsTheLinkedCategoriesKeyedById(): void
    {
        $this->databaseMock->method('escape')->willReturnArgument(0);
        $this->databaseMock->method('query')->willReturn('query_result');

        $first = new stdClass();
        $first->category_id = '3';
        $first->category_lang = 'en';
        $second = new stdClass();
        $second->category_id = 5;
        $second->category_lang = 'de';

        $this->databaseMock->method('fetchObject')->willReturnOnConsecutiveCalls($first, $second, false);

        $this->assertSame(
            [
                3 => ['category_id' => 3, 'category_lang' => 'en'],
                5 => ['category_id' => 5, 'category_lang' => 'de'],
            ],
            $this->relation->getCategories(1, 'en'),
        );
    }

    public function testGetCategoryIdsForAllLanguagesIgnoresTheRecordLanguage(): void
    {
        $queries = [];
        $this->databaseMock
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$queries): string {
                $queries[] = $query;
                return 'query_result';
            });

        $first = new stdClass();
        $first->category_id = '9';
        $second = new stdClass();
        $second->category_id = 5;
        $duplicate = new stdClass();
        $duplicate->category_id = 9;

        $this->databaseMock->method('fetchObject')->willReturnOnConsecutiveCalls($first, $second, $duplicate, false);

        $this->assertSame([9, 5], $this->relation->getCategoryIdsForAllLanguages(42));
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('record_id = 42', $queries[0]);
        $this->assertStringNotContainsString('record_lang', $queries[0]);
    }

    public function testAddSkipsRelationsThatAlreadyExist(): void
    {
        $this->databaseMock->method('escape')->willReturnArgument(0);

        $queries = [];
        $this->databaseMock
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$queries): bool {
                $queries[] = $query;
                return true;
            });
        // the relation to category 1 exists already, the one to category 2 does not
        $this->databaseMock->method('numRows')->willReturnOnConsecutiveCalls(1, 0);

        $this->assertTrue($this->relation->add([1, 2], 42, 'en'));

        $inserts = array_values(array_filter($queries, static fn(string $query): bool => str_starts_with(
            $query,
            'INSERT',
        )));
        $this->assertCount(1, $inserts);
        $this->assertStringContainsString("VALUES (2, 'en', 42, 'en')", $inserts[0]);

        // The existence check runs on every FAQ save and must be valid on SQL Server too.
        foreach ($queries as $query) {
            $this->assertStringNotContainsString('LIMIT', $query);
        }
    }

    public function testGetAggregatedFaqNumbersReusesTotalsOfAlreadyProcessedChildren(): void
    {
        // the child is listed before its parent, so it is aggregated first and then reused
        $categories = [
            ['category_id' => 2, 'parent_id' => 1, 'faqs' => 3],
            ['category_id' => 1, 'parent_id' => 0, 'faqs' => 1],
            ['category_id' => 3, 'parent_id' => 2, 'faqs' => 2],
        ];

        $this->assertSame([2 => 5, 1 => 6, 3 => 2], $this->relation->getAggregatedFaqNumbers($categories));
    }

    protected function tearDown(): void
    {
        // Reset table prefix if needed
        Database::setTablePrefix('');
    }
}
