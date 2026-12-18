<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

#[CoversNothing]
final class PluginLifecycleServicesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testTheAdministrationLifecycleIsTheAdminLoggedDecorator(): void
    {
        $container = new ContainerBuilder();
        new PhpFileLoader($container, new FileLocator(self::ROOT . '/phpmyfaq/src'))->load('services.php');

        self::assertSame(
            AdminLoggedPluginLifecycle::class,
            $container->getDefinition('phpmyfaq.plugin.lifecycle-actions')->getClass(),
        );
        self::assertSame(
            PluginLifecycleManager::class,
            $container->getDefinition('phpmyfaq.plugin.lifecycle-manager')->getClass(),
        );
    }

    /**
     * A shell has no acting user, so the console must never receive the admin-logging decorator.
     */
    public function testTheConsoleUsesTheUndecoratedLifecycleManager(): void
    {
        $console = (string) file_get_contents(self::ROOT . '/bin/console');

        self::assertStringContainsString("'phpmyfaq.plugin.lifecycle-manager'", $console);
        self::assertStringNotContainsString('phpmyfaq.plugin.lifecycle-actions', $console);
    }
}
