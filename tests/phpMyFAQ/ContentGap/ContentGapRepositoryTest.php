<?php

declare(strict_types=1);

namespace phpMyFAQ\ContentGap;

use DateTime;
use LogicException;
use phpMyFAQ\Configuration;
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
        yield 'DateTime object of the native sqlsrv driver' => [new DateTime('2026-12-01 10:20:30'), '2026-12-01 10:20:30'];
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
            'findLowestRatedFaqs' => $repository->findLowestRatedFaqs(new ContentGapFilter(), new QueryHelper(-1, [-1])),
            default => $repository->$method(new ContentGapFilter()),
        };
    }

    public function testFeedbackIsInsertedAgainWithAFreshIdWhenTheFirstIdIsTaken(): void
    {
        $queries = [];
        $db = $this->createStub(DatabaseDriver::class);
        $db->method('escape')->willReturnArgument(0);
        $db->method('nextId')->willReturnOnConsecutiveCalls(7, 8);
        $db
            ->method('query')
            ->willReturnCallback(static function (string $query) use (&$queries): bool {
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
}
