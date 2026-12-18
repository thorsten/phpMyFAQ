<?php

declare(strict_types=1);

namespace phpMyFAQ\ContentGap;

use DateTime;
use DateTimeImmutable;
use LogicException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseDriver;
use phpMyFAQ\Enums\RatingFeedbackReason;
use phpMyFAQ\Faq\QueryHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[CoversClass(ContentGapRepository::class)]
#[CoversClass(ZeroResultSearch::class)]
#[UsesNamespace('phpMyFAQ')]
final class ContentGapRepositoryTest extends TestCase
{
    private function repository(DatabaseDriver $db): ContentGapRepository
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getDb')->willReturn($db);

        return new ContentGapRepository($configuration);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function timestampProvider(): iterable
    {
        yield 'DateTime object of the native sqlsrv driver' => [
            new DateTime('2026-12-01 10:20:30'),
            '2026-12-01 10:20:30',
        ];
        yield 'pdo_sqlsrv string with milliseconds' => ['2026-12-01 10:20:30.000', '2026-12-01 10:20:30'];
        yield 'plain string' => ['2026-12-01 10:20:30', '2026-12-01 10:20:30'];
    }

    #[DataProvider('timestampProvider')]
    public function testLastSearchedIsNormalisedToADateTimeString(mixed $value, string $expected): void
    {
        $row = new stdClass();
        $row->searchterm = 'sso';
        $row->lang = 'en';
        $row->number = '2';
        $row->last_searched = $value;

        $db = $this->createStub(DatabaseDriver::class);
        $db->method('query')->willReturn(true);
        $db->method('fetchObject')->willReturnOnConsecutiveCalls($row, null);

        $searches = $this->repository($db)->findZeroResultSearches(new ContentGapFilter());

        $this->assertCount(1, $searches);
        $this->assertSame($expected, $searches[0]->lastSearched);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listProvider(): iterable
    {
        yield 'zero-result searches' => ['findZeroResultSearches'];
        yield 'lowest-rated FAQs' => ['findLowestRatedFaqs'];
        yield 'feedback reason counts' => ['countFeedbackReasons'];
        yield 'feedback comments' => ['findFeedbackComments'];
        yield 'unanswered questions' => ['findUnansweredQuestions'];
    }

    #[DataProvider('listProvider')]
    public function testAFailedQueryThrowsInsteadOfReturningAnEmptyList(string $method): void
    {
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('query')->willReturn(false);
        $db->method('error')->willReturn('no such table');
        $repository = $this->repository($db);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('failed: no such table');

        match ($method) {
            'countFeedbackReasons' => $repository->countFeedbackReasons([1], new ContentGapFilter()),
            'findFeedbackComments' => $repository->findFeedbackComments([[1, 'en']], 5),
            'findLowestRatedFaqs' => $repository->findLowestRatedFaqs(
                new ContentGapFilter(),
                new QueryHelper(-1, [-1]),
            ),
            default => $repository->$method(new ContentGapFilter()),
        };
    }

    public function testFeedbackIsInsertedAgainWithAFreshIdWhenTheFirstIdIsTaken(): void
    {
        $queries = [];
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('nextId')->willReturnOnConsecutiveCalls(7, 8);
        $db->method('query')->willReturnCallback(static function (string $query) use (&$queries): bool {
            $queries[] = $query;

            // The first id was taken by a concurrent submission.
            return count($queries) > 1;
        });

        $this->repository($db)->addFeedback(1, 'en', RatingFeedbackReason::Outdated, null);

        $this->assertCount(2, $queries);
        $this->assertStringContainsString('VALUES (7, 1,', $queries[0]);
        $this->assertStringContainsString('VALUES (8, 1,', $queries[1]);
    }

    public function testFeedbackThatCannotBeStoredThrows(): void
    {
        $db = $this->createMock(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('error')->willReturn('disk full');
        $db->expects($this->exactly(3))->method('query')->willReturn(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Storing the rating feedback failed: disk full');

        $this->repository($db)->addFeedback(1, 'en', RatingFeedbackReason::Outdated, 'comment');
    }

    public function testTheExceptionOfADriverThatThrowsReachesTheCaller(): void
    {
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('query')->willThrowException(new LogicException('constraint violated'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('constraint violated');

        $this->repository($db)->addFeedback(1, 'en', RatingFeedbackReason::Outdated, null);
    }

    protected function tearDown(): void
    {
        Database::reset();
    }

    /**
     * @param list<string> $queries receives every query
     * @param list<stdClass> $rows
     */
    private function recordingDriver(array &$queries, array $rows = []): DatabaseDriver
    {
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('query')->willReturnCallback(static function (string $query) use (&$queries): bool {
            $queries[] = $query;

            return true;
        });
        $db->method('fetchObject')->willReturnOnConsecutiveCalls(...[...$rows, null]);

        return $db;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private static function row(array $properties): stdClass
    {
        $row = new stdClass();
        foreach ($properties as $name => $value) {
            $row->$name = $value;
        }

        return $row;
    }

    public function testZeroResultSearchesAreFilteredByLanguageCategoryAndTimeRange(): void
    {
        $queries = [];
        $db = $this->recordingDriver($queries);
        $filter = new ContentGapFilter(
            'DE',
            3,
            new DateTimeImmutable('2026-01-02 03:04:05'),
            new DateTimeImmutable('2026-02-03 04:05:06'),
            10,
        );

        $this->assertSame([], $this->repository($db)->findZeroResultSearches($filter));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString("results = 0 AND lang = 'de' AND category_id = 3", $queries[0]);
        $this->assertStringContainsString("searchdate >= '2026-01-02 03:04:05'", $queries[0]);
        $this->assertStringContainsString("searchdate <= '2026-02-03 04:05:06'", $queries[0]);
        $this->assertStringContainsString('LIMIT 10', $queries[0]);
    }

    public function testTheLimitIsWrittenAsFetchNextForSqlServer(): void
    {
        Database::factory('pdo_sqlsrv');
        $queries = [];

        $this->repository($this->recordingDriver($queries))->findZeroResultSearches(new ContentGapFilter(limit: 7));

        $this->assertStringContainsString('OFFSET 0 ROWS FETCH NEXT 7 ROWS ONLY', $queries[0]);
        $this->assertStringNotContainsString('LIMIT', $queries[0]);
    }

    public function testLowestRatedFaqsAreFilteredAndMapped(): void
    {
        $queries = [];
        $db = $this->recordingDriver($queries, [
            self::row(['id' => '4', 'lang' => 'en', 'question' => ' Why? ', 'average' => '1.3333', 'votes' => '3']),
        ]);

        $faqs = $this->repository($db)->findLowestRatedFaqs(new ContentGapFilter('en', 5), new QueryHelper(-1, [-1]));

        $this->assertSame(
            [
                ['faqId' => 4, 'language' => 'en', 'question' => 'Why?', 'averageRating' => 1.33, 'votes' => 3],
            ],
            $faqs,
        );
        $this->assertStringContainsString("fd.lang = 'en'", $queries[0]);
        $this->assertStringContainsString('fcr.category_id = 5', $queries[0]);
    }

    public function testLowestRatedFaqsAreLimitedToPublishedFaqsInsideTheirPublicationWindow(): void
    {
        $queries = [];

        $this->repository($this->recordingDriver($queries))->findLowestRatedFaqs(
            new ContentGapFilter(),
            new QueryHelper(-1, [-1]),
        );

        $this->assertMatchesRegularExpression(
            "/fv\.usr > 0 AND fd\.status = 'published' AND fd\.date_start <= '(\d{14})' AND fd\.date_end >= '\\1'/",
            $queries[0],
        );
    }

    public function testFeedbackReasonsAreCountedPerFaqAndLanguage(): void
    {
        $queries = [];
        $db = $this->recordingDriver($queries, [
            self::row(['faq_id' => '1', 'lang' => 'en', 'reason' => 'outdated', 'number' => '2']),
            self::row(['faq_id' => '1', 'lang' => 'en', 'reason' => 'unclear', 'number' => '1']),
            self::row(['faq_id' => '2', 'lang' => 'de', 'reason' => 'outdated', 'number' => '4']),
        ]);
        $filter = new ContentGapFilter(from: new DateTimeImmutable('2026-01-02 03:04:05'));

        $counts = $this->repository($db)->countFeedbackReasons([1, 2], $filter);

        $this->assertSame(
            [
                '1:en' => ['outdated' => 2, 'unclear' => 1],
                '2:de' => ['outdated' => 4],
            ],
            $counts,
        );
        $this->assertStringContainsString('faq_id IN (1, 2)', $queries[0]);
        $this->assertStringContainsString("created >= '2026-01-02 03:04:05'", $queries[0]);
    }

    public function testNoFeedbackReasonsAreReadForNoFaqs(): void
    {
        $queries = [];
        $repository = $this->repository($this->recordingDriver($queries));

        $this->assertSame([], $repository->countFeedbackReasons([], new ContentGapFilter()));
        $this->assertSame([], $queries);
    }

    public function testFeedbackCommentsOfOtherLanguagesOfAListedFaqAreDropped(): void
    {
        $queries = [];
        $db = $this->recordingDriver($queries, [
            self::row(['faq_id' => '1', 'lang' => 'en', 'comment' => 'newer']),
            self::row(['faq_id' => '1', 'lang' => 'de', 'comment' => 'other language']),
            self::row(['faq_id' => '1', 'lang' => 'en', 'comment' => 'older']),
        ]);

        $comments = $this->repository($db)->findFeedbackComments([[1, 'en']], 2);

        $this->assertSame(['1:en' => ['newer', 'older']], $comments);
        $this->assertStringContainsString('f.faq_id IN (1)', $queries[0]);
        $this->assertStringContainsString(') < 2 ORDER BY', $queries[0]);
    }

    public function testNoFeedbackCommentsAreReadForNoFaqs(): void
    {
        $queries = [];

        $this->assertSame([], $this->repository($this->recordingDriver($queries))->findFeedbackComments([], 5));
        $this->assertSame([], $queries);
    }

    public function testUnansweredQuestionsAreFilteredAndMapped(): void
    {
        $queries = [];
        $db = $this->recordingDriver($queries, [
            self::row([
                'id' => '9',
                'lang' => 'en',
                'category_id' => '2',
                'question' => 'How?',
                'created' => '20260102030405',
            ]),
        ]);
        $filter = new ContentGapFilter(
            'en',
            2,
            new DateTimeImmutable('2026-01-02 03:04:05'),
            new DateTimeImmutable('2026-02-03 04:05:06'),
        );

        $questions = $this->repository($db)->findUnansweredQuestions($filter);

        $this->assertCount(1, $questions);
        $this->assertSame(9, $questions[0]->id);
        $this->assertSame('How?', $questions[0]->question);
        $this->assertStringContainsString("answer_id = 0 AND lang = 'en' AND category_id = 2", $queries[0]);
        $this->assertStringContainsString("created >= '20260102030405'", $queries[0]);
        $this->assertStringContainsString("created <= '20260203040506'", $queries[0]);
    }

    public function testZeroResultSearchesAreDeletedBeforeAGivenTime(): void
    {
        $queries = [];
        $db = $this->recordingDriver($queries);
        $db->method('affectedRows')->willReturn(4);

        $deleted = $this->repository($db)->deleteZeroResultSearches(new DateTimeImmutable('2026-01-02 03:04:05'));

        $this->assertSame(4, $deleted);
        $this->assertStringContainsString(
            "faqsearches WHERE results = 0 AND searchdate < '2026-01-02 03:04:05'",
            $queries[0],
        );
    }

    public function testAllZeroResultSearchesAreDeletedWithoutATime(): void
    {
        $queries = [];
        $db = $this->recordingDriver($queries);

        $this->repository($db)->deleteZeroResultSearches();

        $this->assertStringEndsWith('faqsearches WHERE results = 0', $queries[0]);
    }

    public function testFeedbackIsDeletedBeforeAGivenTimeOrCompletely(): void
    {
        $queries = [];
        $db = $this->recordingDriver($queries);
        $repository = $this->repository($db);

        $repository->deleteFeedback(new DateTimeImmutable('2026-01-02 03:04:05'));
        $repository->deleteFeedback();

        $this->assertStringEndsWith("faqrating_feedback WHERE created < '2026-01-02 03:04:05'", $queries[0]);
        $this->assertStringEndsWith('faqrating_feedback', $queries[1]);
    }

    public function testRejectedDeletionsThrow(): void
    {
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('query')->willReturn(false);
        $db->method('error')->willReturn('locked');
        $repository = $this->repository($db);

        try {
            $repository->deleteZeroResultSearches();
            $this->fail('Expected a RuntimeException');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('Deleting content gap data failed: locked', $runtimeException->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Deleting content gap data failed: locked');
        $repository->deleteFeedback();
    }
}
