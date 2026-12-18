<?php

namespace phpMyFAQ\Scheduler;

use InvalidArgumentException;
use phpMyFAQ\Configuration;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Plugin\PluginCapability;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginRegistrations;
use phpMyFAQ\Plugin\PluginRegistrationsTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[UsesClass(\phpMyFAQ\Plugin\PluginOutput::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginSubscriberWiring::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginTranslations::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginResourcePaths::class)]
#[CoversClass(TaskRegistry::class)]
#[CoversClass(PluginTask::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginRoutes::class)]
#[UsesClass(PluginRegistrations::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(PluginCapability::class)]
#[UsesClass(\phpMyFAQ\Plugin\VersionConstraint::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginNames::class)]
#[UsesClass(TaskResult::class)]
#[UsesClass(PluginManager::class)]
#[UsesClass(\phpMyFAQ\Plugin\NonThrowingLogger::class)]
#[UsesClass(\phpMyFAQ\Database::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginRepository::class)]
class TaskRegistryTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    private function task(string $name, int $interval = 3600): ScheduledTaskInterface
    {
        return new class($name, $interval) implements ScheduledTaskInterface {
            public function __construct(
                private readonly string $name,
                private readonly int $interval,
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
                return new TaskResult(true);
            }
        };
    }

    private function registry(?PluginManager $pluginManager = null, ?Logger $logger = null): TaskRegistry
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getPluginManager')->willReturn($pluginManager ?? $this->pluginManagerWith());
        $configuration->method('getLogger')->willReturn($logger ?? new Logger('test'));

        return new TaskRegistry($configuration);
    }

    private function pluginWithTasks(string $name, ScheduledTaskInterface ...$tasks): PluginRegistrations
    {
        return new PluginRegistrations(
            manifest: $this->manifest($name, PluginCapability::ScheduledTasks),
            scheduledTasks: array_values($tasks),
        );
    }

    public function testRegisteredTasksAreReturnedByName(): void
    {
        $registry = $this->registry();
        $registry->register($this->task('backup'));
        $registry->register($this->task('session_cleanup'));

        $this->assertSame(['backup', 'session_cleanup'], array_keys($registry->all()));
    }

    public function testDuplicateNamesAreRejected(): void
    {
        $registry = $this->registry();
        $registry->register($this->task('backup'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('backup');

        $registry->register($this->task('backup'));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function invalidTasks(): array
    {
        return [
            'empty name' => ['', 3600],
            'name with spaces' => ['my task', 3600],
            'name too long' => [str_repeat('a', 101), 3600],
            'interval under a minute' => ['fast', 59],
        ];
    }

    #[DataProvider('invalidTasks')]
    public function testInvalidTasksAreRejected(string $name, int $interval): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->registry()->register($this->task($name, $interval));
    }

    public function testScheduledTasksOfActivePluginsFollowTheCoreTasks(): void
    {
        $registry = $this->registry($this->pluginManagerWith(
            $this->pluginWithTasks('DemoPlugin', $this->task('plugin.demo-plugin.sync')),
            $this->pluginWithTasks('OtherPlugin', $this->task('plugin.other-plugin.report')),
        ));
        $registry->register($this->task('backup'));

        $this->assertSame(
            ['backup', 'plugin.demo-plugin.sync', 'plugin.other-plugin.report'],
            array_keys($registry->all()),
        );
    }

    public function testAnInvalidPluginTaskIsSkippedLoggedAndTheOthersStay(): void
    {
        $handler = new TestHandler();
        $registry = $this->registry(
            $this->pluginManagerWith($this->pluginWithTasks(
                'DemoPlugin',
                $this->task('plugin.demo-plugin.fast', 10),
                $this->task('plugin.demo-plugin.sync'),
            )),
            new Logger('test', [$handler]),
        );
        $core = $this->task('backup');
        $registry->register($core);

        $tasks = $registry->all();

        $this->assertSame(['backup', 'plugin.demo-plugin.sync'], array_keys($tasks));
        $this->assertSame($core, $tasks['backup']);
        $this->assertTrue($handler->hasErrorThatContains('plugin.demo-plugin.fast'));
        $this->assertTrue($handler->hasErrorThatContains('DemoPlugin'));
    }

    public function testAPluginTaskCannotTakeTheNameOfACoreTask(): void
    {
        $handler = new TestHandler();
        // Built without the registrar, which would refuse the name; the registry must hold on its own.
        $registry = $this->registry(
            $this->pluginManagerWith($this->pluginWithTasks('DemoPlugin', $this->task('backup'))),
            new Logger('test', [$handler]),
        );
        $core = $this->task('backup');
        $registry->register($core);

        $this->assertSame(['backup' => $core], $registry->all());
        $this->assertTrue($handler->hasErrorThatContains('backup'));
    }

    public function testAPluginTaskCannotTakeTheNamespaceOfAnotherPlugin(): void
    {
        $handler = new TestHandler();
        $registry = $this->registry(
            $this->pluginManagerWith(
                $this->pluginWithTasks('DemoPlugin', $this->task('plugin.other-plugin.sync')),
                $this->pluginWithTasks('OtherPlugin', $this->task('plugin.other-plugin.sync')),
            ),
            new Logger('test', [$handler]),
        );

        $this->assertSame(['plugin.other-plugin.sync'], array_keys($registry->all()));
        $this->assertTrue($handler->hasErrorThatContains('DemoPlugin'));
    }

    public function testAllCanBeCalledTwiceWithTheSameResult(): void
    {
        $registry = $this->registry($this->pluginManagerWith(
            $this->pluginWithTasks('DemoPlugin', $this->task('plugin.demo-plugin.sync')),
        ));
        $registry->register($this->task('backup'));

        $this->assertSame(array_keys($registry->all()), array_keys($registry->all()));
    }

    public function testATaskWhoseMethodsThrowIsSkippedAndTheCoreTasksStay(): void
    {
        $broken = new class implements ScheduledTaskInterface {
            public function getName(): string
            {
                throw new \Error('name exploded');
            }

            public function getIntervalSeconds(): int
            {
                return 3600;
            }

            public function run(): TaskResult
            {
                return new TaskResult(true);
            }
        };
        $brokenInterval = new class implements ScheduledTaskInterface {
            public function getName(): string
            {
                return 'plugin.demo-plugin.interval';
            }

            public function getIntervalSeconds(): int
            {
                throw new \RuntimeException('interval exploded');
            }

            public function run(): TaskResult
            {
                return new TaskResult(true);
            }
        };

        $handler = new TestHandler();
        $registry = $this->registry(
            $this->pluginManagerWith($this->pluginWithTasks(
                'DemoPlugin',
                $broken,
                $brokenInterval,
                $this->task('plugin.demo-plugin.sync'),
            )),
            new Logger('test', [$handler]),
        );
        $registry->register($this->task('backup'));

        $this->assertSame(['backup', 'plugin.demo-plugin.sync'], array_keys($registry->all()));
        $this->assertTrue($handler->hasErrorThatContains('name exploded'));
        $this->assertTrue($handler->hasErrorThatContains('interval exploded'));
    }

    public function testAPluginTaskThatRenamesItselfLaterKeepsTheValidatedName(): void
    {
        $task = new class implements ScheduledTaskInterface {
            public int $calls = 0;

            public function getName(): string
            {
                return ++$this->calls === 1 ? 'plugin.demo-plugin.sync' : 'backup';
            }

            public function getIntervalSeconds(): int
            {
                return 3600;
            }

            public function run(): TaskResult
            {
                return new TaskResult(true);
            }
        };

        $registry = $this->registry($this->pluginManagerWith($this->pluginWithTasks('DemoPlugin', $task)));
        $tasks = $registry->all();

        $this->assertSame(['plugin.demo-plugin.sync'], array_keys($tasks));
        $this->assertSame('plugin.demo-plugin.sync', $tasks['plugin.demo-plugin.sync']->getName());
    }

    public function testAThrowingPluginTaskBecomesAFailedResultAndItsOutputIsDiscarded(): void
    {
        $task = new class implements ScheduledTaskInterface {
            public function getName(): string
            {
                return 'plugin.demo-plugin.sync';
            }

            public function getIntervalSeconds(): int
            {
                return 3600;
            }

            public function run(): TaskResult
            {
                echo 'PLUGIN NOISE';
                throw new \Error('run exploded');
            }
        };

        $tasks = $this->registry($this->pluginManagerWith($this->pluginWithTasks('DemoPlugin', $task)))->all();

        ob_start();
        $result = $tasks['plugin.demo-plugin.sync']->run();
        $output = (string) ob_get_clean();

        $this->assertFalse($result->success);
        $this->assertSame('run exploded', $result->details['error']);
        $this->assertSame('', $output);
    }

    public function testAPluginTaskReturnsItsOwnResult(): void
    {
        $tasks = $this->registry($this->pluginManagerWith(
            $this->pluginWithTasks('DemoPlugin', $this->task('plugin.demo-plugin.sync')),
        ))->all();

        $this->assertTrue($tasks['plugin.demo-plugin.sync']->run()->success);
        $this->assertSame(3600, $tasks['plugin.demo-plugin.sync']->getIntervalSeconds());
    }

    public function testAnUnreadablePluginRegistryLeavesTheCoreTasks(): void
    {
        $pluginManager = $this->createStub(PluginManager::class);
        $pluginManager->method('isLoading')->willReturn(false);
        $pluginManager->method('registrations')->willThrowException(new \RuntimeException('registry exploded'));

        $handler = new TestHandler();
        $registry = $this->registry($pluginManager, new Logger('test', [$handler]));
        $core = $this->task('backup');
        $registry->register($core);

        $this->assertSame(['backup' => $core], $registry->all());
        $this->assertTrue($handler->hasErrorThatContains('registry exploded'));
    }

    public function testNoPluginIsLoadedWhilePluginsAreLoading(): void
    {
        $pluginManager = $this->createMock(PluginManager::class);
        $pluginManager->method('isLoading')->willReturn(true);
        $pluginManager->expects($this->never())->method('registrations');

        $registry = $this->registry($pluginManager);
        $core = $this->task('backup');
        $registry->register($core);

        $this->assertSame(['backup' => $core], $registry->all());
    }

    public function testAThrowingPluginManagerNeverBreaksAll(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getPluginManager')->willThrowException(new \RuntimeException('manager exploded'));
        $configuration->method('getLogger')->willReturn(new Logger('test'));

        $registry = new TaskRegistry($configuration);
        $core = $this->task('backup');
        $registry->register($core);

        $this->assertSame(['backup' => $core], $registry->all());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function unusableIntervals(): array
    {
        return ['zero' => [0], 'negative' => [-3600], 'under a minute' => [59]];
    }

    #[DataProvider('unusableIntervals')]
    public function testAPluginTaskWithAnUnusableIntervalIsRefusedAndLogged(int $interval): void
    {
        $handler = new TestHandler();
        $registry = $this->registry(
            $this->pluginManagerWith($this->pluginWithTasks(
                'DemoPlugin',
                $this->task('plugin.demo-plugin.sync', $interval),
            )),
            new Logger('test', [$handler]),
        );

        $this->assertSame([], array_keys($registry->all()));
        $this->assertTrue($handler->hasErrorThatContains('plugin.demo-plugin.sync'));
        $this->assertTrue($handler->hasErrorThatContains('DemoPlugin'));
    }
}
