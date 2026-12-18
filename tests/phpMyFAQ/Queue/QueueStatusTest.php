<?php

namespace phpMyFAQ\Queue;

use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\Runner\PostResponseCapability;
use phpMyFAQ\Queue\Runner\RunnerMode;
use phpMyFAQ\Queue\Runner\RunState;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\QueueStatistics;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(QueueStatus::class)]
#[UsesClass(QueueStatistics::class)]
#[UsesClass(RunnerMode::class)]
class QueueStatusTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    /**
     * @param list<QueueStatistics> $statistics
     */
    private function queueStatus(
        array $statistics,
        ?int $secondsSinceLastRun,
        string $mode = 'in-request',
        bool $capable = true,
        mixed $stallSeconds = '3600',
    ): QueueStatus {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(static fn(string $key): mixed => match ($key) {
            'queue.runner' => $mode,
            'queue.stallWarningSeconds' => $stallSeconds,
            default => null,
        });

        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('statistics')->willReturn($statistics);

        $state = $this->createStub(RunState::class);
        $state->method('secondsSinceLastRun')->willReturn($secondsSinceLastRun);

        $capability = $this->createStub(PostResponseCapability::class);
        $capability->method('isAvailable')->willReturn($capable);

        return new QueueStatus($configuration, $transport, $state, $capability, static fn(): int => self::NOW);
    }

    private function dueSince(int $seconds): string
    {
        return date('Y-m-d H:i:s', self::NOW - $seconds);
    }

    public function testTotalsAddUpAcrossQueues(): void
    {
        $status = $this->queueStatus([
            new QueueStatistics('mail', 3, 1, $this->dueSince(10)),
            new QueueStatistics('export', 2, 4, $this->dueSince(20)),
        ], 30);

        $this->assertSame(5, $status->pending());
        $this->assertSame(5, $status->failed());
        $this->assertSame(RunnerMode::InRequest, $status->mode());
    }

    /**
     * @return array<string, array{int, int|null, bool}>
     */
    public static function stallCases(): array
    {
        return [
            'old job, no run ever' => [7200, null, true],
            'old job, last run long ago' => [7200, 7200, true],
            'old job, recent run' => [7200, 60, false],
            'fresh job, no run ever' => [30, null, false],
            'job exactly at the limit' => [3600, null, false],
        ];
    }

    #[DataProvider('stallCases')]
    public function testStalledNeedsAnOldDueJobAndNoRecentRun(int $dueSince, ?int $sinceLastRun, bool $expected): void
    {
        $status = $this->queueStatus([new QueueStatistics('mail', 1, 0, $this->dueSince($dueSince))], $sinceLastRun);

        $this->assertSame($expected, $status->isStalled());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function driverTimestamps(): array
    {
        return [
            'fractional seconds, old' => [date('Y-m-d H:i:s', self::NOW - 7200) . '.123456', true],
            'zone suffix, old' => [date('Y-m-d H:i:s', self::NOW - 7200) . '+00', true],
            'fractional seconds, fresh' => [date('Y-m-d H:i:s', self::NOW - 30) . '.5', false],
        ];
    }

    #[DataProvider('driverTimestamps')]
    public function testDriverStyleTimestampsAreReadByTheirFirstNineteenCharacters(
        string $timestamp,
        bool $expected,
    ): void {
        $status = $this->queueStatus([new QueueStatistics('mail', 1, 0, $timestamp)], null);

        $this->assertSame($expected, $status->isStalled());
    }

    public function testAFailingTransportPropagatesToTheCaller(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('statistics')->willThrowException(new \RuntimeException('no such table'));

        $status = new QueueStatus(
            $configuration,
            $transport,
            $this->createStub(RunState::class),
            $this->createStub(PostResponseCapability::class),
        );

        $this->expectException(\RuntimeException::class);
        $status->pending();
    }

    public function testAnEmptyQueueIsNeverStalled(): void
    {
        $this->assertFalse($this->queueStatus([], null)->isStalled());
    }

    public function testFailedJobsAloneDoNotCountAsStalled(): void
    {
        $this->assertFalse($this->queueStatus([new QueueStatistics('mail', 0, 9, null)], null)->isStalled());
    }

    public function testAJobScheduledForLaterIsNotStalled(): void
    {
        $status = $this->queueStatus([new QueueStatistics('mail', 1, 0, date('Y-m-d H:i:s', self::NOW + 86_400))], null);

        $this->assertFalse($status->isStalled());
    }

    public function testAnUnusableStallSettingFallsBackToOneHour(): void
    {
        $this->assertSame(3600, $this->queueStatus([], null, stallSeconds: '0')->stallWarningSeconds());
        $this->assertSame(3600, $this->queueStatus([], null, stallSeconds: null)->stallWarningSeconds());
        $this->assertSame(120, $this->queueStatus([], null, stallSeconds: '120')->stallWarningSeconds());
    }

    public function testActiveRunner(): void
    {
        $this->assertTrue($this->queueStatus([], 60)->hasActiveRunner());
        $this->assertFalse($this->queueStatus([], 7200)->hasActiveRunner());
        $this->assertFalse($this->queueStatus([], null)->hasActiveRunner());
    }

    public function testInRequestModeOnAServerThatCannotCloseEarlyIsFlagged(): void
    {
        $this->assertTrue($this->queueStatus([], null, 'in-request', capable: false)->inRequestUnavailable());
        $this->assertFalse($this->queueStatus([], null, 'web-cron', capable: false)->inRequestUnavailable());
        $this->assertFalse($this->queueStatus([], null, 'in-request', capable: true)->inRequestUnavailable());
    }
}
