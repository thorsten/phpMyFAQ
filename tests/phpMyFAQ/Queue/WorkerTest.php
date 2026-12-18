<?php

namespace phpMyFAQ\Queue;

use DateTimeImmutable;
use InvalidArgumentException;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Database\Mysqli;
use phpMyFAQ\Queue\Message\SendMailMessage;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\ReservedJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(Worker::class)]
#[UsesClass(JobContext::class)]
#[UsesClass(JobOutcome::class)]
#[UsesClass(Json::class)]
#[UsesClass(Mysqli::class)]
#[UsesClass(ReservedJob::class)]
#[UsesClass(RetryPolicy::class)]
#[UsesClass(RunBudget::class)]
#[UsesClass(SendMailMessage::class)]
class WorkerTest extends TestCase
{
    public function testRunOnceReturnsFalseWhenNoJobExists(): void
    {
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserve')->willReturn(null);

        $worker = new Worker($transport);

        $this->assertFalse($worker->runOnce());
    }

    public function testRunOnceProcessesRegisteredHandlerAndAcknowledgesJob(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->method('reserve')
            ->willReturn(new ReservedJob(5, 'default', json_encode([
                    'class' => SendMailMessage::class,
                    'payload' => [
                        'recipient' => 'user@example.org',
                        'subject' => 'Hello',
                        'body' => 'World',
                    ],
                ], JSON_THROW_ON_ERROR), [], 0));
        $transport->expects($this->once())->method('acknowledge')->with(5)->willReturn(true);
        $transport->expects($this->never())->method('release');

        $receivedMessage = null;
        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (SendMailMessage $message) use (
            &$receivedMessage,
        ): void {
            $receivedMessage = $message;
        });

        $this->assertTrue($worker->runOnce());
        $this->assertInstanceOf(SendMailMessage::class, $receivedMessage);
        $this->assertSame('user@example.org', $receivedMessage->recipient);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function undecodableJobBodyProvider(): array
    {
        return [
            'invalid json' => ['{not json'],
            'missing class key' => ['{"payload":{}}'],
            'unknown message class' => ['{"class":"phpMyFAQ\\\\Queue\\\\Message\\\\DoesNotExist","payload":{}}'],
            'class without message interface' => ['{"class":"stdClass","payload":{}}'],
        ];
    }

    private function job(int $id, int $attempts = 0, ?string $body = null): ReservedJob
    {
        return new ReservedJob(
            id: $id,
            queue: 'default',
            body: $body ?? json_encode([
                'class' => SendMailMessage::class,
                'payload' => ['recipient' => 'user@example.org', 'subject' => 'Hello', 'body' => 'World'],
            ], JSON_THROW_ON_ERROR),
            headers: [],
            attempts: $attempts,
        );
    }

    public function testAFailingHandlerReleasesTheJobWithThePolicyDelay(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('reserve')->willReturn($this->job(5));
        $transport
            ->expects($this->once())
            ->method('release')
            ->with(
                5,
                $this->callback(static fn(DateTimeImmutable $at): bool => abs(
                    $at->getTimestamp() - time() - 60,
                ) <= 2),
                [],
                1,
                $this->stringContains('RuntimeException: boom'),
            )
            ->willReturn(true);
        $transport->expects($this->never())->method('markFailed');
        $transport->expects($this->never())->method('acknowledge');

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (): never {
            throw new RuntimeException('boom');
        });

