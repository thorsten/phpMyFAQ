<?php

namespace phpMyFAQ\Faq;

use DateTime;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\Sqlite3;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Language;
use phpMyFAQ\System;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Translation;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Session\Session;

#[AllowMockObjectsWithoutExpectations]
class FaqRepositoryTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private FaqRepository $faqRepository;

    protected function setUp(): void
    {
        parent::setUp();

        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $reflectionProperty = new ReflectionProperty(Configuration::class, 'configuration');
        $reflectionProperty->setValue(null, null);

        $dbHandle = $this->connectToTestDatabaseCopy(new Sqlite3());
        $this->configuration = new Configuration($dbHandle);
        $this->configuration->set('main.currentVersion', System::getVersion());
        $this->configuration->set('main.language', 'language_en.php');
        $this->configuration->set('security.permLevel', 'basic');

        $language = new Language($this->configuration, $this->createStub(Session::class));
        $this->configuration->setLanguage($language);
        Language::$language = 'en';

        $this->faqRepository = new FaqRepository($this->configuration);
        // QueryHelper rejects a known user without a resolved scope; these tests exercise the
        // record ACL, so the requester's read scope is explicitly unrestricted.
        $this->faqRepository->setReadScope(ReadScope::unrestricted());
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Language::$language = '';
    }

    private function seedFaqRecord(
        int $id,
        int $solutionId,
        string $question = 'Question',
        string $keywords = 'Keywords',
        string $active = 'yes',
        int $categoryId = 1,
        string $lang = 'en',
        int $userId = -1,
        int $sticky = 0,
    ): void {
        $database = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();
        $status = 'yes' === $active ? FaqStatus::Published->value : FaqStatus::Draft->value;

        $database->query(sprintf(
            "INSERT INTO %sfaqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, email, comment, updated, date_start, date_end, created, notes, sticky_order)
             VALUES (%d, '%s', %d, 0, '%s', %d, '%s', '%s', 'Answer', 'Author', 'author@example.com', 'y', '20260301010101', '00000000000000', '99991231235959', '2026-03-01 01:01:01', '', 0)",
            $prefix,
            $id,
            $lang,
            $solutionId,
            $status,
            $sticky,
            $database->escape($keywords),
            $database->escape($question),
        ));
        $database->query(sprintf(
            "INSERT INTO %sfaqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (%d, '%s', %d, '%s')",
            $prefix,
            $categoryId,
            $lang,
            $id,
            $lang,
        ));
        $database->query(sprintf(
            'INSERT INTO %sfaqdata_user (record_id, user_id) VALUES (%d, %d)',
            $prefix,
            $id,
            $userId,
        ));
    }

    /**
     * Seeds the rows that are keyed by the record id and therefore shared by every
     * translation of that record.
     */
    private function seedSharedFaqRows(int $id): void
    {
        $database = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        $database->query(sprintf('INSERT INTO %sfaqdata_group (record_id, group_id) VALUES (%d, -1)', $prefix, $id));
        $database->query(sprintf('INSERT INTO %sfaqdata_tags (record_id, tagging_id) VALUES (%d, 77)', $prefix, $id));
        $database->query(sprintf('INSERT INTO %sfaqbookmarks (userid, faqid) VALUES (9, %d)', $prefix, $id));
        $database->query(sprintf(
            "INSERT INTO %sfaqcomments (id_comment, id, type, usr, email, comment, datum)
             VALUES (%d, %d, 'faq', 'Commenter', 'commenter@example.com', 'Comment', '1700000000')",
            $prefix,
            $id,
            $id,
        ));
        $database->query(sprintf("INSERT INTO %sfaqvoting (id, artikel, vote, usr, datum, ip)
             VALUES (%d, %d, 5, -1, '1700000000', '127.0.0.1')", $prefix, $id, $id));
    }

    private function countSharedRows(string $table, string $column, int $id): int
    {
        $database = $this->configuration->getDb();
        $result = $database->query(sprintf(
            'SELECT %s FROM %s%s WHERE %s = %d',
            $column,
            Database::getTablePrefix(),
            $table,
            $column,
            $id,
        ));

        return $database->numRows($result);
    }

    public function testGetNextSolutionIdReturnsMaxPlusIncrement(): void
    {
        $this->seedFaqRecord(id: 5010, solutionId: 7010);
        $this->seedFaqRecord(id: 5011, solutionId: 7020);

        $nextSolutionId = $this->faqRepository->getNextSolutionId();

        $this->assertSame(7020 + PMF_SOLUTION_ID_INCREMENT_VALUE, $nextSolutionId);
    }

    public function testGetSolutionIdFromIdReturnsStoredSolutionId(): void
    {
        $this->seedFaqRecord(id: 5012, solutionId: 7030);

        $this->assertSame(7030, $this->faqRepository->getSolutionIdFromId(5012, 'en'));
    }

    public function testGetSolutionIdFromIdFallsBackToNextSolutionIdWhenMissing(): void
    {
        $this->assertSame(
            $this->faqRepository->getNextSolutionId(),
            $this->faqRepository->getSolutionIdFromId(999998, 'en'),
        );
    }

    public function testExists(): void
    {
        $this->seedFaqRecord(id: 5099, solutionId: 7035, lang: 'de');

        $this->assertTrue($this->faqRepository->exists(5099));
        $this->assertFalse($this->faqRepository->exists(999999));
    }

    public function testHasTranslation(): void
    {
        $this->seedFaqRecord(id: 5013, solutionId: 7040);

        $this->assertTrue($this->faqRepository->hasTranslation(5013, 'en'));
        $this->assertFalse($this->faqRepository->hasTranslation(5013, 'de'));
        $this->assertFalse($this->faqRepository->hasTranslation(999999, 'en'));
    }

    public function testIsActive(): void
    {
        $this->seedFaqRecord(id: 5014, solutionId: 7050, active: 'yes');
        $this->seedFaqRecord(id: 5015, solutionId: 7060, active: 'no');

        $this->assertTrue($this->faqRepository->isActive(5014, 'en'));
        $this->assertFalse($this->faqRepository->isActive(5015, 'en'));
        $this->assertFalse($this->faqRepository->isActive(999997, 'en'));
    }

    public function testIsActiveUsesNewsTableForNewsCommentType(): void
    {
        $this->assertFalse($this->faqRepository->isActive(6001, 'en', 'news'));
    }

    public function testGetIdFromSolutionId(): void
    {
        $this->seedFaqRecord(id: 5016, solutionId: 7070, question: 'Resolved Question', categoryId: 77);

        $record = $this->faqRepository->getIdFromSolutionId(7070, -1, [-1], false);

        $this->assertSame(5016, (int) $record['id']);
        $this->assertSame('en', $record['lang']);
        $this->assertSame('Resolved Question', $record['question']);
        $this->assertSame(77, (int) $record['category_id']);
    }

    public function testGetIdFromSolutionIdReturnsEmptyArrayWhenMissing(): void
    {
        $this->assertSame([], $this->faqRepository->getIdFromSolutionId(999999, -1, [-1], false));
    }

    public function testFetchQuestionReturnsRawQuestion(): void
    {
        $this->seedFaqRecord(id: 5017, solutionId: 7080, question: 'Database Question');

        $this->assertSame('Database Question', $this->faqRepository->fetchQuestion(5017, 'en'));
    }

    public function testFetchQuestionReturnsNullWhenMissing(): void
    {
        $this->assertNull($this->faqRepository->fetchQuestion(999999, 'en'));
    }

    public function testFetchKeywordsReturnsRawUnescapedKeywords(): void
    {
        $this->seedFaqRecord(id: 5018, solutionId: 7090, keywords: 'alpha & beta');

        $this->assertSame('alpha & beta', $this->faqRepository->fetchKeywords(5018, 'en'));
    }

    public function testFetchKeywordsReturnsNullWhenMissing(): void
    {
        $this->assertNull($this->faqRepository->fetchKeywords(999996, 'en'));
    }

    public function testGetFaqResultReturnsMatchingRecord(): void
    {
        $this->seedFaqRecord(id: 5020, solutionId: 7100, question: 'Result Question');

        $result = $this->faqRepository->getFaqResult(5020, 'en', null, false, -1, [-1], false);

        $this->assertSame(1, $this->configuration->getDb()->numRows($result));
        $row = $this->configuration->getDb()->fetchObject($result);
        $this->assertSame(5020, (int) $row->id);
        $this->assertSame('Result Question', $row->thema);
    }

    public function testFetchFaqByIdAndCategoryIdReturnsRow(): void
    {
        $this->seedFaqRecord(id: 5021, solutionId: 7110, question: 'Scoped Question', categoryId: 88);

        $row = $this->faqRepository->fetchFaqByIdAndCategoryId(5021, 88, true, -1, [-1], false);

        $this->assertIsObject($row);
        $this->assertSame(5021, (int) $row->id);
        $this->assertSame('Scoped Question', $row->question);
        $this->assertSame(88, (int) $row->category_id);
    }

    public function testFetchFaqByIdAndCategoryIdReturnsNullWhenMissing(): void
    {
        $this->assertNull($this->faqRepository->fetchFaqByIdAndCategoryId(999995, 999994, true, -1, [-1], false));
    }

    public function testFetchRowBySolutionIdReturnsRow(): void
    {
        $this->seedFaqRecord(id: 5022, solutionId: 7120, question: 'By Solution');

        $row = $this->faqRepository->fetchRowBySolutionId(7120, -1, [-1], false);

        $this->assertIsObject($row);
        $this->assertSame(5022, (int) $row->id);
        $this->assertSame(7120, (int) $row->solution_id);
    }

    /**
     * A FAQ without any ACL row is found through the fallback query, which is limited to one
     * row by the driver instead of a LIMIT clause SQL Server would reject.
     */
    public function testFetchRowBySolutionIdFallsBackToFaqWithoutAclRows(): void
    {
        $this->seedFaqRecord(id: 5027, solutionId: 7125, question: 'No ACL rows');
        $database = $this->configuration->getDb();
        $database->query(sprintf('DELETE FROM %sfaqdata_user WHERE record_id = 5027', Database::getTablePrefix()));
        $sqlLogOffset = strlen($database->log());

        $row = $this->faqRepository->fetchRowBySolutionId(7125, -1, [-1], false);

        $this->assertIsObject($row);
        $this->assertSame(5027, (int) $row->id);
        $this->assertStringNotContainsStringIgnoringCase('LIMIT', substr($database->log(), $sqlLogOffset));
    }

    public function testFetchRowBySolutionIdReturnsNullWhenMissing(): void
    {
        $this->assertNull($this->faqRepository->fetchRowBySolutionId(999993, -1, [-1], false));
    }

    /**
     * A group-restricted FAQ must stay hidden on the solution-ID path: the requester has to
     * hold one of the record's groups, exactly like on the record-ID path. The FAQs are open
     * to all users, so only the group dimension decides here.
     */
    public function testFetchRowBySolutionIdDeniesGroupRestrictedFaqToAnonymousRequester(): void
    {
        $this->seedFaqRecord(id: 5023, solutionId: 7121, question: 'Group only');
        $this->seedGroupPermissions(5023, [42]);

        $this->assertNull($this->faqRepository->fetchRowBySolutionId(7121, -1, [-1], true));
    }

    public function testFetchRowBySolutionIdDeniesGroupRestrictedFaqToMemberOfAnotherGroup(): void
    {
        $this->seedFaqRecord(id: 5024, solutionId: 7122, question: 'Group only');
        $this->seedGroupPermissions(5024, [42]);

        $this->assertNull($this->faqRepository->fetchRowBySolutionId(7122, 12, [-1, 43], true));
    }

    public function testFetchRowBySolutionIdReturnsGroupRestrictedFaqToGroupMember(): void
    {
        $this->seedFaqRecord(id: 5025, solutionId: 7123, question: 'Group only');
        $this->seedGroupPermissions(5025, [42]);

        $row = $this->faqRepository->fetchRowBySolutionId(7123, 12, [-1, 42], true);

        $this->assertIsObject($row);
        $this->assertSame(5025, (int) $row->id);
        $this->assertSame(42, (int) $row->group_id);
    }

    public function testFetchRowBySolutionIdReturnsPublicGroupFaqToAnonymousRequester(): void
    {
        $this->seedFaqRecord(id: 5026, solutionId: 7124, question: 'Public group');
        $this->seedGroupPermissions(5026, [-1]);

        $row = $this->faqRepository->fetchRowBySolutionId(7124, -1, [-1], true);

        $this->assertIsObject($row);
        $this->assertSame(5026, (int) $row->id);
    }

    public function testFetchAvailableFaqsByCategoryIdReturnsActiveRows(): void
    {
        $this->seedFaqRecord(id: 5030, solutionId: 7200, question: 'Available FAQ', categoryId: 91);

        $rows = $this->faqRepository->fetchAvailableFaqsByCategoryId(91, 'fd', 'id', 'ASC', -1, [-1], false);

        $this->assertCount(1, $rows);
        $this->assertSame(5030, (int) $rows[0]->id);
        $this->assertSame('Available FAQ', $rows[0]->thema);
    }

    public function testFetchAvailableFaqsByCategoryIdReturnsEmptyArrayForUnknownCategory(): void
    {
        $this->assertSame(
            [],
            $this->faqRepository->fetchAvailableFaqsByCategoryId(99999, 'fd', 'id', 'ASC', -1, [-1], false),
        );
    }

    public function testFetchFaqsByIdsReturnsRows(): void
    {
        $this->seedFaqRecord(id: 5031, solutionId: 7210, question: 'Listed FAQ');

        $rows = $this->faqRepository->fetchFaqsByIds('5031', true, -1, [-1], false);

        $this->assertCount(1, $rows);
        $this->assertSame(5031, (int) $rows[0]->id);
        $this->assertSame('Listed FAQ', $rows[0]->question);
    }

    public function testFetchFaqsByIdsReturnsEmptyArrayWhenNoneMatch(): void
    {
        $this->assertSame([], $this->faqRepository->fetchFaqsByIds('999999', true, -1, [-1], false));
    }

    public function testFetchStickyFaqsReturnsActiveStickyRows(): void
    {
        $this->seedFaqRecord(id: 5040, solutionId: 7300, question: 'Sticky FAQ', sticky: 1);
        $this->seedFaqRecord(id: 5041, solutionId: 7310, question: 'Non-sticky FAQ', sticky: 0);

        $rows = $this->faqRepository->fetchStickyFaqs(-1, [-1], false);

        $ids = array_map(static fn(object $row): int => (int) $row->id, $rows);
        $this->assertContains(5040, $ids);
        $this->assertNotContains(5041, $ids);
    }

    public function testFetchStickyFaqsSkipsFaqsOutsideTheirPublicationWindow(): void
    {
        $this->seedFaqRecord(id: 5048, solutionId: 7301, question: 'Visible sticky', sticky: 1);
        $this->seedFaqRecord(id: 5049, solutionId: 7302, question: 'Scheduled sticky', sticky: 1);
        $this->seedFaqRecord(id: 5050, solutionId: 7303, question: 'Expired sticky', sticky: 1);
        $this->setPublicationWindow(5049, '29990101000000', '99991231235959');
        $this->setPublicationWindow(5050, '00000000000000', '20000101000000');

        $rows = $this->faqRepository->fetchStickyFaqs(-1, [-1], false);

        $ids = array_map(static fn(object $row): int => (int) $row->id, $rows);
        $this->assertContains(5048, $ids);
        $this->assertNotContains(5049, $ids);
        $this->assertNotContains(5050, $ids);
    }

    public function testFetchAllFaqsLimitedToPublishedSkipsFaqsOutsideTheirPublicationWindow(): void
    {
        $this->seedFaqRecord(id: 5051, solutionId: 7304, question: 'Visible');
        $this->seedFaqRecord(id: 5052, solutionId: 7305, question: 'Scheduled');
        $this->seedFaqRecord(id: 5053, solutionId: 7306, question: 'Expired');
        $this->setPublicationWindow(5052, '29990101000000', '99991231235959');
        $this->setPublicationWindow(5053, '00000000000000', '20000101000000');
        $condition = ['fd.id' => ['5051', '5052', '5053'], 'fd.status' => FaqStatus::Published->value];

        $rows = $this->faqRepository->fetchAllFaqs($condition, 'ORDER BY fd.id ASC', -1, [-1], false);

        $this->assertSame([5051], array_map(static fn(object $row): int => (int) $row->id, $rows));
        $this->assertSame(1, $this->faqRepository->countAllFaqs($condition, -1, [-1], false));
    }

    public function testFetchAllFaqsWithoutStatusConditionKeepsScheduledAndExpiredFaqs(): void
    {
        $this->seedFaqRecord(id: 5054, solutionId: 7307, question: 'Scheduled');
        $this->seedFaqRecord(id: 5055, solutionId: 7308, question: 'Expired');
        $this->setPublicationWindow(5054, '29990101000000', '99991231235959');
        $this->setPublicationWindow(5055, '00000000000000', '20000101000000');
        $condition = ['fd.id' => ['5054', '5055']];

        $rows = $this->faqRepository->fetchAllFaqs($condition, 'ORDER BY fd.id ASC', -1, [-1], false);

        $this->assertSame([5054, 5055], array_map(static fn(object $row): int => (int) $row->id, $rows));
        $this->assertSame(2, $this->faqRepository->countAllFaqs($condition, -1, [-1], false));
    }

    /**
     * @return array{0: string, 1: string} the stored date_start and date_end
     */
    private function fetchPublicationWindow(int $id): array
    {
        $database = $this->configuration->getDb();
        $row = $database->fetchObject($database->query(sprintf(
            'SELECT date_start, date_end FROM %sfaqdata WHERE id = %d',
            Database::getTablePrefix(),
            $id,
        )));

        return [(string) $row->date_start, (string) $row->date_end];
    }

    private function setPublicationWindow(int $id, string $dateStart, string $dateEnd): void
    {
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "UPDATE %sfaqdata SET date_start = '%s', date_end = '%s' WHERE id = %d",
                Database::getTablePrefix(),
                $dateStart,
                $dateEnd,
                $id,
            ));
    }

    public function testFetchAllFaqsReturnsRows(): void
    {
        $this->seedFaqRecord(id: 5042, solutionId: 7320, question: 'All FAQ');

        $rows = $this->faqRepository->fetchAllFaqs(null, '', -1, [-1], false);

        $ids = array_map(static fn(object $row): int => (int) $row->id, $rows);
        $this->assertContains(5042, $ids);
    }

    public function testFetchAllFaqsAppliesConditionFilter(): void
    {
        $this->seedFaqRecord(id: 5043, solutionId: 7330, question: 'Wanted');
        $this->seedFaqRecord(id: 5044, solutionId: 7340, question: 'Unwanted');

        $rows = $this->faqRepository->fetchAllFaqs(['fd.id' => '5043'], '', -1, [-1], false);

        $ids = array_map(static fn(object $row): int => (int) $row->id, $rows);
        $this->assertContains(5043, $ids);
        $this->assertNotContains(5044, $ids);
    }

    public function testFetchAllFaqsReturnsOnlyTheRequestedPage(): void
    {
        $this->seedFaqRecord(id: 5045, solutionId: 7350, question: 'Page A');
        $this->seedFaqRecord(id: 5046, solutionId: 7360, question: 'Page B');
        $this->seedFaqRecord(id: 5047, solutionId: 7370, question: 'Page C');
        $condition = ['fd.id' => ['5045', '5046', '5047']];

        $firstPage = $this->faqRepository->fetchAllFaqs($condition, 'ORDER BY fd.id ASC', -1, [-1], false, 2, 0);
        $secondPage = $this->faqRepository->fetchAllFaqs($condition, 'ORDER BY fd.id ASC', -1, [-1], false, 2, 2);

        $this->assertSame([5045, 5046], array_map(static fn(object $row): int => (int) $row->id, $firstPage));
        $this->assertSame([5047], array_map(static fn(object $row): int => (int) $row->id, $secondPage));
    }

    public function testCountAllFaqsCountsTheRowsFetchAllFaqsReturns(): void
    {
        $this->seedFaqRecord(id: 5048, solutionId: 7380, question: 'Counted A');
        $this->seedFaqRecord(id: 5049, solutionId: 7390, question: 'Counted B', active: 'no');
        $condition = ['fd.id' => ['5048', '5049']];

        $this->assertSame(2, $this->faqRepository->countAllFaqs($condition, -1, [-1], false));
        $this->assertSame(1, $this->faqRepository->countAllFaqs(
            [...$condition, 'fd.status' => FaqStatus::Published->value],
            -1,
            [-1],
            false,
        ));
        $this->assertCount(2, $this->faqRepository->fetchAllFaqs($condition, 'ORDER BY fd.id ASC', -1, [-1], false));
    }

    public function testInsertCreatesFaqRow(): void
    {
        $this->faqRepository->insert($this->makeFaqEntity(5050, 7400, 'Inserted Question'));

        $this->assertSame('Inserted Question', $this->faqRepository->fetchQuestion(5050, 'en'));
        $this->assertSame(7400, $this->faqRepository->getSolutionIdFromId(5050, 'en'));
    }

    public function testUpdateModifiesFaqRow(): void
    {
        $faqEntity = $this->makeFaqEntity(5051, 7410, 'Before');
        $this->faqRepository->insert($faqEntity);

        $faqEntity->setQuestion('After')->setRevisionId(1);
        $this->faqRepository->update($faqEntity);

        $this->assertSame('After', $this->faqRepository->fetchQuestion(5051, 'en'));
    }

    public function testInsertStoresAnUnlimitedPublicationWindowByDefault(): void
    {
        $this->faqRepository->insert($this->makeFaqEntity(5054, 7440, 'No window'));

        $this->assertSame(['00000000000000', '99991231235959'], $this->fetchPublicationWindow(5054));
    }

    public function testInsertStoresTheSubmittedPublicationWindow(): void
    {
        $faqEntity = $this->makeFaqEntity(5055, 7450, 'Scheduled')->setPublicationWindow(
            PublicationWindow::fromInput('2999-01-02T03:04', '2999-12-31T23:59:59'),
        );
        $this->faqRepository->insert($faqEntity);

        $this->assertSame(['29990102030400', '29991231235959'], $this->fetchPublicationWindow(5055));
    }

    /**
     * Every save used to write "from now on, until 9999" over the stored window, which put a
     * scheduled or an expired FAQ back online as soon as anyone saved it.
     */
    public function testUpdateWithoutPublicationWindowKeepsTheStoredOne(): void
    {
        $faqEntity = $this->makeFaqEntity(5056, 7460, 'Expired');
        $this->faqRepository->insert($faqEntity);
        $this->setPublicationWindow(5056, '20000101000000', '20001231235959');

        $faqEntity->setQuestion('Expired, edited');
        $this->faqRepository->update($faqEntity);

        $this->assertSame('Expired, edited', $this->faqRepository->fetchQuestion(5056, 'en'));
        $this->assertSame(['20000101000000', '20001231235959'], $this->fetchPublicationWindow(5056));
    }

    public function testUpdateStoresTheSubmittedPublicationWindow(): void
    {
        $faqEntity = $this->makeFaqEntity(5057, 7470, 'Rescheduled');
        $this->faqRepository->insert($faqEntity);
        $this->setPublicationWindow(5057, '20000101000000', '20001231235959');

        $faqEntity->setPublicationWindow(PublicationWindow::fromInput('2999-01-02T03:04', ''));
        $this->faqRepository->update($faqEntity);

        $this->assertSame(['29990102030400', '99991231235959'], $this->fetchPublicationWindow(5057));
    }

    public function testUpdateWithAnUnlimitedPublicationWindowClearsTheStoredOne(): void
    {
        $faqEntity = $this->makeFaqEntity(5058, 7480, 'Unlimited again');
        $this->faqRepository->insert($faqEntity);
        $this->setPublicationWindow(5058, '20000101000000', '20001231235959');

        $faqEntity->setPublicationWindow(PublicationWindow::unlimited());
        $this->faqRepository->update($faqEntity);

        $this->assertSame(['00000000000000', '99991231235959'], $this->fetchPublicationWindow(5058));
    }

    public function testInsertPersistsStatusAndGetStatusReturnsIt(): void
    {
        $faqEntity = $this->makeFaqEntity(5053, 7430, 'Review Question')->setStatus(FaqStatus::Review);
        $this->faqRepository->insert($faqEntity);

        $this->assertSame(FaqStatus::Review, $this->faqRepository->getStatus(5053, 'en'));
    }

    public function testGetStatusReturnsDraftForMissingRow(): void
    {
        $this->assertSame(FaqStatus::Draft, $this->faqRepository->getStatus(999997, 'en'));
    }

    public function testDeleteByIdAndLanguageRemovesFaqRow(): void
    {
        $this->faqRepository->insert($this->makeFaqEntity(5052, 7420, 'To Delete'));
        $this->assertTrue($this->faqRepository->hasTranslation(5052, 'en'));

        $this->faqRepository->deleteByIdAndLanguage(5052, 'en');

        $this->assertFalse($this->faqRepository->hasTranslation(5052, 'en'));
    }

    /**
     * faqdata_user, faqdata_group, faqdata_tags, faqbookmarks, faqcomments and
     * faqvoting are keyed by the record id alone. Deleting one translation must leave
     * them alone, or the surviving translation loses its ACL and its tags, votes,
     * bookmarks and comments.
     */
    public function testDeleteByIdAndLanguageKeepsSharedRowsWhileAnotherTranslationExists(): void
    {
        $this->seedFaqRecord(id: 5054, solutionId: 7440, question: 'English', lang: 'en');
        $this->seedFaqRecord(id: 5054, solutionId: 7440, question: 'Deutsch', lang: 'de');
        $this->seedSharedFaqRows(5054);

        $this->faqRepository->deleteByIdAndLanguage(5054, 'en');

        $this->assertFalse($this->faqRepository->hasTranslation(5054, 'en'));
        $this->assertTrue($this->faqRepository->hasTranslation(5054, 'de'));
        $this->assertSame(1, $this->countSharedRows('faqdata_user', 'record_id', 5054));
        $this->assertSame(1, $this->countSharedRows('faqdata_group', 'record_id', 5054));
        $this->assertSame(1, $this->countSharedRows('faqdata_tags', 'record_id', 5054));
        $this->assertSame(1, $this->countSharedRows('faqbookmarks', 'faqid', 5054));
        $this->assertSame(1, $this->countSharedRows('faqcomments', 'id', 5054));
        $this->assertSame(1, $this->countSharedRows('faqvoting', 'artikel', 5054));
    }

    public function testDeleteByIdAndLanguageRemovesSharedRowsWithTheLastTranslation(): void
    {
        $this->seedFaqRecord(id: 5055, solutionId: 7450, question: 'Only English', lang: 'en');
        $this->seedSharedFaqRows(5055);

        $this->faqRepository->deleteByIdAndLanguage(5055, 'en');

        $this->assertFalse($this->faqRepository->exists(5055));
        $this->assertSame(0, $this->countSharedRows('faqdata_user', 'record_id', 5055));
        $this->assertSame(0, $this->countSharedRows('faqdata_group', 'record_id', 5055));
        $this->assertSame(0, $this->countSharedRows('faqdata_tags', 'record_id', 5055));
        $this->assertSame(0, $this->countSharedRows('faqbookmarks', 'faqid', 5055));
        $this->assertSame(0, $this->countSharedRows('faqcomments', 'id', 5055));
        $this->assertSame(0, $this->countSharedRows('faqvoting', 'artikel', 5055));
    }

    /**
     * faqcomments.id holds the record id of a FAQ or of a news entry; deleting FAQ #n must
     * not take the comments on news #n with it.
     */
    public function testDeleteByIdAndLanguageKeepsNewsCommentsSharingTheRecordId(): void
    {
        $this->seedFaqRecord(id: 5056, solutionId: 7460, question: 'Only English', lang: 'en');
        $this->seedSharedFaqRows(5056);
        $database = $this->configuration->getDb();
        $database->query(sprintf(
            "INSERT INTO %sfaqcomments (id_comment, id, type, usr, email, comment, datum)
             VALUES (995056, 5056, 'news', 'Commenter', 'commenter@example.com', 'News comment', '1700000000')",
            Database::getTablePrefix(),
        ));

        $this->faqRepository->deleteByIdAndLanguage(5056, 'en');

        $result = $database->query(sprintf(
            'SELECT type FROM %sfaqcomments WHERE id = 5056',
            Database::getTablePrefix(),
        ));
        $remaining = $database->fetchAll($result);
        $this->assertCount(1, $remaining);
        $this->assertSame('news', $remaining[0]->type);
    }

    public function testQueryRenderableFaqsByCategoryIdReturnsResult(): void
    {
        $this->seedFaqRecord(id: 5060, solutionId: 7500, question: 'Render Cat', categoryId: 95);

        $result = $this->faqRepository->queryRenderableFaqsByCategoryId(95, 'ORDER BY fd.id ASC', -1, [-1], false);

        $this->assertGreaterThan(0, $this->configuration->getDb()->numRows($result));
        $row = $this->configuration->getDb()->fetchObject($result);
        $this->assertSame(5060, (int) $row->id);
        $this->assertSame('Render Cat', $row->question);
    }

    public function testQueryRenderableFaqsByIdsReturnsResult(): void
    {
        $this->seedFaqRecord(id: 5061, solutionId: 7510, question: 'Render By Id');

        $result = $this->faqRepository->queryRenderableFaqsByIds('5061', 'fd.id', 'ASC', -1, [-1], false);

        $this->assertGreaterThan(0, $this->configuration->getDb()->numRows($result));
        $row = $this->configuration->getDb()->fetchObject($result);
        $this->assertSame(5061, (int) $row->id);
        $this->assertSame('Render By Id', $row->question);
    }

    public function testFetchAvailableFaqsByCategoryIdFallsBackToSafeOrderForUnknownColumns(): void
    {
        $this->seedFaqRecord(id: 5062, solutionId: 7520, question: 'Injected Order', categoryId: 96);

        $rows = $this->faqRepository->fetchAvailableFaqsByCategoryId(
            96,
            'fd',
            'id; DROP TABLE faqdata',
            'ASC; DROP TABLE faqdata',
            -1,
            [-1],
            false,
        );

        $this->assertCount(1, $rows);
        $this->assertSame(5062, (int) $rows[0]->id);
        $this->assertTrue($this->faqRepository->exists(5062));
    }

    public function testFetchFaqsByIdsIntCastsTheIdList(): void
    {
        $this->seedFaqRecord(id: 5063, solutionId: 7530, question: 'Casted Id');

        $rows = $this->faqRepository->fetchFaqsByIds("5063, 1 OR 1=1) UNION SELECT 'x'", true, -1, [-1], false);

        $this->assertCount(1, $rows);
        $this->assertSame(5063, (int) $rows[0]->id);
    }

    public function testFetchFaqsByIdsWithEmptyIdListReturnsNothing(): void
    {
        $this->seedFaqRecord(id: 5064, solutionId: 7540, question: 'Not requested');

        $this->assertSame([], $this->faqRepository->fetchFaqsByIds('', true, -1, [-1], false));
        $this->assertSame([], $this->faqRepository->fetchFaqsByIds('abc', true, -1, [-1], false));
    }

    public function testFetchAllFaqsDropsOrderByClausesOutsideTheAllowList(): void
    {
        $this->seedFaqRecord(id: 5065, solutionId: 7550, question: 'Ordered A');
        $this->seedFaqRecord(id: 5066, solutionId: 7560, question: 'Ordered B');

        $ascending = $this->faqRepository->fetchAllFaqs(
            ['fd.id' => ['5065', '5066']],
            'ORDER BY fd.id ASC',
            -1,
            [-1],
            false,
        );
        $descending = $this->faqRepository->fetchAllFaqs(
            ['fd.id' => ['5065', '5066']],
            'ORDER BY fd.id DESC',
            -1,
            [-1],
            false,
        );
        $injected = $this->faqRepository->fetchAllFaqs(
            ['fd.id' => ['5065', '5066']],
            'ORDER BY (SELECT 1 FROM faqdata) DESC',
            -1,
            [-1],
            false,
        );

        $this->assertSame([5065, 5066], array_map(static fn(object $row): int => (int) $row->id, $ascending));
        $this->assertSame([5066, 5065], array_map(static fn(object $row): int => (int) $row->id, $descending));
        $this->assertCount(2, $injected);
    }

    public function testFetchAllFaqsRejectsConditionKeysThatAreNotColumnIdentifiers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid column identifier');

        $this->faqRepository->fetchAllFaqs(['fd.id = 1 OR 1' => '1'], '', -1, [-1], false);
    }

    public function testQueryRenderableFaqsByCategoryIdIgnoresInjectedOrderClause(): void
    {
        $this->seedFaqRecord(id: 5067, solutionId: 7570, question: 'Render Injected', categoryId: 97);

        $result = $this->faqRepository->queryRenderableFaqsByCategoryId(
            97,
            'ORDER BY fd.id ASC; DROP TABLE faqdata',
            -1,
            [-1],
            false,
        );

        $this->assertSame(1, $this->configuration->getDb()->numRows($result));
        $this->assertTrue($this->faqRepository->exists(5067));
    }

    public function testQueryRenderableFaqsByIdsNormalizesIdsOrderAndDirection(): void
    {
        $this->seedFaqRecord(id: 5068, solutionId: 7580, question: 'Render Low');
        $this->seedFaqRecord(id: 5069, solutionId: 7590, question: 'Render High');

        $result = $this->faqRepository->queryRenderableFaqsByIds(
            '5068, 5069, abc',
            'fd.id; DROP TABLE faqdata',
            'DESC; DROP TABLE faqdata',
            -1,
            [-1],
            false,
        );

        $this->assertSame(2, $this->configuration->getDb()->numRows($result));
        $this->assertSame(5068, (int) $this->configuration->getDb()->fetchObject($result)->id);
        $this->assertTrue($this->faqRepository->exists(5068));
    }

    /**
     * @param int[] $groupIds
     */
    private function seedGroupPermissions(int $recordId, array $groupIds): void
    {
        foreach ($groupIds as $groupId) {
            $this->configuration
                ->getDb()
                ->query(sprintf(
                    'INSERT INTO %sfaqdata_group (record_id, group_id) VALUES (%d, %d)',
                    Database::getTablePrefix(),
                    $recordId,
                    $groupId,
                ));
        }
    }

    public function testCountRenderableFaqsByCategoryIdCountsPermittedFaqs(): void
    {
        $this->seedFaqRecord(id: 5070, solutionId: 7600, question: 'Public one', categoryId: 96);
        $this->seedFaqRecord(id: 5071, solutionId: 7601, question: 'Public two', categoryId: 96);
        $this->seedFaqRecord(id: 5072, solutionId: 7602, question: 'Restricted', categoryId: 96, userId: 42);

        $this->assertSame(2, $this->faqRepository->countRenderableFaqsByCategoryId(96, -1, [-1], false));
        $this->assertSame(3, $this->faqRepository->countRenderableFaqsByCategoryId(96, 42, [-1], false));
    }

    public function testCountRenderableFaqsByCategoryIdCountsMultiGroupFaqOnce(): void
    {
        $this->seedFaqRecord(id: 5073, solutionId: 7603, question: 'Multi group', categoryId: 97);
        $this->seedGroupPermissions(5073, [10, 20]);

        $this->assertSame(1, $this->faqRepository->countRenderableFaqsByCategoryId(97, -1, [10, 20], true));
    }

    public function testQueryRenderableFaqsByCategoryIdReturnsMultiGroupFaqOnce(): void
    {
        $this->seedFaqRecord(id: 5074, solutionId: 7604, question: 'Multi group render', categoryId: 98);
        $this->seedGroupPermissions(5074, [10, 20]);

        $result = $this->faqRepository->queryRenderableFaqsByCategoryId(98, 'ORDER BY fd.id ASC', -1, [10, 20], true);

        $this->assertSame(1, $this->configuration->getDb()->numRows($result));
    }

    public function testQueryRenderableFaqsByCategoryIdAppliesOffsetAndRowcount(): void
    {
        $this->seedFaqRecord(id: 5075, solutionId: 7605, question: 'Page item one', categoryId: 99);
        $this->seedFaqRecord(id: 5076, solutionId: 7606, question: 'Page item two', categoryId: 99);
        $this->seedFaqRecord(id: 5077, solutionId: 7607, question: 'Page item three', categoryId: 99);

        $result = $this->faqRepository->queryRenderableFaqsByCategoryId(
            99,
            'ORDER BY fd.id ASC',
            -1,
            [-1],
            false,
            offset: 1,
            rowcount: 1,
        );

        $this->assertSame(1, $this->configuration->getDb()->numRows($result));
        $this->assertSame(5076, (int) $this->configuration->getDb()->fetchObject($result)->id);
    }

    public function testFetchAvailableFaqsByCategoryIdReturnsMultiGroupFaqOnce(): void
    {
        $this->seedFaqRecord(id: 5078, solutionId: 7608, question: 'Multi group fetch', categoryId: 100);
        $this->seedGroupPermissions(5078, [10, 20]);

        $rows = $this->faqRepository->fetchAvailableFaqsByCategoryId(100, 'fd', 'id', 'ASC', -1, [10, 20], true);

        $this->assertCount(1, $rows);
    }

    public function testQueryRenderableFaqsByIdsReturnsMultiGroupFaqOnce(): void
    {
        $this->seedFaqRecord(id: 5079, solutionId: 7609, question: 'Multi group by id', categoryId: 101);
        $this->seedGroupPermissions(5079, [10, 20]);

        $result = $this->faqRepository->queryRenderableFaqsByIds('5079', 'fd.id', 'ASC', -1, [10, 20], true);

        $this->assertSame(1, $this->configuration->getDb()->numRows($result));
    }

    /**
     * Seeds a FAQ restricted to user 42 whose group restriction is left at "all groups" (-1),
     * which is what the editor stores when only "restricted users" is set.
     */
    private function seedUserRestrictedFaq(int $id, int $solutionId, int $categoryId): void
    {
        $this->seedFaqRecord(
            id: $id,
            solutionId: $solutionId,
            question: 'User restricted',
            categoryId: $categoryId,
            userId: 42,
        );
        $this->seedGroupPermissions($id, [-1]);
    }

    public function testFetchAvailableFaqsByCategoryIdHidesUserRestrictedFaqWithGroupSupport(): void
    {
        $this->seedUserRestrictedFaq(5080, 7610, 102);

        $this->assertSame(
            [],
            $this->faqRepository->fetchAvailableFaqsByCategoryId(102, 'fd', 'id', 'ASC', -1, [-1], true),
        );
        $this->assertSame(
            [],
            $this->faqRepository->fetchAvailableFaqsByCategoryId(102, 'fd', 'id', 'ASC', 7, [-1, 10], true),
        );
        $this->assertCount(
            1,
            $this->faqRepository->fetchAvailableFaqsByCategoryId(102, 'fd', 'id', 'ASC', 42, [-1], true),
        );
    }

    public function testQueryRenderableFaqsByCategoryIdHidesUserRestrictedFaqWithGroupSupport(): void
    {
        $this->seedUserRestrictedFaq(5081, 7611, 103);
        $database = $this->configuration->getDb();
        $order = 'ORDER BY fd.id ASC';

        $anonymous = $this->faqRepository->queryRenderableFaqsByCategoryId(103, $order, -1, [-1], true);
        $otherUser = $this->faqRepository->queryRenderableFaqsByCategoryId(103, $order, 7, [-1, 10], true);
        $grantedUser = $this->faqRepository->queryRenderableFaqsByCategoryId(103, $order, 42, [-1], true);

        $this->assertSame(0, $database->numRows($anonymous));
        $this->assertSame(0, $database->numRows($otherUser));
        $this->assertSame(1, $database->numRows($grantedUser));
    }

    public function testCountRenderableFaqsByCategoryIdSkipsUserRestrictedFaqWithGroupSupport(): void
    {
        $this->seedUserRestrictedFaq(5082, 7612, 104);

        $this->assertSame(0, $this->faqRepository->countRenderableFaqsByCategoryId(104, -1, [-1], true));
        $this->assertSame(0, $this->faqRepository->countRenderableFaqsByCategoryId(104, 7, [-1, 10], true));
        $this->assertSame(1, $this->faqRepository->countRenderableFaqsByCategoryId(104, 42, [-1], true));
    }

    public function testQueryRenderableFaqsByIdsHidesUserRestrictedFaqWithGroupSupport(): void
    {
        $this->seedUserRestrictedFaq(5083, 7613, 105);
        $database = $this->configuration->getDb();

        $anonymous = $this->faqRepository->queryRenderableFaqsByIds('5083', 'fd.id', 'ASC', -1, [-1], true);
        $otherUser = $this->faqRepository->queryRenderableFaqsByIds('5083', 'fd.id', 'ASC', 7, [-1, 10], true);
        $grantedUser = $this->faqRepository->queryRenderableFaqsByIds('5083', 'fd.id', 'ASC', 42, [-1], true);

        $this->assertSame(0, $database->numRows($anonymous));
        $this->assertSame(0, $database->numRows($otherUser));
        $this->assertSame(1, $database->numRows($grantedUser));
    }

    private function makeFaqEntity(int $id, int $solutionId, string $question): FaqEntity
    {
        return new FaqEntity()
            ->setId($id)
            ->setLanguage('en')
            ->setSolutionId($solutionId)
            ->setRevisionId(0)
            ->setStatus(FaqStatus::Published)
            ->setSticky(false)
            ->setKeywords('Keywords')
            ->setQuestion($question)
            ->setAnswer('Answer')
            ->setAuthor('Author')
            ->setEmail('foo@bar.baz')
            ->setComment(false)
            ->setNotes('')
            ->setUpdatedDate(new DateTime());
    }

    public function testFetchAllFaqsDropsMalformedOrderByClauses(): void
    {
        $this->seedFaqRecord(id: 5067, solutionId: 7570, question: 'Ordered C');
        $this->seedFaqRecord(id: 5068, solutionId: 7580, question: 'Ordered D');
        $condition = ['fd.id' => ['5067', '5068']];

        $malformedClauses = [
            'fd.id DESC',
            'ORDER BY fd.unknown_column ASC',
            'ORDER BY fd.id SIDEWAYS',
        ];
        foreach ($malformedClauses as $clause) {
            $rows = $this->faqRepository->fetchAllFaqs($condition, $clause, -1, [-1], false);

            $this->assertCount(2, $rows, 'The clause is dropped, both rows are returned: ' . $clause);
        }
    }

    public function testIsActiveReturnsTrueForActiveNews(): void
    {
        $this->configuration
            ->getDb()
            ->query(
                "INSERT INTO faqnews (id, lang, header, artikel, datum, active, target) VALUES (6002, 'en', 'Header', 'Body', '20260101000000', 'y', '')",
            );

        $this->assertTrue($this->faqRepository->isActive(6002, 'en', 'news'));
    }

    public function testFetchAllFaqsSupportsNullComparisonConditions(): void
    {
        $this->seedFaqRecord(id: 5090, solutionId: 7590, question: 'With email');

        $notNull = $this->faqRepository->fetchAllFaqs(
            ['fd.id' => ['5090'], 'fd.email' => 'IS NOT NULL'],
            '',
            -1,
            [-1],
            false,
        );
        $null = $this->faqRepository->fetchAllFaqs(['fd.id' => ['5090'], 'fd.email' => 'IS NULL'], '', -1, [-1], false);

        $this->assertCount(1, $notNull);
        $this->assertCount(0, $null);
    }

    /**
     * Restricts a category to the given groups; the user dimension stays at "all users" (-1).
     *
     * @param int[] $groupIds
     */
    private function seedCategoryGroupRestriction(int $categoryId, array $groupIds): void
    {
        $database = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();

        foreach ($groupIds as $groupId) {
            $database->query(sprintf(
                'INSERT INTO %sfaqcategory_group (category_id, group_id) VALUES (%d, %d)',
                $prefix,
                $categoryId,
                $groupId,
            ));
        }

        $database->query(sprintf(
            'INSERT INTO %sfaqcategory_user (category_id, user_id) VALUES (%d, -1)',
            $prefix,
            $categoryId,
        ));
    }

    /**
     * Asks every reader of the repository for the given FAQ and reports the readers that return it.
     *
     * @param int[] $groups
     * @return list<string>
     */
    private function readersReturningFaq(int $faqId, int $solutionId, int $categoryId, int $userId, array $groups): array
    {
        $database = $this->configuration->getDb();
        $repository = $this->faqRepository;
        $condition = ['fd.id' => [(string) $faqId], 'fd.status' => FaqStatus::Published->value];
        $order = 'ORDER BY fd.id ASC';

        $found = [
            'isFaqVisibleForUser' => $repository->isFaqVisibleForUser($faqId, 'en', $userId, $groups, true),
            'getIdFromSolutionId' => $repository->getIdFromSolutionId($solutionId, $userId, $groups, true) !== [],
            'getFaqResult' => $database->numRows(
                $repository->getFaqResult($faqId, 'en', null, false, $userId, $groups, true),
            ) > 0,
            'fetchFaqByIdAndCategoryId' => $repository->fetchFaqByIdAndCategoryId(
                $faqId,
                $categoryId,
                true,
                $userId,
                $groups,
                true,
            ) !== null,
            'fetchRowBySolutionId' => $repository->fetchRowBySolutionId($solutionId, $userId, $groups, true) !== null,
            'fetchAvailableFaqsByCategoryId' => $repository->fetchAvailableFaqsByCategoryId(
                $categoryId,
                'fd',
                'id',
                'ASC',
                $userId,
                $groups,
                true,
            ) !== [],
            'fetchFaqsByIds' => $repository->fetchFaqsByIds((string) $faqId, true, $userId, $groups, true) !== [],
            'fetchStickyFaqs' => in_array($faqId, array_map(
                static fn(object $row): int => (int) $row->id,
                $repository->fetchStickyFaqs($userId, $groups, true),
            ), true),
            'fetchAllFaqs' => $repository->fetchAllFaqs($condition, $order, $userId, $groups, true) !== [],
            'countAllFaqs' => $repository->countAllFaqs($condition, $userId, $groups, true) > 0,
            'queryRenderableFaqsByCategoryId' => $database->numRows(
                $repository->queryRenderableFaqsByCategoryId($categoryId, $order, $userId, $groups, true),
            ) > 0,
            'countRenderableFaqsByCategoryId' => $repository->countRenderableFaqsByCategoryId(
                $categoryId,
                $userId,
                $groups,
                true,
            ) > 0,
            'queryRenderableFaqsByIds' => $database->numRows(
                $repository->queryRenderableFaqsByIds((string) $faqId, 'fd.id', 'ASC', $userId, $groups, true),
            ) > 0,
        ];

        return array_keys(array_filter($found));
    }

    private const array ALL_READERS = [
        'isFaqVisibleForUser',
        'getIdFromSolutionId',
        'getFaqResult',
        'fetchFaqByIdAndCategoryId',
        'fetchRowBySolutionId',
        'fetchAvailableFaqsByCategoryId',
        'fetchFaqsByIds',
        'fetchStickyFaqs',
        'fetchAllFaqs',
        'countAllFaqs',
        'queryRenderableFaqsByCategoryId',
        'countRenderableFaqsByCategoryId',
        'queryRenderableFaqsByIds',
    ];

    /**
     * A FAQ open to everybody inside a category restricted to group 10: the category is the
     * confidentiality boundary, so the record's own "all users, all groups" ACL must not open it.
     */
    private function seedOpenFaqInGroupRestrictedCategory(int $faqId, int $solutionId, int $categoryId): void
    {
        $this->seedFaqRecord(id: $faqId, solutionId: $solutionId, categoryId: $categoryId, sticky: 1);
        $this->seedGroupPermissions($faqId, [-1]);
        $this->seedCategoryGroupRestriction($categoryId, [10]);
    }

    public function testNoReaderReturnsAFaqOfAGroupRestrictedCategoryToAnAnonymousRequester(): void
    {
        $this->seedOpenFaqInGroupRestrictedCategory(5090, 7700, 301);

        $this->assertSame([], $this->readersReturningFaq(5090, 7700, 301, -1, [-1]));
    }

    public function testNoReaderReturnsAFaqOfAGroupRestrictedCategoryToAMemberOfAnotherGroup(): void
    {
        $this->seedOpenFaqInGroupRestrictedCategory(5091, 7701, 302);

        $this->assertSame([], $this->readersReturningFaq(5091, 7701, 302, 8, [-1, 20]));
    }

    public function testEveryReaderReturnsAFaqOfAGroupRestrictedCategoryToAMemberOfTheGroup(): void
    {
        $this->seedOpenFaqInGroupRestrictedCategory(5092, 7702, 303);

        $this->assertSame(self::ALL_READERS, $this->readersReturningFaq(5092, 7702, 303, 7, [-1, 10]));
    }

    public function testNoReaderReturnsAFaqOfAUserRestrictedCategoryToAnotherUser(): void
    {
        $this->seedFaqRecord(id: 5093, solutionId: 7703, categoryId: 304, sticky: 1);
        $this->seedGroupPermissions(5093, [-1]);
        $database = $this->configuration->getDb();
        $prefix = Database::getTablePrefix();
        $database->query(sprintf('INSERT INTO %sfaqcategory_group (category_id, group_id) VALUES (304, -1)', $prefix));
        $database->query(sprintf('INSERT INTO %sfaqcategory_user (category_id, user_id) VALUES (304, 42)', $prefix));

        $this->assertSame([], $this->readersReturningFaq(5093, 7703, 304, -1, [-1]));
        $this->assertSame([], $this->readersReturningFaq(5093, 7703, 304, 8, [-1]));
        $this->assertSame(self::ALL_READERS, $this->readersReturningFaq(5093, 7703, 304, 42, [-1]));
    }

    /**
     * A FAQ that is also filed in a category the requester may see stays readable through that category.
     */
    public function testAFaqStaysReadableThroughItsOtherUnrestrictedCategory(): void
    {
        $this->seedOpenFaqInGroupRestrictedCategory(5094, 7704, 305);
        $this->configuration
            ->getDb()
            ->query(sprintf(
                "INSERT INTO %sfaqcategoryrelations (category_id, category_lang, record_id, record_lang) VALUES (306, 'en', 5094, 'en')",
                Database::getTablePrefix(),
            ));

        $this->assertSame(self::ALL_READERS, $this->readersReturningFaq(5094, 7704, 306, -1, [-1]));
    }
}
