<?php

namespace phpMyFAQ\Faq;

use phpMyFAQ\Category;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Language;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class QueryHelperTest extends TestCase
{
    use TestDatabaseTrait;

    private ?Configuration $previousConfiguration = null;

    /**
     * @throws Exception
     * @throws \PHPUnit\Framework\MockObject\Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        Database::setTablePrefix('');

        $configuration = new Configuration($dbHandle);
        $configuration->getAll();

        $reflection = new ReflectionClass(Configuration::class);
        $property = $reflection->getProperty('configuration');
        $this->previousConfiguration = $property->getValue();
        $property->setValue(null, $configuration);

        $language = new Language($configuration, $this->createStub(Session::class));
        $language->setLanguageWithDetection('language_en.php');

        $configuration->setLanguage($language);
    }

    protected function tearDown(): void
    {
        $reflection = new ReflectionClass(Configuration::class);
        $property = $reflection->getProperty('configuration');
        $property->setValue(null, $this->previousConfiguration);

        parent::tearDown();
    }

    public function testQueryPermissionWithoutGroupSupport(): void
    {
        $user = 42;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups, ReadScope::unrestricted());

        $expectedQuery = 'AND ( fdu.user_id = 42 OR fdu.user_id = -1 )';
        $this->assertEquals($expectedQuery, $queryHelper->queryPermission());
    }

    public function testQueryPermissionWithGroupSupport(): void
    {
        $user = 42;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups, ReadScope::unrestricted());

        $expectedQuery = 'AND fdg.group_id IN (1, 2, 3) AND ( fdu.user_id = -1 OR fdu.user_id = 42 )';
        $this->assertEquals($expectedQuery, $queryHelper->queryPermission(true));
    }

    /**
     * A FAQ restricted to a single user keeps the group row "all" (-1), which every requester matches. The
     * group clause must therefore never be able to satisfy the filter on its own.
     */
    public function testQueryPermissionWithGroupSupportRequiresUserAndGroupDimension(): void
    {
        $loggedIn = new QueryHelper(42, [-1], ReadScope::unrestricted())->queryPermission(true);
        $guest = new QueryHelper(-1, [-1], ReadScope::unrestricted())->queryPermission(true);

        $this->assertStringNotContainsString('OR fdg.group_id', $loggedIn);
        $this->assertStringContainsString('fdg.group_id IN (-1) AND', $loggedIn);
        $this->assertStringContainsString('fdg.group_id IN (-1) AND fdu.user_id = -1', $guest);
    }

    public function testQueryPermissionWithNegativeUserAndGroupSupport(): void
    {
        $user = -1;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups, ReadScope::unrestricted());

        $expectedQuery = 'AND fdg.group_id IN (1, 2, 3) AND fdu.user_id = -1';
        $this->assertEquals($expectedQuery, $queryHelper->queryPermission(true));
    }

    public function testQueryPermissionWithNegativeUserAndNoGroupSupport(): void
    {
        $user = -1;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups, ReadScope::unrestricted());

        $expectedQuery = 'AND fdu.user_id = -1';
        $this->assertEquals($expectedQuery, $queryHelper->queryPermission());
    }

    public function testGetQuery(): void
    {
        $user = -1;
        $groups = [1, 2, 3];
        $queryHelper = new QueryHelper($user, $groups, ReadScope::unrestricted());

        // Define the input values
        $queryType = 'export_pdf';
        $categoryId = 1;
        $bDownwards = true;
        $lang = 'en';
        $date = '2022-01-01';
        $faqId = 0;

        // Call the method under test
        $result = $queryHelper->getQuery($queryType, $categoryId, $bDownwards, $lang, $date, $faqId);

        // Define the expected SQL query string
        $expectedQuery =
            '
            SELECT
                fd.id AS id,
                fd.solution_id AS solution_id,
                fd.revision_id AS revision_id,
                fd.lang AS lang,
                fcr.category_id AS category_id,
                fd.status AS status,
                fd.sticky AS sticky,
                fd.keywords AS keywords,
                fd.thema AS thema,
                fd.content AS content,
                fd.author AS author,
                fd.email AS email,
                fd.comment AS comment,
                fd.updated AS updated,
                fd.notes AS notes,
                fv.visits AS visits,
                fv.last_visit AS last_visit
            FROM
                '
            . Database::getTablePrefix()
            . 'faqdata fd,
                '
            . Database::getTablePrefix()
            . 'faqvisits fv,
                '
            . Database::getTablePrefix()
            . "faqcategoryrelations fcr
            WHERE
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            AND fd.id = fv.id
            AND
                fd.lang = fv.lang AND (fcr.category_id = 1) AND fd.lang = 'en' AND fd.status = 'published'"
            . " AND fd.date_start <= '<now>' AND fd.date_end >= '<now>'"
            . ' AND EXISTS (SELECT 1 FROM faqdata_user pfdu WHERE pfdu.record_id = fd.id AND pfdu.user_id IN (-1))'
            . new CategoryReadGate($user, $groups)->toSqlFragment()
            . "
ORDER BY fcr.category_id, fd.id";

        // Perform the assertion
        // The publication window compares against the current time.
        $this->assertSame($expectedQuery, preg_replace("/'\\d{14}'/", "'<now>'", $result));
    }

    public function testGetCategoryIdWhereSequenceRecursesIntoChildren(): void
    {
        $queryHelper = new QueryHelper(-1, [1, 2, 3]);

        $category = $this->createMock(Category::class);
        $category
            ->method('getChildren')
            ->willReturnCallback(static function (int $categoryId): array {
                return match ($categoryId) {
                    1 => [2, 3],
                    2 => [4],
                    3, 4 => [],
                    default => [],
                };
            });

        $reflectionMethod = new \ReflectionMethod(QueryHelper::class, 'getCategoryIdWhereSequence');

        $result = $reflectionMethod->invoke($queryHelper, 1, $category);

        $this->assertSame(' OR fcr.category_id = 2 OR fcr.category_id = 4 OR fcr.category_id = 3', $result);
    }

    public function testQueryPermissionNormalizesGroupIds(): void
    {
        $queryHelper = new QueryHelper(-1, ['1) OR 1=1 -- ', '2']);

        $this->assertSame('AND fdg.group_id IN (1, 2) AND fdu.user_id = -1', $queryHelper->queryPermission(true));
    }

    public function testQueryPermissionExistsAllWithoutGroupSupport(): void
    {
        $queryHelper = new QueryHelper(42, [1, 2, 3], ReadScope::unrestricted());

        $this->assertSame(
            'AND EXISTS (SELECT 1 FROM faqdata_user pfdu '
            . 'WHERE pfdu.record_id = fd.id AND pfdu.user_id IN (-1, 42))',
            $queryHelper->queryPermissionExistsAll(),
        );
    }

    public function testQueryPermissionExistsAllForGuestWithoutGroupSupport(): void
    {
        $queryHelper = new QueryHelper(-1, [1, 2, 3]);

        $this->assertSame(
            'AND EXISTS (SELECT 1 FROM faqdata_user pfdu '
            . 'WHERE pfdu.record_id = fd.id AND pfdu.user_id IN (-1))',
            $queryHelper->queryPermissionExistsAll(),
        );
    }

    public function testQueryPermissionExistsAllWithGroupSupport(): void
    {
        $queryHelper = new QueryHelper(42, [1, 2, 3], ReadScope::unrestricted());

        $this->assertSame(
            'AND EXISTS (SELECT 1 FROM faqdata_user pfdu '
            . 'WHERE pfdu.record_id = fd.id AND pfdu.user_id IN (-1, 42)) '
            . 'AND EXISTS (SELECT 1 FROM faqdata_group pfdg '
            . 'WHERE pfdg.record_id = fd.id AND pfdg.group_id IN (1, 2, 3))',
            $queryHelper->queryPermissionExistsAll(true),
        );
    }

    public function testQueryPermissionExistsAllForGuestWithGroupSupport(): void
    {
        $queryHelper = new QueryHelper(-1, [7]);

        $this->assertSame(
            'AND EXISTS (SELECT 1 FROM faqdata_user pfdu '
            . 'WHERE pfdu.record_id = fd.id AND pfdu.user_id IN (-1)) '
            . 'AND EXISTS (SELECT 1 FROM faqdata_group pfdg '
            . 'WHERE pfdg.record_id = fd.id AND pfdg.group_id IN (7))',
            $queryHelper->queryPermissionExistsAll(true),
        );
    }

    public function testQueryPermissionExistsAllNormalizesGroupIds(): void
    {
        $queryHelper = new QueryHelper(-1, ['1) OR 1=1 -- ', '2']);

        $this->assertStringContainsString('pfdg.group_id IN (1, 2)', $queryHelper->queryPermissionExistsAll(true));
    }

    /**
     * A known user must never fall through to an unrestricted read gate by omission — the
     * scope has to be resolved where the requester became known and passed in explicitly.
     */
    public function testKnownUserWithoutReadScopeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new QueryHelper(42, [1, 2, 3]);
    }

    public function testGetQueryRestrictsToTheGivenFaqDateAndApprovalStatus(): void
    {
        $queryHelper = new QueryHelper(-1, [1], ReadScope::unrestricted());

        $query = $queryHelper->getQuery(QueryHelper::FAQ_QUERY_TYPE_APPROVAL, 0, false, 'en', '2026%', 42);

        $this->assertStringContainsString("fd.id = '42' AND", $query);
        $this->assertStringContainsString("fd.updated LIKE '2026%'", $query);
        $this->assertStringContainsString("fd.status != 'published'", $query);
        $this->assertStringNotContainsString('fcr.category_id =', $query);
        $this->assertStringEndsWith("ORDER BY fcr.category_id, fd.id", $query);
    }

    public function testGetQueryForTheJsonExportOrdersByCategoryAndId(): void
    {
        $queryHelper = new QueryHelper(-1, [1], ReadScope::unrestricted());

        $query = $queryHelper->getQuery(QueryHelper::FAQ_QUERY_TYPE_EXPORT_JSON, 0, false, '', '', 0);

        $this->assertStringContainsString("fd.status = 'published'", $query);
        $this->assertStringEndsWith("ORDER BY fcr.category_id, fd.id", $query);
    }

    /**
     * Seeds one published FAQ in category 1 together with its record ACL.
     */
    private function seedFaq(
        int $faqId,
        int $userId,
        int $groupId = -1,
        string $dateStart = '00000000000000',
        string $dateEnd = '99991231235959',
    ): void {
        $database = Configuration::getConfigurationInstance()->getDb();
        $database->query(sprintf(
            'INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, thema, content, author, email,'
            . " updated, date_start, date_end) VALUES (%d, 'en', %d, 0, 'published', 0, 'Question %d', 'body',"
            . " 'Author', 'author@example.org', '20260101120000', '%s', '%s')",
            $faqId,
            1000 + $faqId,
            $faqId,
            $dateStart,
            $dateEnd,
        ));
        $database->query(sprintf("INSERT INTO faqvisits (id, lang, visits, last_visit) VALUES (%d, 'en', 1, 1)", $faqId));
        $database->query(sprintf(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (1, 'en', %d, 'en')",
            $faqId,
        ));
        $database->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, %d)', $faqId, $userId));
        $database->query(sprintf('INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, %d)', $faqId, $groupId));
    }

    /**
     * @return list<int>
     */
    private function exportedFaqIds(QueryHelper $queryHelper): array
    {
        $database = Configuration::getConfigurationInstance()->getDb();
        $result = $database->query($queryHelper->getQuery(QueryHelper::FAQ_QUERY_TYPE_EXPORT_JSON, 0, true, '', ''));

        $ids = [];
        while (($row = $database->fetchObject($result)) instanceof \stdClass) {
            $ids[] = (int) $row->id;
        }

        return $ids;
    }

    public function testExportQueryOmitsFaqsRestrictedToAnotherUser(): void
    {
        $this->seedFaq(1, userId: -1);
        $this->seedFaq(2, userId: 4);

        $this->assertSame([1], $this->exportedFaqIds(new QueryHelper(-1, [-1])));
        $this->assertSame([1], $this->exportedFaqIds(new QueryHelper(8, [-1], ReadScope::unrestricted())));
        $this->assertSame([1, 2], $this->exportedFaqIds(new QueryHelper(4, [-1], ReadScope::unrestricted())));
    }

    public function testExportQueryOmitsFaqsRestrictedToAnotherGroupWithGroupSupport(): void
    {
        Configuration::getConfigurationInstance()->set('security.permLevel', 'medium');
        $this->seedFaq(1, userId: -1);
        $this->seedFaq(2, userId: -1, groupId: 7);

        $this->assertSame([1], $this->exportedFaqIds(new QueryHelper(8, [-1, 201], ReadScope::unrestricted())));
        $this->assertSame([1, 2], $this->exportedFaqIds(new QueryHelper(8, [-1, 7], ReadScope::unrestricted())));
    }

    public function testExportQueryOmitsPublishedFaqsOutsideTheirPublicationWindow(): void
    {
        $this->seedFaq(1, userId: -1);
        $this->seedFaq(2, userId: -1, dateStart: '99990101000000');
        $this->seedFaq(3, userId: -1, dateEnd: '20000101000000');

        $this->assertSame([1], $this->exportedFaqIds(new QueryHelper(-1, [-1])));
    }

    public function testExportQueryOmitsFaqsOfACategoryRestrictedToAnotherGroup(): void
    {
        $configuration = Configuration::getConfigurationInstance();
        $configuration->set('security.permLevel', 'medium');
        $this->seedFaq(1, userId: -1);
        $configuration->getDb()->query('DELETE FROM faqcategory_group WHERE category_id = 1');
        $configuration->getDb()->query('INSERT INTO faqcategory_group (category_id, group_id) VALUES (1, 7)');

        $this->assertSame([], $this->exportedFaqIds(new QueryHelper(-1, [-1])));
        $this->assertSame([], $this->exportedFaqIds(new QueryHelper(8, [-1, 201], ReadScope::unrestricted())));
        $this->assertSame([1], $this->exportedFaqIds(new QueryHelper(8, [-1, 7], ReadScope::unrestricted())));
    }
}
