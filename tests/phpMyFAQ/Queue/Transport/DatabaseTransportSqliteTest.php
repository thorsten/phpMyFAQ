<?php

namespace phpMyFAQ\Queue\Transport;

use DateTimeImmutable;
use phpMyFAQ\Configuration;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseTransport::class)]
#[CoversClass(ReservedJob::class)]
#[CoversClass(QueueStatistics::class)]
#[CoversClass(FailedJob::class)]
#[UsesNamespace('phpMyFAQ')]
class DatabaseTransportSqliteTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private DatabaseTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->configuration->getDb()->query('DELETE FROM faqjobs');
        $this->transport = new DatabaseTransport($this->configuration);
    }

    private function body(string $class = 'App\\Message'): string
    {
        return json_encode(['class' => $class, 'payload' => []], JSON_THROW_ON_ERROR);
    }

    public function testHigherPriorityIsReservedFirst(): void
    {
        $low = $this->transport->enqueue($this->body(), priority: 0);
        $high = $this->transport->enqueue($this->body(), priority: 10);

        $this->assertSame($high, $this->transport->reserve()?->id);
        $this->assertSame($low, $this->transport->reserve()?->id);
        $this->assertNull($this->transport->reserve());
    }

    public function testReserveHonoursTheQueueList(): void
    {
        $this->transport->enqueue($this->body(), queue: 'export');
        $mail = $this->transport->enqueue($this->body(), queue: 'mail');
        $default = $this->transport->enqueue($this->body(), queue: 'default');

        $this->assertSame($mail, $this->transport->reserve(['mail', 'default'])?->id);
        $this->assertSame($default, $this->transport->reserve(['mail', 'default'])?->id);
        $this->assertNull($this->transport->reserve(['mail', 'default']));
        $this->assertNotNull($this->transport->reserve());
    }

    public function testAReservedJobIsNotReservedTwice(): void
    {
        $id = $this->transport->enqueue($this->body());

        $this->assertSame($id, $this->transport->reserve()?->id);
        $this->assertNull($this->transport->reserve());
        $this->assertNull($this->transport->reserveById($id));
    }

    public function testFailedJobsAreKeptAndSkipped(): void
    {
        $id = $this->transport->enqueue($this->body('App\\Broken'), queue: 'mail');
        $this->transport->reserve();

        $this->assertTrue($this->transport->markFailed($id, 3, 'RuntimeException: boom'));

        $this->assertNull($this->transport->reserve());
        $this->assertNull($this->transport->reserveById($id));

        $failed = $this->transport->findFailed();
        $this->assertCount(1, $failed);
        $this->assertSame($id, $failed[0]->id);
        $this->assertSame('mail', $failed[0]->queue);
        $this->assertSame('App\\Broken', $failed[0]->messageClass);
        $this->assertSame(3, $failed[0]->attempts);
        $this->assertSame('RuntimeException: boom', $failed[0]->lastError);
    }

    public function testMarkFailedTruncatesLongErrors(): void
    {
        $id = $this->transport->enqueue($this->body());
        $this->transport->reserve();

        $this->transport->markFailed($id, 1, str_repeat('ä', 5000));

        $this->assertSame(2000, mb_strlen($this->transport->findFailed()[0]->lastError));
    }

    public function testRetryFailedMakesTheJobDueAgainWithFreshAttempts(): void
    {
        $id = $this->transport->enqueue($this->body());
        $this->transport->reserve();
        $this->transport->markFailed($id, 3, 'boom');

        $this->assertTrue($this->transport->retryFailed($id));

        $job = $this->transport->reserve();
        $this->assertSame($id, $job?->id);
        $this->assertSame(0, $job?->attempts);
        $this->assertSame([], $this->transport->findFailed());
    }

    public function testRetryFailedIgnoresJobsThatHaveNotFailed(): void
    {
        $id = $this->transport->enqueue($this->body());

        $this->assertFalse($this->transport->retryFailed($id));
    }

    public function testDiscardDeletesOnlyFailedJobs(): void
    {
        $pending = $this->transport->enqueue($this->body());
        $failed = $this->transport->enqueue($this->body(), priority: 5);
        $this->transport->reserve();
        $this->transport->markFailed($failed, 3, 'boom');

        $this->assertFalse($this->transport->discard($pending));
        $this->assertTrue($this->transport->discard($failed));
        $this->assertNotNull($this->transport->find($pending));
        $this->assertNull($this->transport->find($failed));
    }

    public function testDeleteFailedBeforeRemovesOnlyOldFailures(): void
    {
        $old = $this->transport->enqueue($this->body());
        $recent = $this->transport->enqueue($this->body());
        $this->transport->markFailed($old, 3, 'boom');
        $this->transport->markFailed($recent, 3, 'boom');
        $this->configuration
            ->getDb()
            ->query(sprintf("UPDATE faqjobs SET failed_at = '2020-01-01 00:00:00' WHERE id = %d", $old));

        $this->assertSame(1, $this->transport->deleteFailedBefore(new DateTimeImmutable('-30 days')));
        $this->assertNull($this->transport->find($old));
        $this->assertNotNull($this->transport->find($recent));
    }

    public function testReserveByIdLeavesAJobThatIsNotDueYet(): void
    {
        $id = $this->transport->enqueue($this->body(), availableAt: new DateTimeImmutable('+1 hour'));

        $this->assertNull($this->transport->reserveById($id));
        $this->assertFalse($this->transport->find($id)?->failed);
    }

    public function testReserveByIdReturnsTheRowAsItIsAfterTheClaim(): void
    {
        $id = $this->transport->enqueue($this->body());
        $this->transport->reserve();
        $this->transport->release($id, new DateTimeImmutable('-1 second'), ['cursor' => '9', 'done' => 9], 1, 'x');

        // The first read returns what a worker had written before it ran a further chunk.
        $reads = new \ArrayObject();
        $transport = new readonly class($this->configuration, $reads) extends DatabaseTransport {
            public function __construct(Configuration $configuration, private \ArrayObject $reads)
            {
                parent::__construct($configuration);
            }

            public function find(int $jobId): ?ReservedJob
            {
                $this->reads[] = $jobId;
                if (count($this->reads) === 1) {
                    return new ReservedJob($jobId, 'default', '{}', ['cursor' => '3', 'done' => 3], 1);
                }

                return parent::find($jobId);
            }
        };

        $job = $transport->reserveById($id);

        $this->assertSame(['cursor' => '9', 'done' => 9], $job?->headers);
    }

    public function testFindReportsTheFailedState(): void
    {
        $id = $this->transport->enqueue($this->body());
        $this->transport->markFailed($id, 3, 'boom');

        $this->assertTrue($this->transport->find($id)?->failed);
    }

    public function testReleaseStoresAttemptsHeadersAndError(): void
    {
        $id = $this->transport->enqueue($this->body());
        $this->transport->reserve();

        $this->transport->release($id, new DateTimeImmutable('-1 second'), ['cursor' => '4'], 2, 'boom');

        $job = $this->transport->reserve();
        $this->assertSame(2, $job?->attempts);
        $this->assertSame(['cursor' => '4'], $job?->headers);
    }

    public function testReserveMergesLegacyAttemptsHeader(): void
    {
        $id = $this->transport->enqueue($this->body(), ['attempts' => 2]);

        $job = $this->transport->reserve();

        $this->assertSame($id, $job?->id);
        $this->assertSame(2, $job?->attempts);
    }

    public function testStatisticsCountPendingAndFailedPerQueue(): void
    {
        $this->transport->enqueue($this->body(), queue: 'mail');
        $this->transport->enqueue($this->body(), queue: 'mail');
        $failed = $this->transport->enqueue($this->body(), queue: 'export');
        $this->transport->markFailed($failed, 3, 'boom');

        $statistics = [];
        foreach ($this->transport->statistics() as $entry) {
            $statistics[$entry->queue] = $entry;
        }

        $this->assertSame(2, $statistics['mail']->pending);
        $this->assertSame(0, $statistics['mail']->failed);
        $this->assertNotNull($statistics['mail']->oldestPending);
        $this->assertSame(0, $statistics['export']->pending);
        $this->assertSame(1, $statistics['export']->failed);
        $this->assertNull($statistics['export']->oldestPending);
    }

    public function testStatisticsAreEmptyForAnEmptyTable(): void
    {
        $this->assertSame([], $this->transport->statistics());
    }
}
