<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Closure;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

#[CoversClass(PluginRegistrar::class)]
#[CoversClass(PluginRegistrations::class)]
#[CoversClass(AdminNavigationEntry::class)]
#[CoversClass(RouteContext::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginRegistrarExtensionPointsTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    /**
     * One valid call per capability. The second element counts what the call recorded.
     *
     * @return array<string, array{Closure(PluginRegistrar): void, Closure(PluginRegistrations): int}>
     */
    private function validCalls(): array
    {
        $permission = new PluginPermission('demo-plugin', 'manage', 'Manage the demo plugin');

        return [
            PluginCapability::Subscribers->value => [
                fn(PluginRegistrar $registrar) => $registrar->addSubscriber($this->subscriber()),
                static fn(PluginRegistrations $recorded): int => count($recorded->subscribers),
            ],
            PluginCapability::Routes->value => [
                static fn(PluginRegistrar $registrar) => $registrar->addControllers('Controller', RouteContext::Admin),
                static fn(PluginRegistrations $recorded): int => count($recorded->controllerDirectories['admin'] ?? []),
            ],
            PluginCapability::Services->value => [
                static fn(PluginRegistrar $registrar) => $registrar->addService(
                    'calculator',
                    static fn(): object => new \stdClass(),
                ),
                static fn(PluginRegistrations $recorded): int => count($recorded->services),
            ],
            PluginCapability::Migrations->value => [
                fn(PluginRegistrar $registrar) => $registrar->addMigration(
                    $this->createStub(MigrationInterface::class),
                ),
                static fn(PluginRegistrations $recorded): int => count($recorded->migrations),
            ],
            PluginCapability::Templates->value => [
                static fn(PluginRegistrar $registrar) => $registrar->addTemplatePath('templates'),
                static fn(PluginRegistrations $recorded): int => count($recorded->templatePaths),
            ],
            PluginCapability::Assets->value => [
                static function (PluginRegistrar $registrar): void {
                    $registrar->addStylesheet('assets/demo.css');
                    $registrar->addScript('assets/demo.js');
                },
                static fn(PluginRegistrations $recorded): int => min(
                    count($recorded->stylesheets),
                    count($recorded->scripts),
                ),
            ],
            PluginCapability::Translations->value => [
                static fn(PluginRegistrar $registrar) => $registrar->addTranslations('translations'),
                static fn(PluginRegistrations $recorded): int => count($recorded->translationDirectories),
            ],
            PluginCapability::Settings->value => [
                static fn(PluginRegistrar $registrar) => $registrar->addSetting(
                    new PluginSetting('wordsPerMinute', '200', 'plugin.demo-plugin.wordsPerMinute'),
                ),
                static fn(PluginRegistrations $recorded): int => count($recorded->settings),
            ],
            PluginCapability::Permissions->value => [
                static fn(PluginRegistrar $registrar) => $registrar->addPermission($permission),
                static fn(PluginRegistrations $recorded): int => count($recorded->permissions),
            ],
            PluginCapability::AdminNavigation->value => [
                static fn(PluginRegistrar $registrar) => $registrar->addAdminNavigation(
                    new AdminNavigationEntry('plugin.demo-plugin.menu', 'plugin.demo-plugin.settings', $permission),
                ),
                static fn(PluginRegistrations $recorded): int => count($recorded->adminNavigation),
            ],
            PluginCapability::Commands->value => [
                static fn(PluginRegistrar $registrar) => $registrar->addCommand(new Command('demo-plugin:sync')),
                static fn(PluginRegistrations $recorded): int => count($recorded->commands),
            ],
            PluginCapability::ScheduledTasks->value => [
                fn(PluginRegistrar $registrar) => $registrar->addScheduledTask($this->task('plugin.demo-plugin.sync')),
                static fn(PluginRegistrations $recorded): int => count($recorded->scheduledTasks),
            ],
        ];
    }

    private function registrar(PluginCapability ...$capabilities): PluginRegistrar
    {
        $manifest = $this->manifest('DemoPlugin', ...$capabilities);
        foreach (['Controller', 'templates', 'translations', 'assets'] as $directory) {
            mkdir($manifest->directory . '/' . $directory);
        }

        file_put_contents($manifest->directory . '/assets/demo.css', 'body{}');
        file_put_contents($manifest->directory . '/assets/demo.js', '1;');

        return new PluginRegistrar($manifest, $this->createStub(PluginContext::class));
    }

    private function subscriber(): EventSubscriberInterface
    {
        return new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return ['faq.created' => 'onFaqCreated'];
            }

            public function onFaqCreated(): void
            {
            }
        };
    }

    private function task(string $name): ScheduledTaskInterface
    {
        return new class($name) implements ScheduledTaskInterface {
            public function __construct(
                private readonly string $name,
            ) {
            }

            public function getName(): string
            {
                return $this->name;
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
    }

    public function testEveryCapabilityHasACall(): void
    {
        self::assertSame(
            array_map(static fn(PluginCapability $capability): string => $capability->value, PluginCapability::cases()),
            array_keys($this->validCalls()),
        );
    }

    public function testEveryMethodRefusesAnUndeclaredCapability(): void
    {
        foreach ($this->validCalls() as $capability => [$call]) {
            $others = array_values(array_filter(
                PluginCapability::cases(),
                static fn(PluginCapability $case): bool => $case->value !== $capability,
            ));

            try {
                $call($this->registrar(...$others));
                self::fail(sprintf('The call for "%s" was accepted without the capability.', $capability));
            } catch (UndeclaredCapability $exception) {
                self::assertStringContainsString($capability, $exception->getMessage());
                self::assertStringContainsString('DemoPlugin', $exception->getMessage());
            }
        }
    }

    public function testEveryMethodRecordsWithTheDeclaredCapability(): void
    {
        foreach ($this->validCalls() as $capability => [$call, $recordedCount]) {
            $registrar = $this->registrar(PluginCapability::from($capability));
            $call($registrar);

            self::assertSame(1, $recordedCount($registrar->registrations()), $capability);
        }
    }

    public function testNothingIsRecordedByARefusedCall(): void
    {
        $registrar = $this->registrar();

        foreach ($this->validCalls() as [$call]) {
            try {
                $call($registrar);
            } catch (UndeclaredCapability) {
            }
        }

        $recorded = $registrar->registrations();
        self::assertSame('DemoPlugin', $recorded->manifest->name);
        self::assertSame([], $recorded->subscribers);
        self::assertSame([], $recorded->controllerDirectories);
        self::assertSame([], $recorded->services);
        self::assertSame([], $recorded->stylesheets);
        self::assertSame([], $recorded->commands);
        self::assertSame([], $recorded->scheduledTasks);
    }

    public function testServiceIdsAreStoredWithThePluginPrefix(): void
    {
        $registrar = $this->registrar(PluginCapability::Services);
        $registrar->addService('calculator', static fn(): object => new \stdClass());

        self::assertSame(['plugin.demo-plugin.calculator'], array_keys($registrar->registrations()->services));
    }

    public function testAServiceIdCannotBeRegisteredTwice(): void
    {
        $registrar = $this->registrar(PluginCapability::Services);
        $registrar->addService('calculator', static fn(): object => new \stdClass());

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('plugin.demo-plugin.calculator');
        $registrar->addService('calculator', static fn(): object => new \stdClass());
    }

    public function testAssetsAreRecordedRelativeToThePluginDirectory(): void
    {
        $registrar = $this->registrar(PluginCapability::Assets);
        $registrar->addStylesheet('./assets/demo.css');
        $registrar->addScript('assets/demo.js');

        self::assertSame(['assets/demo.css'], $registrar->registrations()->stylesheets);
        self::assertSame(['assets/demo.js'], $registrar->registrations()->scripts);
    }

    public function testThePluginManagerHelperReportsTheGivenRegistrations(): void
    {
        $registrations = new PluginRegistrations($this->manifest('DemoPlugin'));
        $pluginManager = $this->pluginManagerWith($registrations);

        self::assertSame(['DemoPlugin' => $registrations], $pluginManager->registrations());
    }

    public function testAPathOutsideThePluginDirectoryIsRefused(): void
    {
        $registrar = $this->registrar(PluginCapability::Templates);

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('inside the plugin directory');
        $registrar->addTemplatePath('../');
    }

    public function testAMissingAssetIsRefused(): void
    {
        $registrar = $this->registrar(PluginCapability::Assets);

        $this->expectException(PluginException::class);
        $registrar->addScript('assets/missing.js');
    }

    public function testACommandOutsideThePluginNamespaceIsRefused(): void
    {
        $registrar = $this->registrar(PluginCapability::Commands);

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('demo-plugin:');
        $registrar->addCommand(new Command('phpmyfaq:update'));
    }

    public function testAScheduledTaskOutsideThePluginNamespaceIsRefused(): void
    {
        $registrar = $this->registrar(PluginCapability::ScheduledTasks);

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('plugin.demo-plugin.');
        $registrar->addScheduledTask($this->task('backup'));
    }

    public function testANavigationEntryToACoreRouteIsRefused(): void
    {
        $registrar = $this->registrar(PluginCapability::AdminNavigation);

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('plugin.demo-plugin.');
        $registrar->addAdminNavigation(new AdminNavigationEntry(
            'plugin.demo-plugin.menu',
            'admin.configuration.plugins',
            new PluginPermission('demo-plugin', 'manage'),
        ));
    }

    public function testANavigationEntryGuardedByTheRightOfAnotherPluginIsRefused(): void
    {
        $registrar = $this->registrar(PluginCapability::AdminNavigation);

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('plugin.other-plugin.manage');
        $registrar->addAdminNavigation(new AdminNavigationEntry(
            'plugin.demo-plugin.menu',
            'plugin.demo-plugin.settings',
            new PluginPermission('other-plugin', 'manage'),
        ));
    }

    public function testAPluginNamedLikeTheCoreCommandNamespaceCannotBeBuilt(): void
    {
        $this->expectException(InvalidManifest::class);
        $this->manifest('Phpmyfaq', PluginCapability::Commands);
    }
}
