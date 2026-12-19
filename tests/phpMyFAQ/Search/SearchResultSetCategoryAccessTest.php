<?php

namespace phpMyFAQ\Search;

use phpMyFAQ\Configuration;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A search hit of a FAQ whose categories do not admit the requester must not disclose its question.
 */
#[AllowMockObjectsWithoutExpectations]
class SearchResultSetCategoryAccessTest extends TestCase
{
    use TestDatabaseTrait;

    private const int FAQ_ID = 9401;
    private const int CATEGORY_ID = 9402;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->configuration->set('security.permLevel', 'medium');

        $database = $this->configuration->getDb();
        $database->query(sprintf(
            'INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content,'
            . ' author, email, comment, updated, date_start, date_end, created, notes, sticky_order)'
            . " VALUES (%d, 'en', %d, 0, 'published', 0, '', 'Confidential question', 'Answer', 'Author',"
            . " 'author@example.com', 'y', '20260301010101', '00000000000000', '99991231235959',"
            . " '2026-03-01 01:01:01', '', 0)",
            self::FAQ_ID,
            self::FAQ_ID,
        ));
        $database->query(sprintf(
            "INSERT INTO faqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, 'en', %d, 'en')",
            self::CATEGORY_ID,
            self::FAQ_ID,
        ));
        $database->query(sprintf(
            'INSERT INTO faqcategory_group (category_id, group_id) VALUES (%d, 10)',
            self::CATEGORY_ID,
        ));
    }

    /**
     * @param int[] $groups
     * @return stdClass[]
     */
    private function reviewHitAs(array $groups): array
    {
        $userPermission = $this->createStub(MediumPermission::class);
        $userPermission->method('getUserGroups')->willReturn($groups);

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->method('getUserId')->willReturn(-1);
        $currentUser->perm = $userPermission;

        // The record itself is open to everybody
        $faqPermission = $this->createStub(Permission::class);
        $faqPermission->method('get')->willReturn([-1]);

        $hit = new stdClass();
        $hit->id = self::FAQ_ID;
        $hit->lang = 'en';
        $hit->category_id = self::CATEGORY_ID;
        $hit->question = 'Confidential question';
        $hit->answer = 'Answer';
        $hit->score = 1;

        $searchResultSet = new SearchResultSet($currentUser, $faqPermission, $this->configuration);
        $searchResultSet->reviewResultSet([$hit]);

        return $searchResultSet->getResultSet();
    }

    public function testReviewResultSetDropsAHitOfACategoryRestrictedToAnotherGroup(): void
    {
        $this->assertSame([], $this->reviewHitAs([-1]));
        $this->assertSame([], $this->reviewHitAs([-1, 99]));
    }

    public function testReviewResultSetKeepsAHitOfACategoryTheRequesterIsAMemberOf(): void
    {
        $this->assertCount(1, $this->reviewHitAs([-1, 10]));
    }
}
