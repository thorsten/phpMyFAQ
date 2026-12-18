<?php

declare(strict_types=1);

namespace phpMyFAQ\Administration;

use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Faq\QueryHelper;
use phpMyFAQ\Faq\ReadScope;
use phpMyFAQ\Faq\StatusScope;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReportRepository::class)]
#[UsesNamespace('phpMyFAQ')]
final class ReportRepositoryTest extends TestCase
{
    use CategoryAccessTestTrait;
    use TestDatabaseTrait;

    private Sqlite3 $dbHandle;

    private ReportRepository $repository;

    protected function setUp(): void
    {
        $configuration = $this->createTestConfiguration();
        $database = $configuration->getDb();
        self::assertInstanceOf(Sqlite3::class, $database);
        $this->dbHandle = $database;

        $this->repository = new ReportRepository($configuration);
    }

    /**
     * Every FAQ, as a requester without any restriction sees them.
     *
     * @return array<int, \stdClass>
     */
    private function fetchAll(): array
    {
        return $this->repository->fetchAllReportData(
            new QueryHelper(-1, [-1], ReadScope::unrestricted()),
            StatusScope::any(),
        );
    }

    private function insertFaq(
        int $id,
        string $lang,
        string $question,
        string $author,
        int $sticky = 0,
        string $status = 'published',
        int $userId = -1,
    ): void {
        $this->dbHandle->query(sprintf(
            "INSERT INTO %sfaqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, "
            . "comment, updated, date_start, date_end, notes) VALUES (%d, '%s', %d, 0, '%s', %d, '', '%s', 'content', '%s', "
            . "'author@example.org', 'y', '20250101120000', '00000000000000', '99991231235959', '')",
            Database::getTablePrefix(),
            $id,
            $lang,
            1000 + $id,
            $status,
            $sticky,
            $this->dbHandle->escape($question),
            $this->dbHandle->escape($author),
        ));
        // Every stored FAQ carries its record ACL; -1 opens it to all users.
        $this->dbHandle->query(sprintf(
            'INSERT OR IGNORE INTO %sfaqdata_user (record_id, user_id) VALUES (%d, %d)',
            Database::getTablePrefix(),
            $id,
            $userId,
        ));
    }

    private function insertCategory(int $id, string $lang, int $parentId, string $name): void
    {
        $this->dbHandle->query(sprintf(
            "INSERT INTO %sfaqcategories (id, lang, parent_id, name, description, user_id, group_id, active, show_home, image) "
            . "VALUES (%d, '%s', %d, '%s', '', 1, -1, 1, 1, '')",
            Database::getTablePrefix(),
            $id,
            $lang,
            $parentId,
            $this->dbHandle->escape($name),
        ));
    }

    private function relate(int $categoryId, int $faqId, string $lang): void
    {
        $this->dbHandle->query(sprintf(
            "INSERT INTO %sfaqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, '%s', %d, '%s')",
            Database::getTablePrefix(),
            $categoryId,
            $lang,
            $faqId,
            $lang,
        ));
        // The category is open to everyone, so the record ACL and the status decide.
        $this->grantCategoryAccess($this->dbHandle, $categoryId);
    }

    private function insertVisits(int $faqId, string $lang, int $visits): void
    {
        $this->dbHandle->query(sprintf(
            "INSERT INTO %sfaqvisits (id, lang, visits, last_visit) VALUES (%d, '%s', %d, %d)",
            Database::getTablePrefix(),
            $faqId,
            $lang,
            $visits,
            time(),
        ));
    }

    public function testReturnsEmptyArrayWithoutFaqs(): void
    {
        $this->assertSame([], $this->fetchAll());
    }

    public function testReturnsOneRowPerFaqOrderedById(): void
    {
        $this->insertFaq(2, 'en', 'Second', 'Bob');
        $this->insertFaq(1, 'en', 'First', 'Alice', sticky: 1);
        $this->placeFaqInPublicCategory($this->dbHandle, 2);
        $this->placeFaqInPublicCategory($this->dbHandle, 1);

        $rows = $this->fetchAll();

        $this->assertCount(2, $rows);
        $this->assertSame([1, 2], array_map(static fn(\stdClass $row): int => (int) $row->id, $rows));
        $this->assertSame('First', $rows[0]->question);
        $this->assertSame('Alice', $rows[0]->original_author);
        $this->assertSame(1, (int) $rows[0]->sticky);
        $this->assertSame('en', $rows[0]->lang);
        $this->assertSame('20250101120000', $rows[0]->updated);
    }

    public function testJoinsCategoryAndVisitInformation(): void
    {
        $this->insertCategory(10, 'en', 0, 'Root');
        $this->insertCategory(11, 'en', 10, 'Child');
        $this->insertFaq(1, 'en', 'Categorised', 'Alice');
        $this->relate(11, 1, 'en');
        $this->insertVisits(1, 'en', 17);

        $rows = $this->fetchAll();

        $this->assertCount(1, $rows);
        $this->assertSame(11, (int) $rows[0]->category_id);
        $this->assertSame('Child', $rows[0]->category_name);
        $this->assertSame(10, (int) $rows[0]->parent_id);
        $this->assertSame(17, (int) $rows[0]->visits);
    }

