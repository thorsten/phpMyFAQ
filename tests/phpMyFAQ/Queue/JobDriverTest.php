<?php

namespace phpMyFAQ\Queue;

use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\ReservedJob;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(JobDriver::class)]
#[UsesClass(JobOutcome::class)]
#[UsesClass(ReservedJob::class)]
class JobDriverTest extends TestCase
{
    /**
     * @param array<string, mixed> $headers
     */
    private function job(array $headers = [], bool $failed = false): ReservedJob
    {
        return new ReservedJob(id: 4, queue: 'backup', body: '{}', headers: $headers, attempts: 0, failed: $failed);
    }

    public function testAdvanceRunsOneChunkWithAFiveSecondDeadline(): void
    {
        $job = $this->job();
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserveById')->willReturn($job);

        $worker = $this->createMock(Worker::class);
        $worker
            ->expects($this->once())
            ->method('process')
            ->with($job, 1005.0)
            ->willReturn(JobOutcome::continue('2', 2, 9));

        $driver = new JobDriver($transport, $worker, static fn(): float => 1000.0);

        $this->assertSame(['status' => 'continue', 'done' => 2, 'total' => 9], $driver->advance(4));
    }

    public function testStaleReservationsAreReleasedBeforeTheJobIsReserved(): void
    {
        $calls = [];
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserveById')->willReturnCallback(static function () use (&$calls): ?ReservedJob {
            $calls[] = 'reserve';

            return null;
        });
        $transport->method('find')->willReturn(null);

        $worker = $this->createMock(Worker::class);
        $worker
            ->expects($this->once())
            ->method('releaseStaleReservations')
            ->willReturnCallback(static function () use (&$calls): int {
                $calls[] = 'release';

                return 1;
            });

        new JobDriver($transport, $worker)->advance(4);

        $this->assertSame(['release', 'reserve'], $calls);
    }

    public function testAFailingStaleReleaseStillAdvancesTheJob(): void
    {
        $job = $this->job();
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserveById')->willReturn($job);

        $worker = $this->createStub(Worker::class);
        $worker->method('releaseStaleReservations')->willThrowException(new \RuntimeException('locked'));
        $worker->method('process')->willReturn(JobOutcome::finished());

        $previous = ini_set('error_log', '/dev/null');
        try {
            $progress = new JobDriver($transport, $worker)->advance(4);
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $this->assertSame('finished', $progress['status']);
    }

    public function testAJobHeldByAWorkerReportsItsStoredProgressAndRunsNothing(): void
    {
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserveById')->willReturn(null);
        $transport->method('find')->willReturn($this->job(['done' => 5, 'total' => 9]));

        $worker = $this->createMock(Worker::class);
        $worker->expects($this->never())->method('process');

        $this->assertSame(
            ['status' => 'continue', 'done' => 5, 'total' => 9],
            new JobDriver($transport, $worker)->advance(4),
        );
    }

    public function testAFailedJobReportsFailed(): void
    {
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserveById')->willReturn(null);
        $transport->method('find')->willReturn($this->job(['done' => 5, 'total' => 9], failed: true));

        $this->assertSame(
            ['status' => 'failed', 'done' => 5, 'total' => 9],
            new JobDriver($transport, $this->createStub(Worker::class))->advance(4),
        );
    }

    public function testAdvanceNeverRunsAFailedJobOrOneThatCannotBeReserved(): void
    {
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserveById')->willReturn(null);
        $transport->method('find')->willReturn($this->job(failed: true));
        $worker = $this->createMock(Worker::class);
        $worker->expects($this->never())->method('process');

        $driver = new JobDriver($transport, $worker);

        $this->assertSame('failed', $driver->advance(4)['status']);

        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserveById')->willReturn(null);
        $transport->method('find')->willReturn($this->job());
        $this->assertSame('continue', new JobDriver($transport, $worker)->advance(4)['status']);
    }

    public function testAJobThatIsGoneReportsFinished(): void
    {
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('reserveById')->willReturn(null);
        $transport->method('find')->willReturn(null);

        $driver = new JobDriver($transport, $this->createStub(Worker::class));

        $this->assertSame(['status' => 'finished', 'done' => 0, 'total' => 0], $driver->advance(4));
        $this->assertSame(['status' => 'finished', 'done' => 0, 'total' => 0], $driver->progress(4));
    }

    public function testProgressNeverReservesOrRuns(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->never())->method('reserveById');
        $transport->method('find')->willReturn($this->job(['done' => 'x', 'total' => -3]));

        // Garbage in the headers must not reach the client as garbage.
        $this->assertSame(
            ['status' => 'continue', 'done' => 0, 'total' => 0],
            new JobDriver($transport, $this->createStub(Worker::class))->progress(4),
        );
    }
}
