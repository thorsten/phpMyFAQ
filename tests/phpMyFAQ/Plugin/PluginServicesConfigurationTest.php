<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(PluginServices::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginServicesConfigurationTest extends TestCase
{
    use PluginRegistrationsTestTrait;
    use TestDatabaseTrait;

    public function testFromConfigurationWaitsForTheLoadingToEndAndThenFindsTheServices(): void
    {
        $configuration = $this->createTestConfiguration();
        $manager = $configuration->getPluginManager();
        new ReflectionProperty(PluginManager::class, 'loaded')->setValue($manager, true);
        new ReflectionProperty(PluginManager::class, 'registrations')->setValue($manager, [
            'DemoPlugin' => new PluginRegistrations(
                manifest: $this->manifest('DemoPlugin', PluginCapability::Services),
                services: ['plugin.demo-plugin.calculator' => static fn(): object => new stdClass()],
            ),
        ]);
        $loading = new ReflectionProperty(PluginManager::class, 'loading');

        $services = PluginServices::fromConfiguration($configuration, new ContainerBuilder());

        $loading->setValue($manager, true);
        self::assertFalse($services->has('plugin.demo-plugin.calculator'));
        self::assertNull($services->forClass(stdClass::class));

        $loading->setValue($manager, false);
        self::assertTrue($services->has('plugin.demo-plugin.calculator'));
        self::assertInstanceOf(stdClass::class, $services->get('plugin.demo-plugin.calculator'));
    }

    public function testFromConfigurationWithoutActivePluginsHasNoPluginServices(): void
    {
        $configuration = $this->createTestConfiguration();

        $services = PluginServices::fromConfiguration($configuration, new ContainerBuilder());

        self::assertFalse($services->has('plugin.demo-plugin.calculator'));
        self::assertNull($services->forClass(stdClass::class));
    }
}
