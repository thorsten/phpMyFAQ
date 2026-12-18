<?php

namespace phpMyFAQ\Scheduler;

use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\PluginManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[UsesClass(\phpMyFAQ\Plugin\PluginOutput::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginSubscriberWiring::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginTranslations::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginResourcePaths::class)]
#[AllowMockObjectsWithoutExpectations]
#[CoversClass(TaskScheduler::class)]
#[UsesClass(TaskRegistry::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginRoutes::class)]
#[UsesClass(TaskResult::class)]
#[UsesClass(PluginManager::class)]
#[UsesClass(\phpMyFAQ\Plugin\NonThrowingLogger::class)]
#[UsesClass(\phpMyFAQ\Database::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginRepository::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginEvent::class)]
class TaskSchedulerTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    private function task(string $name, int $interval, ?\Throwable $throws = null, bool $success = true): ScheduledTaskInterface
    {
        $ran = &$this->ran;

        return new class($name, $interval, $throws, $success, $ran) implements ScheduledTaskInterface {
            /**
             * @param list<string> $ran
             */
            public function __construct(
                private readonly string $name,
                private readonly int $interval,
                private readonly ?\Throwable $throws,
                private readonly bool $success,
                private array &$ran,
            ) {
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getIntervalSeconds(): int
            {
                return $this->interval;
            }

            public function run(): TaskResult
            {
                $this->ran[] = $this->name;
                if ($this->throws !== null) {
                    throw $this->throws;
                }

                return new TaskResult($this->success);
            }
        };
    }

    /**
     * @param array<string, int|null> $lastRuns
     * @param list<ScheduledTaskInterface> $tasks
     * @return array{TaskScheduler, TaskRunRepository&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function scheduler(array $tasks, array $lastRuns, int $now = 100_000): array
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getPluginManager')->willReturn(
            new PluginManager($this->createStub(Configuration::class), sys_get_temp_dir(), '4.3.0', new EventDispatcher()),
        );
        $configuration->method('getLogger')->willReturn(new \Monolog\Logger('test'));

        $registry = new TaskRegistry($configuration);
        foreach ($tasks as $task) {
            $registry->register($task);
        }

        $runs = $this->createMock(TaskRunRepository::class);
        $runs->method('lastRunAt')->willReturnCallback(static fn(string $name): ?int => $lastRuns[$name] ?? null);

        return [new TaskScheduler($registry, $runs, $configuration, static fn(): int => $now), $runs];
    }

    public function testRunDueRunsOnlyTasksWhoseIntervalHasElapsed(): void
    {
        [$scheduler] = $this->scheduler(
            [$this->task('never_ran', 3600), $this->task('due', 3600), $this->task('fresh', 3600)],
            ['due' => 100_000 - 3600, 'fresh' => 100_000 - 3000],
        );

        $results = $scheduler->runDue();

        $this->assertSame(['never_ran', 'due'], $this->ran);
        $this->assertSame(['never_ran', 'due'], array_keys($results));
    }

    /**
     * @return array<string, array{int, int, bool}>
     */
    public static function toleranceCases(): array
    {
        return [
            'daily, one second early' => [86_400, 86_399, true],
            'daily, five minutes early' => [86_400, 86_100, true],
            'daily, far too early' => [86_400, 80_000, false],
            'hourly, one second early' => [3600, 3599, true],
            'hourly, tolerance edge' => [3600, 3300, true],
            'hourly, far too early' => [3600, 3000, false],
            'one minute, six seconds early' => [60, 54, true],
            'one minute, seven seconds early' => [60, 53, false],
        ];
    }

    #[DataProvider('toleranceCases')]
    public function testATaskIsDueSlightlyBeforeItsIntervalSoAStartJitterDoesNotSkipARun(
        int $interval,
        int $elapsed,
        bool $due,
    ): void {
        [$scheduler] = $this->scheduler([$this->task('task', $interval)], ['task' => 100_000 - $elapsed]);

        $scheduler->runDue();

        $this->assertSame($due ? ['task'] : [], $this->ran);
    }

    public function testEachRunIsRecordedWithItsStatus(): void
    {
        [$scheduler, $runs] = $this->scheduler(
            [$this->task('good', 3600), $this->task('bad', 3600, success: false)],
            [],
        );
        $recorded = [];
        $runs->method('record')->willReturnCallback(static function (string $name, int $at, string $status) use (
            &$recorded,
        ): void {
            $recorded[] = [$name, $at, $status];
        });

        $scheduler->runDue();

        $this->assertSame(
            [
                ['good', 100_000, 'running'],
                ['good', 100_000, 'ok'],
                ['bad', 100_000, 'running'],
                ['bad', 100_000, 'failed'],
            ],
            $recorded,
        );
    }

    public function testAThrowingTaskIsRecordedAsFailedAndTheRestStillRun(): void
    {
        [$scheduler] = $this->scheduler(
            [$this->task('explodes', 3600, new RuntimeException('boom')), $this->task('after', 3600)],
            [],
        );

        $results = $scheduler->runDue();

        $this->assertSame(['explodes', 'after'], $this->ran);
        $this->assertSame('failed', $results['explodes']->status());
        $this->assertSame('boom', $results['explodes']->details['error']);
        $this->assertSame('ok', $results['after']->status());
    }

    public function testATaskIsMarkedRunningBeforeItRunsAndRecordedWithItsStatusAfter(): void
    {
        [$scheduler, $runs] = $this->scheduler([$this->task('job', 3600)], []);
        $events = [];
        $runs->method('record')->willReturnCallback(function (string $name, int $at, string $status) use (
            &$events,
        ): void {
            $events[] = ['record', $status, count($this->ran)];
        });

        $scheduler->runDue();

        // count($this->ran) is 0 while the running mark is written, 1 once the task has run
        $this->assertSame([['record', 'running', 0], ['record', 'ok', 1]], $events);
    }

    public function testATaskThatNeverReachesTheFinalRecordStaysMarkedRunning(): void
    {
        [$scheduler, $runs] = $this->scheduler([$this->task('killed', 3600), $this->task('after', 3600)], []);
        $recorded = [];
        $calls = 0;
        $runs->method('record')->willReturnCallback(static function (string $name, int $at, string $status) use (
            &$recorded,
            &$calls,
        ): void {
            ++$calls;
            if ($calls === 2) {
                throw new RuntimeException('final record lost');
            }

            $recorded[] = [$name, $status];
        });

        $scheduler->runDue();

        $this->assertSame(['killed', 'after'], $this->ran);
        $this->assertSame([['killed', 'running'], ['after', 'running'], ['after', 'ok']], $recorded);
    }

    public function testAFailingRunningMarkDoesNotStopTheTask(): void
    {
        [$scheduler, $runs] = $this->scheduler([$this->task('job', 3600)], []);
        $calls = 0;
        $runs->method('record')->willReturnCallback(static function () use (&$calls): void {
            if (++$calls === 1) {
                throw new RuntimeException('database down');
            }
        });

        $results = $scheduler->runDue();

        $this->assertSame(['job'], $this->ran);
        $this->assertSame('ok', $results['job']->status());
    }

    public function testRunAllIgnoresTheSchedule(): void
    {
        [$scheduler] = $this->scheduler([$this->task('fresh', 3600)], ['fresh' => 100_000 - 10]);

        $scheduler->runAll();

        $this->assertSame(['fresh'], $this->ran);
    }

    public function testAClockThatWentBackwardsDoesNotBlockATaskForEver(): void
    {
        // last run lies in the future (server clock was corrected): treat the task as due
        [$scheduler] = $this->scheduler([$this->task('skewed', 3600)], ['skewed' => 100_000 + 86_400]);

        $scheduler->runDue();

        $this->assertSame(['skewed'], $this->ran);
    }
}
