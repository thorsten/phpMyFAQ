<?php

namespace phpMyFAQ\Scheduler;

use InvalidArgumentException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\PluginManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[UsesClass(\phpMyFAQ\Plugin\PluginOutput::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginSubscriberWiring::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginTranslations::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginResourcePaths::class)]
#[CoversClass(TaskRegistry::class)]
#[CoversClass(RegisterTasksEvent::class)]
#[UsesClass(TaskResult::class)]
#[UsesClass(PluginManager::class)]
#[UsesClass(\phpMyFAQ\Plugin\NonThrowingLogger::class)]
#[UsesClass(\phpMyFAQ\Database::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginRepository::class)]
#[UsesClass(PluginEvent::class)]
class TaskRegistryTest extends TestCase
{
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

    /**
     * A manager without plugins: the stubbed configuration answers no active plugin.
     */
    private function pluginManager(): PluginManager
    {
        return new PluginManager(
            $this->createStub(Configuration::class),
            sys_get_temp_dir(),
            '4.3.0',
            new EventDispatcher(),
        );
    }

    private function registry(?PluginManager $pluginManager = null): TaskRegistry
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getPluginManager')->willReturn($pluginManager ?? $this->pluginManager());

        return new TaskRegistry($configuration);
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

    public function testPluginsAddTasksThroughTheRegisterEvent(): void
    {
        $pluginTask = $this->task('plugin.sync');
        $pluginManager = $this->pluginManager();
        $dispatcher = new \ReflectionProperty(PluginManager::class, 'eventDispatcher')->getValue($pluginManager);
        $dispatcher->addListener('scheduler.register_tasks', static function (PluginEvent $event) use (
            $pluginTask,
        ): void {
            $event->getData()->add($pluginTask);
        });

        $registry = $this->registry($pluginManager);
        $registry->register($this->task('backup'));

        $this->assertSame(['backup', 'plugin.sync'], array_keys($registry->all()));
    }

    public function testAnInvalidPluginTaskIsSkippedAndCoreTasksStay(): void
    {
        $pluginManager = $this->pluginManager();
        $dispatcher = new \ReflectionProperty(PluginManager::class, 'eventDispatcher')->getValue($pluginManager);
        $broken = $this->task('backup');
        $dispatcher->addListener('scheduler.register_tasks', static function (PluginEvent $event) use ($broken): void {
            $event->getData()->add($broken);
        });

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getPluginManager')->willReturn($pluginManager);
        $configuration->method('getLogger')->willReturn(new \Monolog\Logger('test'));

        $registry = new TaskRegistry($configuration);
        $core = $this->task('backup');
        $registry->register($core);

        $this->assertSame(['backup' => $core], $registry->all());
    }

    public function testAThrowingPluginListenerDoesNotAbortTheRun(): void
    {
        $pluginManager = $this->pluginManager();
        $dispatcher = new \ReflectionProperty(PluginManager::class, 'eventDispatcher')->getValue($pluginManager);
        $dispatcher->addListener('scheduler.register_tasks', static function (): void {
            throw new \RuntimeException('plugin exploded');
        });

        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getPluginManager')->willReturn($pluginManager);
        $configuration->method('getLogger')->willReturn(new \Monolog\Logger('test'));

        $registry = new TaskRegistry($configuration);
        $core = $this->task('backup');
        $registry->register($core);

        $this->assertSame(['backup' => $core], $registry->all());
    }
}