        $this->assertTrue($worker->runOnce());
    }

    public function testTheLastAttemptMarksTheJobFailedAndKeepsIt(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('reserve')->willReturn($this->job(5, attempts: 2));
        $transport
            ->expects($this->once())
            ->method('markFailed')
            ->with(5, 3, $this->stringContains('RuntimeException: boom'))
            ->willReturn(true);
        $transport->expects($this->never())->method('acknowledge');
        $transport->expects($this->never())->method('release');

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (): never {
            throw new RuntimeException('boom');
        });

        $this->assertTrue($worker->runOnce());
    }

    #[DataProvider('undecodableJobBodyProvider')]
    public function testUndecodableJobsFailAtOnce(string $body): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('reserve')->willReturn($this->job(11, body: $body));
        $transport->expects($this->once())->method('markFailed')->with(11, 1, $this->isString())->willReturn(true);
        $transport->expects($this->never())->method('release');

        $this->assertTrue(new Worker($transport)->runOnce());
    }

    public function testAMissingHandlerFailsAtOnce(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('reserve')->willReturn($this->job(12));
        $transport
            ->expects($this->once())
            ->method('markFailed')
            ->with(12, 1, $this->stringContains('No queue handler registered'))
            ->willReturn(true);

        $this->assertTrue(new Worker($transport)->runOnce());
    }

    public function testRunStopsAtTheJobLimit(): void
    {
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('findStaleReservations')->willReturn([]);
        $transport->method('reserve')->willReturnCallback(fn(): ReservedJob => $this->job(1));
        $transport->method('acknowledge')->willReturn(true);

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (): void {});

        $this->assertSame(3, $worker->run(new RunBudget(maxJobs: 3)));
    }

    public function testRunStopsWhenTheTimeBudgetIsSpent(): void
    {
        $clock = 1000.0;
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('findStaleReservations')->willReturn([]);
        $transport->method('reserve')->willReturnCallback(fn(): ReservedJob => $this->job(1));
        $transport->method('acknowledge')->willReturn(true);

        $worker = new Worker($transport, 900, static function () use (&$clock): float {
            return $clock;
        });
        $worker->registerHandler(SendMailMessage::class, static function () use (&$clock): void {
            $clock += 4.0;
        });

        // 0 s, 4 s and 8 s are inside a 10 s budget; at 12 s the run stops.
        $this->assertSame(3, $worker->run(new RunBudget(maxSeconds: 10)));
    }

    public function testRunPassesTheQueueListToTheTransport(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('findStaleReservations')->willReturn([]);
        $transport->expects($this->once())->method('reserve')->with(['mail', 'export'])->willReturn(null);

        $this->assertSame(0, new Worker($transport)->run(new RunBudget(queues: ['mail', 'export'])));
    }

    public function testRunOnceReleasesWithIncrementedAttemptsOnHandlerFailure(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->method('reserve')
            ->willReturn(new ReservedJob(10, 'default', json_encode([
                    'class' => SendMailMessage::class,
                    'payload' => [
                        'recipient' => 'user@example.org',
                        'subject' => 'Hello',
                        'body' => 'World',
                    ],
                ], JSON_THROW_ON_ERROR), [], 1));
        $transport
            ->expects($this->once())
            ->method('release')
            ->with(10, $this->isInstanceOf(DateTimeImmutable::class), [], 2, $this->isString())
            ->willReturn(true);
        $transport->expects($this->never())->method('acknowledge');

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (): void {
            throw new RuntimeException('Sending failed');
        });

        $this->assertTrue($worker->runOnce());
    }

    public function testRunOnceLogsHandlerExceptionWithMessageClassAndJobId(): void
    {
        $logFile = (string) tempnam(sys_get_temp_dir(), 'pmf-worker-log-');
        $previousErrorLog = ini_set('error_log', $logFile);

        $transport = $this->createStub(DatabaseTransport::class);
        $transport
            ->method('reserve')
            ->willReturn(new ReservedJob(14, 'default', json_encode([
                    'class' => SendMailMessage::class,
                    'payload' => [
                        'recipient' => 'user@example.org',
                        'subject' => 'Hello',
                        'body' => 'World',
                    ],
                ], JSON_THROW_ON_ERROR), [], 2));

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (): void {
            throw new RuntimeException('SMTP server refused the mail');
        });

        try {
            $worker->runOnce();
            $log = (string) file_get_contents($logFile);

            $this->assertStringContainsString('Queue job 14 (' . SendMailMessage::class . ')', $log);
            $this->assertStringContainsString('attempt 3 of 3, job marked as failed', $log);
            $this->assertStringContainsString('RuntimeException: SMTP server refused the mail', $log);
        } finally {
            if ($previousErrorLog !== false) {
                ini_set('error_log', $previousErrorLog);
            }

            if (file_exists($logFile)) {
                unlink($logFile);
            }
        }
    }

    public function testRunOnceLogsAJobThatCannotBeRemovedAfterItFinished(): void
    {
        $logFile = (string) tempnam(sys_get_temp_dir(), 'pmf-worker-log-');
        $previousErrorLog = ini_set('error_log', $logFile);

        $transport = $this->createStub(DatabaseTransport::class);
        $transport
            ->method('reserve')
            ->willReturn(new ReservedJob(21, 'default', json_encode([
                    'class' => SendMailMessage::class,
                    'payload' => ['recipient' => 'user@example.org', 'subject' => 'Hello', 'body' => 'World'],
                ], JSON_THROW_ON_ERROR), [], 0));
        $transport->method('acknowledge')->willReturn(false);

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (): void {});

        try {
            $this->assertTrue($worker->runOnce());
            $this->assertStringContainsString(
                'Queue job 21 could not be removed from the queue after it finished',
                (string) file_get_contents($logFile),
            );
        } finally {
            if ($previousErrorLog !== false) {
                ini_set('error_log', $previousErrorLog);
            }

            if (file_exists($logFile)) {
                unlink($logFile);
            }
        }
    }

    public function testRunStillProcessesJobsWhenReleasingStaleReservationsFails(): void
    {
        $logFile = (string) tempnam(sys_get_temp_dir(), 'pmf-worker-log-');
        $previousErrorLog = ini_set('error_log', $logFile);

        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('findStaleReservations')->willThrowException(new RuntimeException('DB connection lost'));
        $transport->method('reserve')->willReturn(null);

        try {
            $this->assertSame(0, new Worker($transport)->run(RunBudget::unlimited()));
            $this->assertStringContainsString(
                'while releasing stale reservations: RuntimeException: DB connection lost',
                (string) file_get_contents($logFile),
            );
        } finally {
            if ($previousErrorLog !== false) {
                ini_set('error_log', $previousErrorLog);
            }

            if (file_exists($logFile)) {
                unlink($logFile);
            }
        }
    }

    public function testReservationTimeoutMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 1 second, got 0');

        new Worker($this->createStub(DatabaseTransport::class), reservationTimeout: 0);
    }

    public function testRunStopsWhenReserveThrows(): void
    {
        // error_log() output is not captured as test output, so the log is
        // redirected to a file and asserted from there.
        $logFile = (string) tempnam(sys_get_temp_dir(), 'pmf-worker-log-');
        $previousErrorLog = ini_set('error_log', $logFile);

        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('findStaleReservations')->willReturn([]);
        $transport
            ->expects($this->once())
            ->method('reserve')
            ->willThrowException(new RuntimeException('DB connection lost'));

        $worker = new Worker($transport);

        try {
            $processed = $worker->run(new RunBudget(maxJobs: 3));

            $this->assertSame(0, $processed);
            $this->assertStringContainsString('Queue worker error in run()', (string) file_get_contents($logFile));
        } finally {
            if ($previousErrorLog !== false) {
                ini_set('error_log', $previousErrorLog);
            }

            if (file_exists($logFile)) {
                unlink($logFile);
            }
        }
    }

    public function testRunOnceMarksJobFailedWhenMaxRetriesExceeded(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->method('reserve')
            ->willReturn(new ReservedJob(12, 'default', json_encode([
                    'class' => SendMailMessage::class,
                    'payload' => [
                        'recipient' => 'user@example.org',
                        'subject' => 'Hello',
                        'body' => 'World',
                    ],
                ], JSON_THROW_ON_ERROR), [], 2));
        $transport->expects($this->once())->method('markFailed')->with(12, 3, $this->isString())->willReturn(true);
        $transport->expects($this->never())->method('acknowledge');
        $transport->expects($this->never())->method('release');

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (): void {
            throw new RuntimeException('Sending failed');
        });

        $this->assertTrue($worker->runOnce());
    }

    public function testRunProcessesJobsFromEveryQueueByDefault(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->expects($this->exactly(2))
            ->method('reserve')
            ->with([])
            ->willReturnOnConsecutiveCalls(
                new ReservedJob(30, 'mail', json_encode([
                        'class' => SendMailMessage::class,
                        'payload' => [
                            'recipient' => 'user@example.org',
                            'subject' => 'Hello',
                            'body' => 'World',
                        ],
                    ], JSON_THROW_ON_ERROR), [], 0),
                null,
            );
        $transport->expects($this->once())->method('acknowledge')->with(30)->willReturn(true);

        $worker = new Worker($transport);
        $worker->registerHandler(SendMailMessage::class, static function (): void {});

        $this->assertSame(1, $worker->run(RunBudget::unlimited()));
    }

    public function testRunRestrictsProcessingToTheGivenQueue(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->once())->method('reserve')->with(['mail'])->willReturn(null);

        $worker = new Worker($transport);

        $this->assertSame(0, $worker->run(new RunBudget(queues: ['mail'])));
    }
}
