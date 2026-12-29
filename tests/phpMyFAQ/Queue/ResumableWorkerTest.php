<?php

namespace phpMyFAQ\Queue;

use DateTimeImmutable;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Queue\Handler\ResumableHandler;
use phpMyFAQ\Queue\Message\QueueMessageInterface;
use phpMyFAQ\Queue\Message\SendMailMessage;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\ReservedJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Worker::class)]
#[UsesClass(Json::class)]
#[UsesClass(SendMailMessage::class)]
#[UsesClass(ReservedJob::class)]
#[UsesClass(JobOutcome::class)]
#[UsesClass(JobContext::class)]
#[UsesClass(RetryPolicy::class)]
#[UsesClass(RunBudget::class)]
class ResumableWorkerTest extends TestCase
{
    /**
     * @param array<string, mixed> $headers
     */
    private function job(array $headers = []): ReservedJob
    {
        return new ReservedJob(
            id: 9,
            queue: 'default',
            body: json_encode([
                'class' => SendMailMessage::class,
                'payload' => ['recipient' => 'user@example.org', 'subject' => 'Hello', 'body' => 'World'],
            ], JSON_THROW_ON_ERROR),
            headers: $headers,
            attempts: 1,
        );
    }

    private function handler(JobOutcome $outcome, ?JobContext &$seen = null): ResumableHandler
    {
        return new class($outcome, $seen) implements ResumableHandler {
            public function __construct(
                private readonly JobOutcome $outcome,
                private ?JobContext &$seen,
            ) {
            }

            public function handle(QueueMessageInterface $message, JobContext $context): JobOutcome
            {
                $this->seen = $context;

                return $this->outcome;
            }
        };
    }

    public function testContinueStoresCursorAndProgressWithoutCountingAnAttempt(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->expects($this->once())
            ->method('release')
            ->with(
                9,
                $this->isInstanceOf(DateTimeImmutable::class),
                ['cursor' => '3', 'done' => 3, 'total' => 10, 'continuations' => 1],
                1,
                null,
            )
            ->willReturn(true);
        $transport->expects($this->never())->method('acknowledge');

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::continue('3', 3, 10)));

        $this->assertSame('continue', $worker->process($this->job())->status);
    }

    public function testTheStoredCursorIsHandedToTheNextChunk(): void
    {
        $seen = null;
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('acknowledge')->willReturn(true);

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::finished(), $seen));

        $outcome = $worker->process($this->job(['cursor' => '3', 'done' => 3, 'total' => 10, 'continuations' => 1]));

        $this->assertTrue($outcome->isFinished());
        $this->assertSame('3', $seen?->cursor);
    }

    public function testTheDeadlineIsPassedToTheHandler(): void
    {
        $seen = null;
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('acknowledge')->willReturn(true);

        $worker = new Worker($transport, 900, static fn(): float => 1230.0);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::finished(), $seen));
        $worker->process($this->job(), 1234.5);

        $this->assertSame(1234.5, $seen?->deadline);
    }

    public function testAChunkGetsAtMostTwentySecondsOfALongRun(): void
    {
        $seen = null;
        $now = 1000.0;
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserve')->willReturnOnConsecutiveCalls($this->job(), null);
        $transport->method('acknowledge')->willReturn(true);
        $transport->method('findStaleReservations')->willReturn([]);

        $worker = new Worker($transport, 900, static fn(): float => $now);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::finished(), $seen));
        $worker->run(new RunBudget(0, 3600));

        $this->assertInstanceOf(JobContext::class, $seen);
        $this->assertSame(1020.0, $seen->deadline);
        $this->assertLessThanOrEqual(20.0, $seen->deadline - $now);
    }

    public function testAnEarlierRunDeadlineIsKeptForTheChunk(): void
    {
        $seen = null;
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('acknowledge')->willReturn(true);

        $worker = new Worker($transport, 900, static fn(): float => 1000.0);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::finished(), $seen));
        $worker->process($this->job(), 1005.0);

        $this->assertSame(1005.0, $seen?->deadline);
    }

    public function testJobThatNeverFinishesIsFailedAfterContinuationLimit(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->expects($this->once())
            ->method('markFailed')
            ->with(9, 1, $this->stringContains('1000'))
            ->willReturn(true);
        $transport->expects($this->never())->method('release');

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::continue('3', 3, 10)));

        $outcome = $worker->process($this->job(['cursor' => '3', 'continuations' => 1000]));

        $this->assertSame('failed', $outcome->status);
    }

    public function testAPlainCallableCountsAsFinished(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->once())->method('acknowledge')->with(9)->willReturn(true);

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (): void {});

        $this->assertTrue($worker->process($this->job())->isFinished());
    }

    public function testAThrowingResumableHandlerIsRetried(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->once())->method('release')->willReturn(true);

        $handler = new class implements ResumableHandler {
            public function handle(QueueMessageInterface $message, JobContext $context): JobOutcome
            {
                throw new \RuntimeException('disk full');
            }
        };

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $handler);

        $this->assertSame('retry', $worker->process($this->job())->status);
    }

    public function testAHandlerReportingFailureMarksTheJobFailed(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->once())->method('markFailed')->with(9, 2, $this->anything())->willReturn(true);
        $transport->expects($this->never())->method('release');

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::failed()));

        $this->assertSame('failed', $worker->process($this->job())->status);
    }

    public function testAHandlerAskingForARetryReleasesTheJobWithAnAttemptAndDelay(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->expects($this->once())
            ->method('release')
            ->with(
                9,
                $this->greaterThan(new DateTimeImmutable()),
                [],
                2,
                $this->stringContains('retry'),
            )
            ->willReturn(true);
        $transport->expects($this->never())->method('markFailed');

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::retry()));

        $this->assertSame('retry', $worker->process($this->job())->status);
    }

    public function testAFailedReleaseOnContinueIsReportedAsRetry(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->once())->method('release')->willReturn(false);

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::continue('3', 3, 10)));

        $this->assertSame('retry', @$worker->process($this->job())->status);
    }

    public function testACursorThatCannotBeEncodedFailsTheJob(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('release')->willThrowException(new \JsonException('Malformed UTF-8'));
        $transport
            ->expects($this->once())
            ->method('markFailed')
            ->with(9, 1, $this->stringContains('cursor'))
            ->willReturn(true);

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::continue("\xB1", 3, 10)));

        $this->assertSame('failed', @$worker->process($this->job())->status);
    }

    public function testASettleFailureAfterAThrowingHandlerDoesNotEscape(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->once())->method('release')->willThrowException(new \RuntimeException('db gone'));

        $handler = new class implements ResumableHandler {
            public function handle(QueueMessageInterface $message, JobContext $context): JobOutcome
            {
                throw new \RuntimeException('disk full');
            }
        };

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $handler);

        $this->assertSame('retry', @$worker->process($this->job())->status);
    }

    public function testAThrowingAcknowledgeDoesNotEscape(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->once())->method('acknowledge')->willThrowException(new \RuntimeException('db gone'));

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, $this->handler(JobOutcome::finished()));

        $this->assertSame('retry', @$worker->process($this->job())->status);
    }
}