    public function testFaqWithoutRelationsHasNullJoinColumns(): void
    {
        $this->insertFaq(1, 'en', 'Orphan', 'Alice');

        $rows = $this->fetchAll();

        $this->assertCount(1, $rows);
        $row = $rows[0];

        $this->assertNull($row->category_id);
        $this->assertNull($row->category_name);
        $this->assertNull($row->visits);
        $this->assertNull($row->last_author);
    }

    /**
     * The report names the categories of a FAQ: one the requester may not enter stays out.
     */
    public function testOmitsTheRowOfACategoryTheRequesterMayNotEnter(): void
    {
        $this->insertCategory(10, 'en', 0, 'Public');
        $this->insertCategory(11, 'en', 0, 'Restricted');
        $this->insertFaq(1, 'en', 'Shared', 'Alice');
        $this->insertFaq(2, 'en', 'Restricted only', 'Alice');
        $this->relate(10, 1, 'en');
        $this->relate(11, 1, 'en');
        $this->relate(11, 2, 'en');
        $this->dbHandle->query(sprintf(
            'UPDATE %sfaqcategory_user SET user_id = 42 WHERE category_id = 11',
            Database::getTablePrefix(),
        ));

        $rows = $this->fetchAll();

        $this->assertCount(1, $rows);
        $this->assertSame(1, (int) $rows[0]->id);
        $this->assertSame('Public', $rows[0]->category_name);
    }

    public function testFaqInSeveralCategoriesAppearsOncePerCategory(): void
    {
        $this->insertCategory(10, 'en', 0, 'A');
        $this->insertCategory(11, 'en', 0, 'B');
        $this->insertFaq(1, 'en', 'Shared', 'Alice');
        $this->relate(10, 1, 'en');
        $this->relate(11, 1, 'en');

        $rows = $this->fetchAll();

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(['A', 'B'], array_column($rows, 'category_name'));
    }

    public function testLastAuthorComesFromTheNewestChangelogEntryOfTheFaq(): void
    {
        $this->insertFaq(7, 'en', 'Changed', 'Alice');
        $this->insertFaq(8, 'en', 'Untouched', 'Alice');
        $this->placeFaqInPublicCategory($this->dbHandle, 7);
        $this->placeFaqInPublicCategory($this->dbHandle, 8);

        $prefix = Database::getTablePrefix();
        $this->dbHandle->query(sprintf(
            "INSERT INTO %sfaquserdata (user_id, display_name, email) VALUES (901, 'First Editor', 'first@example.org')",
            $prefix,
        ));
        $this->dbHandle->query(sprintf(
            "INSERT INTO %sfaquserdata (user_id, display_name, email) VALUES (902, 'Last Editor', 'last@example.org')",
            $prefix,
        ));

        // The changelog id 8 is the id of another FAQ: only the FAQ reference "beitrag" may join
        foreach ([[8, 7, 901], [9, 7, 902]] as [$changeId, $faqId, $userId]) {
            $this->dbHandle->query(sprintf(
                "INSERT INTO %sfaqchanges (id, beitrag, lang, revision_id, usr, datum, what) VALUES (%d, %d, 'en', 0, %d, %d, 'edit')",
                $prefix,
                $changeId,
                $faqId,
                $userId,
                time(),
            ));
        }

        $rows = $this->fetchAll();

        $lastAuthors = [];
        foreach ($rows as $row) {
            $lastAuthors[(int) $row->id] = $row->last_author;
        }

        $this->assertSame([7 => 'Last Editor', 8 => null], $lastAuthors);
    }

    public function testOmitsFaqsRestrictedToAnotherUser(): void
    {
        $this->insertFaq(1, 'en', 'Public', 'Alice');
        $this->insertFaq(2, 'en', 'Restricted', 'Alice', userId: 4);
        $this->placeFaqInPublicCategory($this->dbHandle, 1);
        $this->placeFaqInPublicCategory($this->dbHandle, 2);

        $rows = $this->repository->fetchAllReportData(
            new QueryHelper(8, [-1], ReadScope::unrestricted()),
            StatusScope::any(),
        );

        $this->assertSame(['Public'], array_column($rows, 'question'));
    }

    public function testOmitsUnpublishedFaqsWhenOnlyPublishedOnesMayBeDisclosed(): void
    {
        $this->insertFaq(1, 'en', 'Published', 'Alice');
        $this->insertFaq(2, 'en', 'In review', 'Alice', status: 'review');
        $this->placeFaqInPublicCategory($this->dbHandle, 1);
        $this->placeFaqInPublicCategory($this->dbHandle, 2);

        $rows = $this->repository->fetchAllReportData(
            new QueryHelper(-1, [-1], ReadScope::unrestricted()),
            StatusScope::publishedOnly(),
        );

        $this->assertSame(['Published'], array_column($rows, 'question'));
        $this->assertCount(2, $this->fetchAll());
    }
}
