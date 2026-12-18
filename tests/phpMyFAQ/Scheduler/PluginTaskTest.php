<?php

declare(strict_types=1);

namespace phpMyFAQ\Scheduler;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Plugin\PluginOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginTask::class)]
#[UsesClass(PluginOutput::class)]
#[UsesClass(TaskResult::class)]
final class PluginTaskTest extends TestCase
{
    private function task(\Closure $run, int $interval = 3600): ScheduledTaskInterface
    {
        return new class($run, $interval) implements ScheduledTaskInterface {
            public function __construct(
                private readonly \Closure $run,
                private readonly int $interval,
            ) {
            }

            public function getName(): string
            {
                return 'plugin.demo-plugin.sync';
            }

            public function getIntervalSeconds(): int
            {
                return $this->interval;
            }

            public function run(): TaskResult
            {
                return ($this->run)();
            }
        };
    }

    public function testTheOutputBufferLevelIsTheSameAfterARunThatThrows(): void
    {
        $handler = new TestHandler();
        $task = PluginTask::of(
            $this->task(static function (): TaskResult {
                ob_start();
                ob_start();
                echo 'noise';
                throw new \RuntimeException('run exploded');
            }),
            'DemoPlugin',
            new Logger('test', [$handler]),
        );

        $level = ob_get_level();
        $result = $task->run();

        $this->assertSame($level, ob_get_level());
        $this->assertFalse($result->success);
        $this->assertTrue($handler->hasErrorThatContains('DemoPlugin'));
    }

    public function testNameAndIntervalAreReadOnce(): void
    {
        $task = PluginTask::of($this->task(static fn(): TaskResult => new TaskResult(true), 120), 'DemoPlugin', new Logger(
            'test',
        ));

        $this->assertSame('plugin.demo-plugin.sync', $task->getName());
        $this->assertSame(120, $task->getIntervalSeconds());
    }
}
