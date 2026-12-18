<?php

declare(strict_types=1);

namespace phpMyFAQ\Search;

use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/**
 * A search hit must not leak the question of a FAQ whose category the requester may not enter.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass(SearchResultSet::class)]
#[UsesNamespace('phpMyFAQ')]
final class SearchResultSetCategoryPermissionTest extends TestCase
{
    use CategoryAccessTestTrait;
    use TestDatabaseTrait;

    private const int PUBLIC_CATEGORY = 201;
    private const int RESTRICTED_CATEGORY = 202;

    private Configuration $configuration;

    private Sqlite3 $database;

    protected function setUp(): void
    {
        parent::setUp();

        new ReflectionProperty(Configuration::class, 'configuration')->setValue(null, null);

        $this->database = $this->connectToTestDatabaseCopy(new Sqlite3());
        $this->configuration = new Configuration($this->database);
        $this->configuration->set('security.permLevel', 'medium');

        $this->grantCategoryAccess($this->database, self::PUBLIC_CATEGORY);
        $this->grantCategoryAccess($this->database, self::RESTRICTED_CATEGORY, groupId: 5);
    }

    private function seedUnrestrictedFaq(int $faqId, string $language, int $categoryId): void
    {
        $this->database->query(sprintf(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end, created, notes, sticky_order)
             VALUES (%d, '%s', %d, 0, 'published', 0, '', 'Question', 'Answer', 'Author', 'author@example.com', 'y', '20260301010101', '00000000000000', '99991231235959', '2026-03-01 01:01:01', '', 0)",
            $faqId,
            $language,
            $faqId,
        ));
        $this->database->query(sprintf(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, '%s', %d, '%s')",
            $categoryId,
            $language,
            $faqId,
            $language,
        ));
        $this->database->query(sprintf('DELETE FROM faqdata_user WHERE record_id = %d', $faqId));
        $this->database->query(sprintf('DELETE FROM faqdata_group WHERE record_id = %d', $faqId));
        $this->database->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, -1)', $faqId));
        $this->database->query(sprintf('INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, -1)', $faqId));
    }

    private function hit(int $faqId, string $language, int $categoryId): stdClass
    {
        $hit = new stdClass();
        $hit->id = $faqId;
        $hit->lang = $language;
        $hit->category_id = $categoryId;
        $hit->question = 'Question';
        $hit->answer = 'Answer';

        return $hit;
    }

    /**
     * @param list<stdClass> $hits
     * @return list<string> "<id>-<language>" of every hit the anonymous requester gets
     */
    private function reviewedHits(array $hits): array
    {
        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('getUserId')->willReturn(-1);
        $currentUser->method('isLoggedIn')->willReturn(false);

        $resultSet = new SearchResultSet($currentUser, new Permission($this->configuration), $this->configuration);
        $resultSet->reviewResultSet($hits);

        return array_map(
            static fn(stdClass $hit): string => $hit->id . '-' . $hit->lang,
            $resultSet->getResultSet(),
        );
    }

    /**
     * The category of the hit ends up in the URL: a hit that names the restricted category of a
     * FAQ which is also public is pointed at the public category, which the FAQ page accepts.
     */
    public function testHitNamingARestrictedCategoryIsPointedAtAReadableOne(): void
    {
        $this->seedUnrestrictedFaq(310, 'en', self::PUBLIC_CATEGORY);
        $this->database->query(sprintf(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, 'en', 310, 'en')",
            self::RESTRICTED_CATEGORY,
        ));

        $resultSet = $this->reviewedResultSet(-1);
        $resultSet->reviewResultSet([$this->hit(310, 'en', self::RESTRICTED_CATEGORY)]);

        self::assertCount(1, $resultSet->getResultSet());
        self::assertSame(self::PUBLIC_CATEGORY, $resultSet->getResultSet()[0]->category_id);
    }

    /**
     * The edit suggestions of the administration come from the edit scope, not from the categories
     * readers may enter: a FAQ only in a restricted category stays.
     */
    public function testAdministrationReviewKeepsAFaqOnlyInARestrictedCategory(): void
    {
        $this->seedUnrestrictedFaq(311, 'en', self::RESTRICTED_CATEGORY);

        $resultSet = $this->reviewedResultSet(-1);
        $resultSet->reviewAdministrationResultSet([$this->hit(311, 'en', self::RESTRICTED_CATEGORY)]);

        self::assertCount(1, $resultSet->getResultSet());
        self::assertSame(self::RESTRICTED_CATEGORY, $resultSet->getResultSet()[0]->category_id);
    }

    private function reviewedResultSet(int $userId): SearchResultSet
    {
        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('getUserId')->willReturn($userId);
        $currentUser->method('isLoggedIn')->willReturn(false);

        return new SearchResultSet($currentUser, new Permission($this->configuration), $this->configuration);
    }

    public function testHitInARestrictedCategoryIsDropped(): void
    {
        $this->seedUnrestrictedFaq(301, 'en', self::PUBLIC_CATEGORY);
        $this->seedUnrestrictedFaq(302, 'en', self::RESTRICTED_CATEGORY);

        self::assertSame(['301-en'], $this->reviewedHits([
            $this->hit(301, 'en', self::PUBLIC_CATEGORY),
            $this->hit(302, 'en', self::RESTRICTED_CATEGORY),
        ]));
    }

    public function testHitWithoutACategoryIsDropped(): void
    {
        $this->seedUnrestrictedFaq(303, 'en', self::PUBLIC_CATEGORY);
        $this->database->query('DELETE FROM faqcategoryrelations WHERE record_id = 303');

        self::assertSame([], $this->reviewedHits([$this->hit(303, 'en', self::PUBLIC_CATEGORY)]));
    }

    /**
     * Categories are assigned per translation: the public German one must not open the English one.
     */
    public function testPublicTranslationDoesNotOpenTheRestrictedOne(): void
    {
        $this->seedUnrestrictedFaq(304, 'de', self::PUBLIC_CATEGORY);
        $this->seedUnrestrictedFaq(304, 'en', self::RESTRICTED_CATEGORY);

        self::assertSame([], $this->reviewedHits([$this->hit(304, 'en', self::RESTRICTED_CATEGORY)]));
        self::assertSame(['304-de'], $this->reviewedHits([$this->hit(304, 'de', self::PUBLIC_CATEGORY)]));
    }

    /**
     * A search backend may not report the language of a hit; any readable translation then counts.
     */
    public function testHitWithoutALanguageIsKeptWhenATranslationIsReadable(): void
    {
        $this->seedUnrestrictedFaq(305, 'en', self::PUBLIC_CATEGORY);
        $hit = $this->hit(305, '', self::PUBLIC_CATEGORY);

        self::assertSame(['305-'], $this->reviewedHits([$hit]));
    }
}
