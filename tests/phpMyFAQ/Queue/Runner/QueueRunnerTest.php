<?php

namespace phpMyFAQ\Queue\Runner;

use phpMyFAQ\Queue\RunBudget;
use phpMyFAQ\Queue\Worker;
use phpMyFAQ\Scheduler\TaskResult;
use phpMyFAQ\Scheduler\TaskScheduler;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(QueueRunner::class)]
#[CoversClass(RunResult::class)]
#[UsesClass(RunBudget::class)]
#[UsesClass(TaskResult::class)]
class QueueRunnerTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    private function lock(bool $free): RunLock
    {
        $calls = &$this->calls;

        return new class($free, $calls) implements RunLock {
            /**
             * @param list<string> $calls
             */
            public function __construct(
                private readonly bool $free,
                private array &$calls,
            ) {
            }

            public function acquire(): bool
            {
                $this->calls[] = 'acquire';

                return $this->free;
            }

            public function release(): void
            {
                $this->calls[] = 'release';
            }
        };
    }

    private function runner(bool $lockFree = true, ?\Throwable $workerThrows = null): QueueRunner
    {
        $worker = $this->createStub(Worker::class);
        $worker->method('run')->willReturnCallback(function () use ($workerThrows): int {
            $this->calls[] = 'worker';
            if ($workerThrows !== null) {
                throw $workerThrows;
            }

            return 4;
        });

        $scheduler = $this->createStub(TaskScheduler::class);
        $scheduler->method('runDue')->willReturnCallback(function (): array {
            $this->calls[] = 'scheduler';

            return ['backup' => new TaskResult(true)];
        });

        $state = $this->createStub(RunState::class);
        $state->method('record')->willReturnCallback(function (RunnerType $type): void {
            $this->calls[] = 'record:' . $type->value;
        });

        return new QueueRunner($worker, $scheduler, $this->lock($lockFree), $state);
    }

    public function testWebCronLocksRunsTasksThenJobsAndRecords(): void
    {
        $result = $this->runner()->run(RunnerType::WebCron, new RunBudget(maxJobs: 50));

        $this->assertSame(['acquire', 'scheduler', 'worker', 'record:web-cron', 'release'], $this->calls);
        $this->assertSame('ok', $result->status);
        $this->assertSame(4, $result->jobs);
        $this->assertSame(1, $result->tasks);
    }

    public function testAHeldLockSkipsTheRun(): void
    {
        $result = $this->runner(lockFree: false)->run(RunnerType::InRequest, new RunBudget(maxJobs: 5));

        $this->assertSame(['acquire'], $this->calls);
        $this->assertSame('locked', $result->status);
        $this->assertSame(0, $result->jobs);
    }

    public function testTheCliWorkerNeitherLocksNorRunsTheScheduler(): void
    {
        $result = $this->runner()->run(RunnerType::Worker, RunBudget::unlimited());

        $this->assertSame(['worker', 'record:worker'], $this->calls);
        $this->assertSame(0, $result->tasks);
    }

    public function testTheLockIsReleasedWhenTheWorkerThrows(): void
    {
        try {
            $this->runner(workerThrows: new RuntimeException('database gone'))
                ->run(RunnerType::WebCron, new RunBudget(maxJobs: 50));
            $this->fail('The exception must reach the caller.');
        } catch (RuntimeException $exception) {
            $this->assertSame('database gone', $exception->getMessage());
        }

        $this->assertSame(['acquire', 'scheduler', 'worker', 'release'], $this->calls);
    }
}
