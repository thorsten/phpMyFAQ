<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Routing\AttributeRouteLoader;
use phpMyFAQ\Routing\RouteCollectionBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(PluginRoutes::class)]
#[CoversClass(PluginRouteRules::class)]
#[CoversClass(PluginControllerClasses::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginRoutesTest extends TestCase
{
    use PluginFixtures;
    use PluginRegistrationsTestTrait;

    private const string FIXTURE = __DIR__ . '/Fixtures/RoutedPlugin';

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->log = new TestHandler();
    }

    /**
     * The fixture plugin, loaded as the plugin manager loads it: its classes are reachable only
     * through the plugin autoloader, and what it registered comes from its own register().
     *
     * @return array<string, PluginRegistrations>
     */
    private function routedPlugin(): array
    {
        return $this->loaded(PluginManifest::fromFile(self::FIXTURE . '/plugin.json'));
    }

    /**
     * @return array<string, PluginRegistrations>
     */
    private function loaded(PluginManifest $manifest): array
    {
        $loader = new PluginLoader($this->createStub(Configuration::class), new NullLogger());

        return [$manifest->name => $loader->load($manifest)->registrations];
    }

    private function collect(array $registrations, RouteContext $context): RouteCollection
    {
        return new PluginRoutes(new AttributeRouteLoader(), new Logger('test', [$this->log]))->collect(
            $registrations,
            $context,
        );
    }

    /**
     * @return list<string>
     */
    private function namesOf(RouteCollection $routes): array
    {
        $names = array_keys($routes->all());
        sort($names);

        return $names;
    }

    private function assertWarned(string ...$needles): void
    {
        foreach ($this->log->getRecords() as $record) {
            if ($record->level !== Level::Warning) {
                continue;
            }

            if (array_all($needles, static fn(string $needle): bool => str_contains($record->message, $needle))) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        self::fail(sprintf(
            "No warning contains all of %s. Warnings:\n%s",
            json_encode($needles),
            implode("\n", array_map(static fn($record): string => $record->message, $this->log->getRecords())),
        ));
    }

    public function testAdminContextKeepsOnlyTheRoutesThatFollowEveryRule(): void
    {
        $routes = $this->collect($this->routedPlugin(), RouteContext::Admin);

        self::assertSame(
            [
                'plugin.routed-plugin.broken',
                'plugin.routed-plugin.controller-default',
                'plugin.routed-plugin.files',
                'plugin.routed-plugin.first',
                'plugin.routed-plugin.home',
                'plugin.routed-plugin.settings',
            ],
            $this->namesOf($routes),
        );
        self::assertSame(
            'phpMyFAQ\Plugin\RoutedPlugin\Admin\SettingsController::settings',
            $routes->get('plugin.routed-plugin.settings')?->getDefault('_controller'),
        );
        self::assertSame('/plugins/routed-plugin/settings', $routes->get('plugin.routed-plugin.settings')?->getPath());
    }

    public function testACustomControllerDefaultIsReplacedByTheMethodThatDeclaresTheRoute(): void
    {
        $route = $this->collect($this->routedPlugin(), RouteContext::Admin)->get(
            'plugin.routed-plugin.controller-default',
        );

        self::assertSame(
            'phpMyFAQ\Plugin\RoutedPlugin\Admin\SettingsController::controllerDefault',
            $route?->getDefault('_controller'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedAdminRoutes(): iterable
    {
        yield 'core name' => ['"admin.configuration.plugins"', 'its name must'];
        yield 'no name' => ['(/plugins/routed-plugin/unnamed)', 'has no name'];
        yield 'name with a space' => ['"plugin.routed-plugin.a b"', 'its name must'];
        yield 'name taken' => ['(/plugins/routed-plugin/again)', 'already taken'];
        yield 'core path' => ['(/configuration)', 'its path must'];
        yield 'admin path' => ['(/admin/plugins/routed-plugin/x)', 'its path must'];
        yield 'api path' => ['(/api/plugins/routed-plugin/x)', 'its path must'];
        yield 'root path' => ['"plugin.routed-plugin.root" (/)', 'its path must'];
        yield 'catch-all outside the prefix' => ['(/{anything})', 'its path must'];
        yield 'prefix of another plugin' => ['(/plugins/other-plugin/page)', 'its path must'];
        yield 'prefix glued to the slug' => ['(/plugins/routed-plugin-pro/page)', 'its path must'];
        yield 'dot segment' => ['(/plugins/routed-plugin/../configuration)', 'its path must'];
        yield 'empty segment' => ['(/plugins/routed-plugin//x)', 'its path must'];
        yield 'host' => ['"plugin.routed-plugin.host"', 'host, schemes or a condition'];
        yield 'schemes' => ['"plugin.routed-plugin.schemes"', 'host, schemes or a condition'];
        yield 'condition' => ['"plugin.routed-plugin.condition"', 'host, schemes or a condition'];
        yield 'locale default' => ['"plugin.routed-plugin.locale"', 'its defaults'];
        yield 'array default' => ['"plugin.routed-plugin.array-default"', 'its defaults'];
        yield 'reserved placeholder' => ['"plugin.routed-plugin.run"', 'placeholder'];
        yield 'compiler option' => ['"plugin.routed-plugin.compiler"', 'its options'];
        yield 'broken requirement' => ['"plugin.routed-plugin.broken-requirement"', 'do not compile'];
        yield 'public in admin' => ['"plugin.routed-plugin.open"', '#[PublicAccess]'];
        yield 'right of another plugin' => ['"plugin.routed-plugin.foreign-right"', '"plugin.other-plugin.manage"'];
        yield 'right not registered' => [
            '"plugin.routed-plugin.unregistered-right"',
            '"plugin.routed-plugin.unknown"',
        ];
        yield 'no access attribute' => ['"plugin.routed-plugin.undeclared"', 'no valid access declaration'];
        yield 'two access attributes' => ['"plugin.routed-plugin.twice"', 'no valid access declaration'];
        yield 'attribute that throws' => ['SettingsController::brokenAttribute', 'cannot be read'];
    }

    #[DataProvider('refusedAdminRoutes')]
    public function testEveryRefusedRouteIsLoggedWithPluginClassAndRule(string $route, string $rule): void
    {
        $this->collect($this->routedPlugin(), RouteContext::Admin);

        $this->assertWarned('Plugin "RoutedPlugin"', $route, $rule);
    }

    public function testRefusalsNameTheControllerMethod(): void
    {
        $this->collect($this->routedPlugin(), RouteContext::Admin);

        $this->assertWarned(
            'phpMyFAQ\Plugin\RoutedPlugin\Admin\SettingsController::wrongPath',
            '"plugin.routed-plugin.shadow"',
        );
    }

    public function testPublicContextKeepsOnlyRoutesInsideThePublicPrefix(): void
    {
        $routes = $this->collect($this->routedPlugin(), RouteContext::PublicPages);

        self::assertSame(['plugin.routed-plugin.hello', 'plugin.routed-plugin.members'], $this->namesOf($routes));
        $this->assertWarned('"plugin.routed-plugin.admin-prefix"', 'its path must');
    }

    public function testApiContextKeepsItsRoute(): void
    {
        $routes = $this->collect($this->routedPlugin(), RouteContext::Api);

        self::assertSame(['plugin.routed-plugin.api.status'], $this->namesOf($routes));
    }

    public function testAdminApiContextRefusesAPublicRoute(): void
    {
        $routes = $this->collect($this->routedPlugin(), RouteContext::AdminApi);

        self::assertSame(['plugin.routed-plugin.admin-api.status'], $this->namesOf($routes));
        $this->assertWarned('"plugin.routed-plugin.admin-api.open"', '#[PublicAccess]');
    }

    public function testAContextThePluginDidNotRegisterForGetsNoRoutes(): void
    {
        $registrations = $this->routedPlugin();
        $only = new PluginRegistrations(
            manifest: $registrations['RoutedPlugin']->manifest,
            permissions: $registrations['RoutedPlugin']->permissions,
            controllerDirectories: [
                RouteContext::Admin->value => $registrations['RoutedPlugin']->controllerDirectories['admin'],
            ],
        );

        self::assertCount(0, $this->collect(['RoutedPlugin' => $only], RouteContext::Api));
    }

    public function testWithoutPluginsNothingIsCollected(): void
    {
        self::assertCount(0, $this->collect([], RouteContext::Admin));
        self::assertSame([], $this->log->getRecords());
    }

    public function testCoreRoutesAreMatchedFirstAndACatchAllStaysInsideThePrefix(): void
    {
        $routes = new RouteCollectionBuilder($this->collect($this->routedPlugin(), RouteContext::Admin))->build(
            'admin',
        );
        $matcher = new UrlMatcher($routes, new RequestContext('', 'GET'));

        self::assertSame(
            'plugin.routed-plugin.files',
            $matcher->match('/plugins/routed-plugin/files/a/b.txt')['_route'],
        );
        self::assertStringStartsWith('admin.', (string) $matcher->match('/configuration')['_route']);
        $names = array_keys($routes->all());
        self::assertGreaterThan(
            array_search('admin.configuration', $names, true),
            array_search('plugin.routed-plugin.first', $names, true),
            'A plugin route with a priority is still added after every core route.',
        );
    }

    /**
     * @return iterable<string, array{RouteContext, string}>
     */
    public static function prefixes(): iterable
    {
        yield 'public' => [RouteContext::PublicPages, '/plugin/routed-plugin/'];
        yield 'api' => [RouteContext::Api, '/plugin/routed-plugin/'];
        yield 'admin' => [RouteContext::Admin, '/plugins/routed-plugin/'];
        yield 'admin api' => [RouteContext::AdminApi, '/plugins/routed-plugin/'];
    }

    #[DataProvider('prefixes')]
    public function testPathPrefix(RouteContext $context, string $expected): void
    {
        self::assertSame($expected, PluginRoutes::pathPrefix('routed-plugin', $context));
    }

    public function testVariantIsEmptyWithoutPlugins(): void
    {
        self::assertSame('', PluginRoutes::variant([]));
    }

    public function testVariantChangesWithTheSetOfPluginsAndIgnoresTheirOrder(): void
    {
        $first = new PluginRegistrations(manifest: $this->manifest('FirstPlugin'));
        $second = new PluginRegistrations(manifest: $this->manifest('SecondPlugin'));

        $both = PluginRoutes::variant(['FirstPlugin' => $first, 'SecondPlugin' => $second]);

        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $both);
        self::assertSame($both, PluginRoutes::variant(['SecondPlugin' => $second, 'FirstPlugin' => $first]));
        self::assertNotSame($both, PluginRoutes::variant(['FirstPlugin' => $first]));
    }

    public function testVariantChangesWithTheVersionTheManifestHashAndWhatThePluginRegistered(): void
    {
        $name = $this->uniquePluginName('Variant');
        mkdir($this->pluginRoot . '/' . $name . '/Controller', 0o777, true);
        $manifest = $this->writePlugin($name);
        $plain = PluginRoutes::variant([$name => new PluginRegistrations(manifest: $manifest)]);

        $routed = PluginRoutes::variant([$name => new PluginRegistrations(manifest: $manifest, controllerDirectories: ['admin' => [
            $this->pluginRoot . '/' . $name . '/Controller',
        ]])]);
        $withRight = PluginRoutes::variant([$name => new PluginRegistrations(manifest: $manifest, permissions: [new PluginPermission(
            PluginManifest::slugOf($name),
            'manage',
        )])]);
        $newer = PluginRoutes::variant([$name => new PluginRegistrations(manifest: $this->writePlugin($name, [
            'version' => '1.0.1',
        ]))]);
        $changed = PluginRoutes::variant([$name => new PluginRegistrations(manifest: $this->writePlugin(
            $name,
            register: '// changed entry file',
        ))]);

        self::assertCount(5, array_unique([$plain, $routed, $withRight, $newer, $changed]));
    }

    public function testADirectoryThatBecameASymlinkIsNotScanned(): void
    {
        $name = $this->uniquePluginName('Linked');
        $directory = $this->pluginRoot . '/' . $name;
        mkdir($directory . '/Controller', 0o777, true);
        $this->writeController(
            $name,
            'Controller',
            'PageController',
            '/plugins/' . PluginManifest::slugOf($name) . '/page',
        );
        $registrations = $this->loaded($this->writePlugin($name, $this->routesManifest(), $this->addControllers()));

        rename($directory . '/Controller', $directory . '/Real');
        symlink($directory . '/Real', $directory . '/Controller');

        self::assertCount(0, $this->collect($registrations, RouteContext::Admin));
        $this->assertWarned(sprintf('Plugin "%s"', $name), 'symbolic link');
    }

    public function testADirectoryOutsideThePluginIsNotScanned(): void
    {
        $name = $this->uniquePluginName('Outside');
        mkdir($this->pluginRoot . '/' . $name, 0o777, true);
        $manifest = $this->writePlugin($name, $this->routesManifest());

        $registrations =
            [$name => new PluginRegistrations(manifest: $manifest, controllerDirectories: ['admin' => [(string) realpath(self::FIXTURE
            . '/Admin')]])];

        self::assertCount(0, $this->collect($registrations, RouteContext::Admin));
        $this->assertWarned(sprintf('Plugin "%s"', $name), 'not a directory inside the plugin');
    }

    public function testASymlinkedControllerFileIsNotLoaded(): void
    {
        $name = $this->uniquePluginName('LinkedFile');
        $directory = $this->pluginRoot . '/' . $name;
        mkdir($directory . '/Controller', 0o777, true);
        mkdir($directory . '/Elsewhere', 0o777, true);
        $this->writeController(
            $name,
            'Elsewhere',
            'PageController',
            '/plugins/' . PluginManifest::slugOf($name) . '/page',
        );
        symlink($directory . '/Elsewhere/PageController.php', $directory . '/Controller/PageController.php');
        $registrations = $this->loaded($this->writePlugin($name, $this->routesManifest(), $this->addControllers()));

        self::assertCount(0, $this->collect($registrations, RouteContext::Admin));
        $this->assertWarned(sprintf('Plugin "%s"', $name), 'PageController.php', 'symbolic link');
    }

    public function testAFileThatDeclaresAnotherClassGivesNoRoutes(): void
    {
        $name = $this->uniquePluginName('Mismatch');
        $slug = PluginManifest::slugOf($name);
        mkdir($this->pluginRoot . '/' . $name . '/Controller', 0o777, true);
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/Controller/PageController.php',
            $this->controllerSource(
                'phpMyFAQ\Plugin\\' . $name . '\Elsewhere',
                'PageController',
                '/plugins/' . $slug . '/page',
                $slug,
            ),
        );
        $registrations = $this->loaded($this->writePlugin($name, $this->routesManifest(), $this->addControllers()));

        self::assertCount(0, $this->collect($registrations, RouteContext::Admin));
        $this->assertWarned(sprintf('Plugin "%s"', $name), 'PageController.php', 'does not declare');
    }

    public function testADirectoryOfAnotherContextInsideTheScannedOneIsSkipped(): void
    {
        $name = $this->uniquePluginName('Nested');
        $slug = PluginManifest::slugOf($name);
        mkdir($this->pluginRoot . '/' . $name . '/Controller/Api', 0o777, true);
        $this->writeController($name, 'Controller', 'PageController', '/plugins/' . $slug . '/page');
        $this->writeController($name, 'Controller/Api', 'DataController', '/plugins/' . $slug . '/data');
        $registrations = $this->loaded($this->writePlugin(
            $name,
            $this->routesManifest(),
            $this->addControllers()
                . ' $registrar->addControllers(\'Controller/Api\', \phpMyFAQ\Plugin\RouteContext::AdminApi);',
        ));

        self::assertSame(
            ['plugin.' . $slug . '.page-controller'],
            $this->namesOf($this->collect($registrations, RouteContext::Admin)),
        );
        self::assertSame(
            ['plugin.' . $slug . '.data-controller'],
            $this->namesOf($this->collect($registrations, RouteContext::AdminApi)),
        );
    }

    public function testAPluginThatIsNotLoadedHasNoRoutesAndNothingThrows(): void
    {
        $name = $this->uniquePluginName('Unloaded');
        mkdir($this->pluginRoot . '/' . $name . '/Controller', 0o777, true);
        $this->writeController(
            $name,
            'Controller',
            'PageController',
            '/plugins/' . PluginManifest::slugOf($name) . '/page',
        );
        $registrations = $this->loaded($this->writePlugin($name, $this->routesManifest(), $this->addControllers()));
        PluginLoader::forget($name);

        self::assertCount(0, $this->collect($registrations, RouteContext::Admin));
        $this->assertWarned(sprintf('Plugin "%s"', $name), 'does not declare');
    }

    public function testAPluginWhoseDirectoryIsGoneHasNoRoutesAndOtherPluginsKeepTheirs(): void
    {
        $name = $this->uniquePluginName('Gone');
        mkdir($this->pluginRoot . '/' . $name . '/Controller', 0o777, true);
        $this->writeController(
            $name,
            'Controller',
            'PageController',
            '/plugins/' . PluginManifest::slugOf($name) . '/page',
        );
        $gone = $this->loaded($this->writePlugin($name, $this->routesManifest(), $this->addControllers()));
        new \Symfony\Component\Filesystem\Filesystem()->remove($this->pluginRoot . '/' . $name);

        $routes = $this->collect([...$gone, ...$this->routedPlugin()], RouteContext::Admin);

        self::assertContains('plugin.routed-plugin.settings', $this->namesOf($routes));
        self::assertNull($routes->get('plugin.' . PluginManifest::slugOf($name) . '.page-controller'));
        $this->assertWarned(sprintf('Plugin "%s"', $name), 'does not exist');
    }

    /**
     * @return array<string, mixed>
     */
    private function routesManifest(): array
    {
        return ['capabilities' => ['routes', 'permissions']];
    }

    private function addControllers(): string
    {
        return '$registrar->addControllers(\'Controller\', \phpMyFAQ\Plugin\RouteContext::Admin);';
    }

    private function writeController(string $name, string $directory, string $class, string $path): void
    {
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/' . $directory . '/' . $class . '.php',
            $this->controllerSource(
                'phpMyFAQ\Plugin\\' . $name . '\\' . str_replace('/', '\\', $directory),
                $class,
                $path,
                PluginManifest::slugOf($name),
            ),
        );
    }

    private function controllerSource(string $namespace, string $class, string $path, string $slug): string
    {
        $routeName = 'plugin.' . $slug . '.' . PluginManifest::slugOf($class);

        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace};

            use phpMyFAQ\\Enums\\PermissionType;
            use phpMyFAQ\\Security\\Attribute\\IsGranted;
            use Symfony\\Component\\HttpFoundation\\Response;
            use Symfony\\Component\\Routing\\Attribute\\Route;

            final class {$class}
            {
                #[Route(path: '{$path}', name: '{$routeName}', methods: ['GET'])]
                #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
                public function show(): Response
                {
                    return new Response('{$class}');
                }
            }
            PHP;
    }
}
