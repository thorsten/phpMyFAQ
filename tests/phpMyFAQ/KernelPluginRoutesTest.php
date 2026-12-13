<?php

declare(strict_types=1);

namespace phpMyFAQ;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use phpMyFAQ\Container\ContainerRegistry;
use phpMyFAQ\Plugin\AdminNavigationEntry;
use phpMyFAQ\Plugin\PluginAdminNavigation;
use phpMyFAQ\Plugin\PluginLoader;
use phpMyFAQ\Plugin\PluginManager;
use phpMyFAQ\Plugin\PluginManifest;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Plugin\PluginRegistrations;
use phpMyFAQ\Plugin\PluginRepository;
use phpMyFAQ\Plugin\PluginState;
use phpMyFAQ\Routing\RouteCollectionBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\RouteCollection;

/**
 * A booted Kernel with the routes of the active plugins: the plugin manager of the configuration
 * the container hands out loads the fixture plugin RoutedPlugin from a private database copy.
 */
#[CoversClass(Kernel::class)]
#[UsesNamespace('phpMyFAQ')]
final class KernelPluginRoutesTest extends TestCase
{
    use TestDatabaseTrait;

    /** The directory that holds the fixture plugin RoutedPlugin and nothing else. */
    private const string PLUGIN_ROOT = __DIR__ . '/Plugin/Fixtures';

    private Configuration $configuration;

    private PluginRepository $repository;

    private TestHandler $log;

