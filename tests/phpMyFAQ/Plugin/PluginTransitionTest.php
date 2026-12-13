<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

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
            new ManifestPresenceCheck(),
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
            new ManifestPresenceCheck(),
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
}
