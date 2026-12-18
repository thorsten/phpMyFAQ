<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Controller\Administration\Api\PluginController;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Routing\Attribute\Route;

#[CoversClass(PluginTransition::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginTransitionTest extends TestCase
{
    use PluginFixtures;
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    public function testEachTransitionCallsItsOperationOfTheLifecycleManager(): void
    {
        $configuration = $this->createTestConfiguration();
        $repository = new PluginRepository($configuration);
        $manager = PluginLifecycleManager::forConfiguration(
            $configuration,
            new PluginIntegrity(),
            $this->pluginRoot,
        );
        // Not written to the plugin directory and not installed: every transition refuses it
        $name = $this->uniquePluginName();

        foreach (PluginTransition::cases() as $transition) {
            $outcome = $transition->apply($manager, $name);

            $this->assertSame(LifecycleStep::Unknown, $outcome->refusal()?->step, $transition->value);
            $this->assertNotSame('', $transition->description());
        }

        $this->assertNull($repository->find($name));
    }

    public function testTheManagerOfAConfigurationWorksOnTheGivenDirectory(): void
    {
        $configuration = $this->createTestConfiguration();
        $manifest = $this->writeStandardPlugin($this->uniquePluginName());
        $manager = PluginLifecycleManager::forConfiguration(
            $configuration,
            new PluginIntegrity(),
            $this->pluginRoot,
        );

        $this->assertNull(PluginTransition::Install->apply($manager, $manifest->name)->refusal());
        $this->assertNull(PluginTransition::Activate->apply($manager, $manifest->name)->refusal());
        $this->assertNull(PluginTransition::Deactivate->apply($manager, $manifest->name, 'Paused.')->refusal());
        $this->assertSame(
            'Paused.',
            new PluginRepository($configuration)->find($manifest->name)?->deactivationReason,
        );
    }

    public function testTheValuesAreTheCommandAndRouteSuffixes(): void
    {
        $this->assertSame(
            ['install', 'activate', 'deactivate', 'update', 'uninstall'],
            array_map(static fn(PluginTransition $transition): string => $transition->value, PluginTransition::cases()),
        );
    }

    #[DataProvider('permissionProvider')]
    public function testEachTransitionNamesTheRightItNeeds(PluginTransition $transition, PermissionType $right): void
    {
        $this->assertSame($right, $transition->permission());
    }

    /**
     * @return iterable<string, array{PluginTransition, PermissionType}>
     */
    public static function permissionProvider(): iterable
    {
        yield 'install' => [PluginTransition::Install, PermissionType::PLUGIN_INSTALL];
        yield 'update' => [PluginTransition::Update, PermissionType::PLUGIN_INSTALL];
        yield 'activate' => [PluginTransition::Activate, PermissionType::PLUGIN_ACTIVATE];
        yield 'deactivate' => [PluginTransition::Deactivate, PermissionType::PLUGIN_ACTIVATE];
        yield 'uninstall' => [PluginTransition::Uninstall, PermissionType::PLUGIN_UNINSTALL];
    }

    /**
     * The three API routes share the URL plugin/{transition} and differ in the transitions they accept:
     * the right a route demands must be the right permission() names for each of them, so that the
     * route and the page that offers the button cannot drift apart.
     */
    #[DataProvider('transitionRouteProvider')]
    public function testEveryTransitionARouteAcceptsNeedsExactlyTheRightOfThatRoute(string $method): void
    {
        $reflection = new ReflectionMethod(PluginController::class, $method);
        $routes = $reflection->getAttributes(Route::class);
        $grants = $reflection->getAttributes(IsGranted::class);
        $this->assertCount(1, $routes);
        $this->assertCount(1, $grants);

        $route = $routes[0]->newInstance();
        $this->assertSame('plugin/{transition}', $route->path);
        $accepted = $route->requirements['transition'] ?? '';
        $this->assertNotSame('', $accepted);

        $transitions = array_filter(
            PluginTransition::cases(),
            static fn(PluginTransition $transition): bool => preg_match('/^(?:' . $accepted . ')$/', $transition->value) === 1,
        );
        $this->assertNotSame([], $transitions);
        foreach ($transitions as $transition) {
            $this->assertSame([$transition->permission()], $grants[0]->newInstance()->rights(), $transition->value);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transitionRouteProvider(): iterable
    {
        yield 'install' => ['install'];
        yield 'activate' => ['activate'];
        yield 'uninstall' => ['uninstall'];
    }

    public function testEveryTransitionIsAcceptedByExactlyOneRoute(): void
    {
        $patterns = [];
        foreach (['install', 'activate', 'uninstall'] as $method) {
            $route = new ReflectionMethod(PluginController::class, $method)->getAttributes(Route::class)[0]->newInstance();
            $patterns[$method] = $route->requirements['transition'] ?? '';
        }

        foreach (PluginTransition::cases() as $transition) {
            $accepting = array_keys(array_filter(
                $patterns,
                static fn(string $pattern): bool => preg_match('/^(?:' . $pattern . ')$/', $transition->value) === 1,
            ));
            $this->assertCount(1, $accepting, $transition->value);
        }
    }
}