    private string $cacheDirectory = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->log = new TestHandler();
        new ReflectionProperty(Configuration::class, 'logger')->setValue($this->configuration, new Logger('test', [
            $this->log,
        ]));
        $this->repository = new PluginRepository($this->configuration);
        $this->cacheDirectory = sys_get_temp_dir() . '/pmf-kernel-plugin-routes-' . bin2hex(random_bytes(6));
        $_ENV['CONTAINER_CACHE_ENABLED'] = 'false';
    }

    protected function tearDown(): void
    {
        unset($_ENV['CONTAINER_CACHE_ENABLED'], $_ENV['ROUTING_CACHE_ENABLED'], $_ENV['ROUTING_CACHE_DIR']);
        new Filesystem()->remove($this->cacheDirectory);
        ContainerRegistry::reset();
        PluginLoader::reset();

        parent::tearDown();
    }

    private function activateRoutedPlugin(): void
    {
        $manifest = PluginManifest::fromFile(self::PLUGIN_ROOT . '/RoutedPlugin/plugin.json');
        self::assertTrue($this->repository->add($manifest->name, $manifest->version, $manifest->hash()));
        self::assertTrue($this->repository->changeState($manifest->name, PluginState::Active));
    }

    /**
     * A fresh plugin manager for the next Kernel: a manager loads the active plugins once.
     */
    private function usePluginManager(PluginManager $pluginManager): void
    {
        $config = new ReflectionProperty(Configuration::class, 'config');
        $values = $config->getValue($this->configuration);
        self::assertIsArray($values);
        $values['core.pluginManager'] = $pluginManager;
        $config->setValue($this->configuration, $values);
        new ReflectionProperty(Configuration::class, 'pluginManager')->setValue($this->configuration, $pluginManager);
    }

    private function pluginManager(): PluginManager
    {
        return new PluginManager(
            $this->configuration,
            self::PLUGIN_ROOT,
            System::getVersion(),
            $this->configuration->getEventDispatcher(),
        );
    }

    private function bootedRoutes(string $context, bool $debug = true): RouteCollection
    {
        ContainerRegistry::reset();
        $kernel = new Kernel(routingContext: $context, debug: $debug);
        $kernel->boot();

        $routes = new ReflectionProperty(Kernel::class, 'routes')->getValue($kernel);
        self::assertInstanceOf(RouteCollection::class, $routes);

        return $routes;
    }

    /**
     * @return list<string>
     */
    private static function pluginRouteNames(RouteCollection $routes): array
    {
        $names = array_values(array_filter(array_keys($routes->all()), static fn(string $name): bool => str_starts_with(
            $name,
            'plugin.',
        )));
        sort($names);

        return $names;
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function contexts(): iterable
    {
        yield 'public' => ['public', ['plugin.routed-plugin.hello', 'plugin.routed-plugin.members']];
        yield 'admin' => [
            'admin',
            [
                'plugin.routed-plugin.broken',
                'plugin.routed-plugin.controller-default',
                'plugin.routed-plugin.files',
                'plugin.routed-plugin.first',
                'plugin.routed-plugin.home',
                'plugin.routed-plugin.settings',
                'plugin.routed-plugin.super',
            ],
        ];
        yield 'api' => ['api', ['plugin.routed-plugin.api.status']];
        yield 'admin api' => [
            'admin-api',
            ['plugin.routed-plugin.admin-api.status', 'plugin.routed-plugin.admin-api.super'],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('contexts')]
    public function testAnActivePluginRouteReachesTheKernelOfItsContextOnly(string $context, array $expected): void
    {
        $this->activateRoutedPlugin();
        $this->usePluginManager($this->pluginManager());

        $routes = $this->bootedRoutes($context);

        self::assertSame($expected, self::pluginRouteNames($routes));
        $core = new RouteCollectionBuilder()->build($context);
        self::assertCount(count($core) + count($expected), $routes);
        self::assertSame(array_keys($core->all()), array_slice(array_keys($routes->all()), 0, count($core)));
    }

    public function testWithAndWithoutTheActivePluginTheKernelUsesDifferentCacheEntries(): void
    {
        $_ENV['ROUTING_CACHE_ENABLED'] = 'true';
        $_ENV['ROUTING_CACHE_DIR'] = $this->cacheDirectory;

        $this->usePluginManager($this->pluginManager());
        self::assertSame([], self::pluginRouteNames($this->bootedRoutes('api', debug: false)));
        self::assertFileExists($this->cacheDirectory . '/routes_api.php');

        $this->activateRoutedPlugin();
        $this->usePluginManager($this->pluginManager());
        self::assertSame(
            ['plugin.routed-plugin.api.status'],
            self::pluginRouteNames($this->bootedRoutes('api', debug: false)),
        );
        $files = glob($this->cacheDirectory . '/routes_api*.php');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        self::assertMatchesRegularExpression('#/routes_api_[0-9a-f]{12}\.php$#', $files[0]);

        // Served from the cache entry of the plugin
        $this->usePluginManager($this->pluginManager());
        self::assertSame(
            ['plugin.routed-plugin.api.status'],
            self::pluginRouteNames($this->bootedRoutes('api', debug: false)),
        );

        // Deactivated: its route is gone on the next request
        self::assertTrue($this->repository->changeState('RoutedPlugin', PluginState::Deactivated));
        $this->usePluginManager($this->pluginManager());
        self::assertSame([], self::pluginRouteNames($this->bootedRoutes('api', debug: false)));
        self::assertSame([$this->cacheDirectory . '/routes_api.php'], glob($this->cacheDirectory . '/routes_api*.php'));
    }

    public function testAPluginManagerThatThrowsLeavesTheKernelWithTheCoreRoutes(): void
    {
        $this->activateRoutedPlugin();
        $this->usePluginManager(new class(
            $this->configuration,
            self::PLUGIN_ROOT,
            System::getVersion(),
            $this->configuration->getEventDispatcher(),
        ) extends PluginManager {
            public function registrations(): array
            {
                throw new RuntimeException('The plugin registry exploded.');
            }
        });

        $routes = $this->bootedRoutes('admin');

        self::assertSame([], self::pluginRouteNames($routes));
        self::assertSame(array_keys(new RouteCollectionBuilder()->build('admin')->all()), array_keys($routes->all()));
        self::assertTrue($this->log->hasRecordThatContains('The plugin registry exploded.', Level::Error));
    }

    public function testTheRoutesOfTheBootedKernelFeedTheAdminNavigationOfThePlugin(): void
    {
        $this->activateRoutedPlugin();
        $pluginManager = $this->pluginManager();
        $this->usePluginManager($pluginManager);
        ContainerRegistry::reset();
        $kernel = new Kernel(routingContext: 'admin', debug: true);
        $manage = new PluginPermission('routed-plugin', 'manage');
        $loaded = $pluginManager->registrations()['RoutedPlugin'];
        $registrations = [
            'RoutedPlugin' => new PluginRegistrations(
                manifest: $loaded->manifest,
                permissions: $loaded->permissions,
                controllerDirectories: $loaded->controllerDirectories,
                adminNavigation: [
                    new AdminNavigationEntry('plugin.routed-plugin.menu', 'plugin.routed-plugin.settings', $manage),
                    new AdminNavigationEntry('plugin.routed-plugin.home', 'plugin.routed-plugin.home', $manage),
                    new AdminNavigationEntry('plugin.routed-plugin.files', 'plugin.routed-plugin.files', $manage),
                    new AdminNavigationEntry('plugin.routed-plugin.core', 'admin.configuration.plugins', $manage),
                ],
            ),
        ];

        $entries = PluginAdminNavigation::entries($registrations, $kernel->getRoutes(), $this->configuration->getLogger());

        self::assertSame([
            [
                'right' => 'plugin.routed-plugin.manage',
                'labelKey' => 'plugin.routed-plugin.menu',
                'path' => 'plugins/routed-plugin/settings',
            ],
            [
                'right' => 'editconfig*plugin.routed-plugin.manage',
                'labelKey' => 'plugin.routed-plugin.home',
                'path' => 'plugins/routed-plugin',
            ],
        ], $entries);
        self::assertTrue($this->log->hasRecordThatContains('plugin.routed-plugin.files', Level::Warning));
        self::assertTrue($this->log->hasRecordThatContains('admin.configuration.plugins', Level::Warning));
    }
}
