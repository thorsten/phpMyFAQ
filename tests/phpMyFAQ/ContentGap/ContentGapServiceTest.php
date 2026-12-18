<?php

declare(strict_types=1);

namespace phpMyFAQ\ContentGap;

use DateTimeImmutable;
use phpMyFAQ\CategoryAccessTestTrait;
use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\RatingFeedbackReason;
use phpMyFAQ\Faq\QueryHelper;
use phpMyFAQ\Faq\ReadScope;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContentGapService::class)]
#[CoversClass(ContentGapRepository::class)]
#[CoversClass(ZeroResultSearch::class)]
#[CoversClass(LowRatedFaq::class)]
#[CoversClass(UnansweredQuestion::class)]
#[UsesNamespace('phpMyFAQ')]
final class ContentGapServiceTest extends TestCase
{
    use CategoryAccessTestTrait;
    use TestDatabaseTrait;

    private Configuration $configuration;

    private ContentGapService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->service = new ContentGapService(new ContentGapRepository($this->configuration));

        foreach ([
            'faqsearches',
            'faqrating_feedback',
            'faqvoting',
            'faqquestions',
            'faqdata',
            'faqdata_user',
            'faqdata_group',
        ] as $table) {
            $this->configuration->getDb()->query('DELETE FROM ' . $table);
        }
    }

    private function search(int $id, string $term, string $lang, ?int $results, string $date, ?int $category = null): void
    {
        $this->configuration->getDb()->query(sprintf(
            "INSERT INTO faqsearches (id, lang, searchterm, searchdate, results, category_id) VALUES (%d, '%s', '%s', '%s', %s, %s)",
            $id,
            $lang,
            $this->configuration->getDb()->escape($term),
            $date,
            $results === null ? 'NULL' : (string) $results,
            $category === null ? 'NULL' : (string) $category,
        ));
    }

    /** A visitor who is not logged in: sees the FAQs open to everyone */
    private function anonymous(): QueryHelper
    {
        return new QueryHelper(-1, [-1]);
    }

    private function createFaq(int $id, string $lang, string $status = 'published', int $userId = -1): void
    {
        $db = $this->configuration->getDb();
        $db->query(sprintf('INSERT INTO faqdata_user (record_id, user_id) VALUES (%d, %d)', $id, $userId));
        $db->query(sprintf('INSERT INTO faqdata_group (record_id, group_id) VALUES (%d, -1)', $id));
        $this->configuration->getDb()->query(sprintf(
            "INSERT INTO faqdata (id, lang, solution_id, revision_id, status, sticky, keywords, thema, content, author, "
            . "email, comment, updated, date_start, date_end, notes, sticky_order) VALUES (%d, '%s', %d, 0, '%s', 0, '', "
            . "'Question %d', 'Answer', 'Author', 'author@example.org', 'y', '20261201100000', '00000000000000', "
            . "'99991231235959', '', 0)",
            $id,
            $lang,
            $id + 1000,
            $status,
            $id,
        ));
        $this->placeFaqInPublicCategory($db, $id, $lang);
    }

    public function testZeroResultSearchesAreAggregatedPerTermAndLanguage(): void
    {
        $this->search(1, 'sso', 'en', 0, '2026-12-01 10:00:00');
        $this->search(2, 'sso', 'en', 0, '2026-12-03 09:00:00');
        $this->search(3, 'sso', 'de', 0, '2026-12-02 09:00:00');
        $this->search(4, 'saml', 'en', 0, '2026-12-02 09:00:00');
        $this->search(5, 'login', 'en', 4, '2026-12-02 09:00:00');
        $this->search(6, 'legacy', 'en', null, '2026-12-02 09:00:00');

        $rows = $this->service->getZeroResultSearches(new ContentGapFilter());

        $this->assertCount(3, $rows);
        $this->assertSame('sso', $rows[0]->searchTerm);
        $this->assertSame('en', $rows[0]->language);
        $this->assertSame(2, $rows[0]->count);
        $this->assertSame('2026-12-03 09:00:00', $rows[0]->lastSearched);

        $german = $this->service->getZeroResultSearches(new ContentGapFilter(language: 'de'));
        $this->assertCount(1, $german);
        $this->assertSame('de', $german[0]->language);
    }

    public function testZeroResultSearchTermsAreDecoded(): void
    {
        // Search::logSearchTerm() stores htmlspecialchars() output
        $this->search(1, htmlspecialchars('c++ & "quotes" <b>', ENT_QUOTES | ENT_HTML5), 'en', 0, '2026-12-01 10:00:00');

        $rows = $this->service->getZeroResultSearches(new ContentGapFilter());

        $this->assertSame('c++ & "quotes" <b>', $rows[0]->searchTerm);
        $this->assertSame('c++ & "quotes" <b>', $rows[0]->jsonSerialize()['searchTerm']);
    }

    public function testCategoryFilterMatchesOnlyRestrictedSearches(): void
    {
        $this->search(1, 'invoice', 'en', 0, '2026-12-01 10:00:00', 3);
        $this->search(2, 'refund', 'en', 0, '2026-12-01 10:00:00');
        $this->search(3, 'vat', 'en', 0, '2026-12-01 10:00:00', 4);

        $inCategory = $this->service->getZeroResultSearches(new ContentGapFilter(categoryId: 3));
        $all = $this->service->getZeroResultSearches(new ContentGapFilter());

        $this->assertSame(['invoice'], array_map(static fn(ZeroResultSearch $row): string => $row->searchTerm, $inCategory));
        $this->assertCount(3, $all);
    }

    public function testTimeRangeAndLimitRestrictZeroResultSearches(): void
    {
        $this->search(1, 'old', 'en', 0, '2026-10-31 23:59:59');
        $this->search(2, 'first', 'en', 0, '2026-11-01 00:00:00');
        $this->search(3, 'last', 'en', 0, '2026-11-30 23:59:59');
        $this->search(4, 'new', 'en', 0, '2026-12-01 00:00:00');

        $november = ContentGapFilter::fromQuery(['from' => '2026-11-01', 'to' => '2026-11-30']);
        $terms = array_map(
            static fn(ZeroResultSearch $row): string => $row->searchTerm,
            $this->service->getZeroResultSearches($november),
        );
        sort($terms);

        $this->assertSame(['first', 'last'], $terms);
        $this->assertCount(1, $this->service->getZeroResultSearches(new ContentGapFilter(limit: 1)));
    }

    public function testFeedbackIsStoredNormalisedAndCountedPerFaq(): void
    {
        $db = $this->configuration->getDb();
        $faqId = 7;
        $lang = 'en';
        $this->createFaq($faqId, $lang);
        $db->query(sprintf("INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (1, %d, 3, 2, '0', '')", $faqId));

        $this->service->recordFeedback($faqId, $lang, RatingFeedbackReason::Outdated, '  <b>Prices</b> changed  ');
        $this->service->recordFeedback($faqId, $lang, RatingFeedbackReason::Outdated, '   ');
        $this->service->recordFeedback($faqId, $lang, RatingFeedbackReason::Incomplete, str_repeat('ä', 600));

        $rows = $this->service->getLowestRatedFaqs(new ContentGapFilter(language: $lang), $this->anonymous());

        $this->assertCount(1, $rows);
        $this->assertSame($faqId, $rows[0]->faqId);
        $this->assertSame(1.5, $rows[0]->averageRating);
        $this->assertSame(2, $rows[0]->votes);
        $this->assertSame(
            ['outdated' => 2, 'incomplete' => 1, 'hard_to_understand' => 0, 'did_not_answer' => 0],
            $rows[0]->reasons,
        );

        $comments = $this->service->getFeedbackComments($rows)[ContentGapRepository::feedbackKey($faqId, $lang)];
        $this->assertCount(2, $comments, 'An empty comment is stored as NULL and not listed.');
        $this->assertContains('Prices changed', $comments);
        $this->assertContains(str_repeat('ä', 500), $comments);

        $stored = $db->fetchObject($db->query('SELECT COUNT(*) AS number FROM faqrating_feedback WHERE comment IS NULL'));
        $this->assertSame(1, (int) $stored->number);
    }

    public function testLowestRatedFaqsAreOrderedWorstFirstAndSkipFaqsWithoutVotes(): void
    {
        $db = $this->configuration->getDb();
        $ids = [11, 12, 13];
        $this->createFaq($ids[0], 'en');
        $this->createFaq($ids[1], 'en');
        $this->createFaq($ids[2], 'en');
        $this->createFaq(14, 'en', 'draft');
        $db->query("INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (3, 14, 1, 1, '0', '')");

        $db->query(sprintf("INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (1, %d, 8, 2, '0', '')", $ids[0]));
        $db->query(sprintf("INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (2, %d, 2, 2, '0', '')", $ids[1]));

        $rows = $this->service->getLowestRatedFaqs(new ContentGapFilter(), $this->anonymous());

        $this->assertCount(2, $rows, 'FAQs without votes and unpublished FAQs are skipped.');
        $this->assertSame($ids[1], $rows[0]->faqId);
        $this->assertSame(1.0, $rows[0]->averageRating);
        $this->assertSame(4.0, $rows[array_key_last($rows)]->averageRating);
    }

    public function testLowestRatedFaqsHideFaqsTheRequesterMayNotRead(): void
    {
        $db = $this->configuration->getDb();
        $this->createFaq(21, 'en');
        $this->createFaq(22, 'de');
        $this->createFaq(23, 'en', userId: 5);
        foreach ([21, 22, 23] as $voteId => $faqId) {
            $db->query(sprintf(
                "INSERT INTO faqvoting (id, artikel, vote, usr, datum, ip) VALUES (%d, %d, 1, 1, '0', '')",
                $voteId + 1,
                $faqId,
            ));
        }

        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn(RightScope::ofGrants(new RightGrant(languages: ['en'])));
        $englishReader = new QueryHelper(5, [-1], ReadScope::forUser($permission, 5));

        $faqIds = static fn(array $rows): array => array_map(static fn(LowRatedFaq $faq): int => $faq->faqId, $rows);

        $this->assertSame(
            [21, 22],
            $faqIds($this->service->getLowestRatedFaqs(new ContentGapFilter(), $this->anonymous())),
            'The record ACL hides a FAQ restricted to one user.',
        );
        $this->assertSame(
            [21, 23],
            $faqIds($this->service->getLowestRatedFaqs(new ContentGapFilter(), $englishReader)),
            'The FAQ read scope hides languages outside the grant.',
        );
    }

    public function testFeedbackCommentsAreCappedPerFaqAndReadOnlyForTheListedLanguages(): void
    {
        $db = $this->configuration->getDb();
        $rows = [
            [1, 31, 'en', 'en oldest', '2026-12-01 10:00:00'],
            [2, 31, 'en', 'en middle', '2026-12-02 10:00:00'],
            [3, 31, 'en', 'en newest', '2026-12-02 10:00:00'],
            [4, 32, 'de', 'de only', '2026-12-01 10:00:00'],
            [5, 31, 'de', 'other language of a listed id', '2026-12-03 10:00:00'],
            [6, 33, 'en', 'not listed', '2026-12-03 10:00:00'],
        ];
        foreach ($rows as [$id, $faqId, $lang, $comment, $created]) {
            $db->query(sprintf(
                "INSERT INTO faqrating_feedback (id, faq_id, lang, reason, comment, created) "
                . "VALUES (%d, %d, '%s', 'outdated', '%s', '%s')",
                $id,
                $faqId,
                $lang,
                $comment,
                $created,
            ));
        }

        $comments = $this->service->getFeedbackComments([
            new LowRatedFaq(31, 'en', 'Question', 1.0, 1, []),
            new LowRatedFaq(32, 'de', 'Question', 1.0, 1, []),
        ], limit: 2);

        $this->assertSame(['31:en' => ['en newest', 'en middle'], '32:de' => ['de only']], $comments);
        $this->assertSame([], $this->service->getFeedbackComments([]));
    }

    public function testUnansweredQuestionsExcludeAnsweredOnesAndExposeNoAuthor(): void
    {
        $db = $this->configuration->getDb();
        $db->query("INSERT INTO faqquestions (id, lang, username, email, category_id, question, created, is_visible, answer_id) "
            . "VALUES (1, 'en', 'Ann', 'ann@example.org', 2, 'How do I export?', '20261201100000', 'Y', 0)");
        $db->query("INSERT INTO faqquestions (id, lang, username, email, category_id, question, created, is_visible, answer_id) "
            . "VALUES (2, 'en', 'Bob', 'bob@example.org', 2, 'Answered already', '20261202100000', 'Y', 9)");
        $db->query("INSERT INTO faqquestions (id, lang, username, email, category_id, question, created, is_visible, answer_id) "
            . "VALUES (3, 'de', 'Cem', 'cem@example.org', 5, 'Wie exportiere ich?', '20261203100000', 'N', 0)");

        $all = $this->service->getUnansweredQuestions(new ContentGapFilter());
        $this->assertSame([3, 1], array_map(static fn(UnansweredQuestion $q): int => $q->id, $all));

        $json = json_encode($all, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('example.org', $json);
        $this->assertStringNotContainsString('Ann', $json);

        $this->assertCount(1, $this->service->getUnansweredQuestions(new ContentGapFilter(language: 'de')));
        $this->assertCount(1, $this->service->getUnansweredQuestions(new ContentGapFilter(categoryId: 2)));
        $this->assertCount(
            1,
            $this->service->getUnansweredQuestions(ContentGapFilter::fromQuery(['from' => '2026-12-03'])),
        );
    }

    public function testPurgeKeepsSuccessfulAndLegacySearchRows(): void
    {
        $this->search(1, 'old gap', 'en', 0, '2026-01-01 10:00:00');
        $this->search(2, 'new gap', 'en', 0, '2026-12-01 10:00:00');
        $this->search(3, 'old hit', 'en', 5, '2026-01-01 10:00:00');
        $this->search(4, 'old legacy', 'en', null, '2026-01-01 10:00:00');
        $db = $this->configuration->getDb();
        $db->query("INSERT INTO faqrating_feedback (id, faq_id, lang, reason, comment, created) VALUES (1, 1, 'en', 'outdated', NULL, '2026-01-01 10:00:00')");
        $db->query("INSERT INTO faqrating_feedback (id, faq_id, lang, reason, comment, created) VALUES (2, 1, 'en', 'outdated', NULL, '2026-12-01 10:00:00')");

        $deleted = $this->service->purgeOlderThan(new DateTimeImmutable('2026-06-01 00:00:00'));

        $this->assertSame(2, $deleted);
        $remaining = [];
        $result = $db->query('SELECT searchterm FROM faqsearches ORDER BY id');
        while (($row = $db->fetchObject($result)) instanceof \stdClass) {
            $remaining[] = (string) $row->searchterm;
        }
        $this->assertSame(['new gap', 'old hit', 'old legacy'], $remaining);
        $feedback = $db->fetchObject($db->query('SELECT COUNT(*) AS number FROM faqrating_feedback'));
        $this->assertSame(1, (int) $feedback->number);
    }

    public function testClearDeletesAllGapDataButNoOtherSearchRows(): void
    {
        $this->search(1, 'gap', 'en', 0, '2026-12-01 10:00:00');
        $this->search(2, 'hit', 'en', 5, '2026-12-01 10:00:00');
        $this->service->recordFeedback(1, 'en', RatingFeedbackReason::DidNotAnswer, null);

        $this->service->clear();

        $db = $this->configuration->getDb();
        $this->assertSame([], $this->service->getZeroResultSearches(new ContentGapFilter()));
        $this->assertSame(1, (int) $db->fetchObject($db->query('SELECT COUNT(*) AS number FROM faqsearches'))->number);
        $this->assertSame(0, (int) $db->fetchObject($db->query('SELECT COUNT(*) AS number FROM faqrating_feedback'))->number);
    }
}
