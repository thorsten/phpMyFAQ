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
#[CoversClass(PluginClassFile::class)]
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
                'plugin.routed-plugin.super',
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

    public function testPublicContextRefusesASuperAdminRoute(): void
    {
        $routes = $this->collect($this->routedPlugin(), RouteContext::PublicPages);

        self::assertNotContains('plugin.routed-plugin.super', $this->namesOf($routes));
        $this->assertWarned('"plugin.routed-plugin.super"', '#[SuperAdmin]');
    }

    public function testApiContextRefusesASuperAdminRoute(): void
    {
        $routes = $this->collect($this->routedPlugin(), RouteContext::Api);

        self::assertNotContains('plugin.routed-plugin.api.super', $this->namesOf($routes));
        $this->assertWarned('"plugin.routed-plugin.api.super"', '#[SuperAdmin]');
    }

    public function testApiContextKeepsItsRoute(): void
    {
        $routes = $this->collect($this->routedPlugin(), RouteContext::Api);

        self::assertSame(['plugin.routed-plugin.api.status'], $this->namesOf($routes));
    }

    public function testAdminApiContextRefusesAPublicRoute(): void
    {
        $routes = $this->collect($this->routedPlugin(), RouteContext::AdminApi);

        self::assertSame(
            ['plugin.routed-plugin.admin-api.status', 'plugin.routed-plugin.admin-api.super'],
            $this->namesOf($routes),
        );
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

    public function testRegistrationsOfNeverThrowsEvenWhenTheLoggerCannotBeHad(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getPluginManager')->willThrowException(new \RuntimeException('no plugin manager'));
        $configuration->method('getLogger')->willThrowException(new \RuntimeException('no logger'));

        self::assertSame([], PluginRoutes::registrationsOf($configuration));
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
        $this->assertWarned(
            sprintf('Plugin "%s"', $name),
            'PageController.php',
            sprintf('declares the namespace "phpMyFAQ\\Plugin\\%s\\Elsewhere" instead of', $name),
        );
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
     * A plugin with the routed controller Controller/PageController.php and one more file.
     *
     * @return array{string, string, array<string, PluginRegistrations>}
     */
    private function pluginWithExtraFile(string $base, string $relativePath, string $contents): array
    {
        $name = $this->uniquePluginName($base);
        $slug = PluginManifest::slugOf($name);
        $directory = $this->pluginRoot . '/' . $name;
        mkdir(dirname($directory . '/Controller/' . $relativePath), 0o777, true);
        $this->writeController($name, 'Controller', 'PageController', '/plugins/' . $slug . '/page');
        file_put_contents(
            $directory . '/Controller/' . $relativePath,
            str_replace(['{NAMESPACE}', '{SLUG}'], ['phpMyFAQ\Plugin\\' . $name . '\Controller', $slug], $contents),
        );

        return [
            $name,
            $slug,
            $this->loaded($this->writePlugin($name, $this->routesManifest(), $this->addControllers())),
        ];
    }

    public function testAViewWithTopLevelCodeIsNeverIncludedAndTheControllerNextToItStillLoads(): void
    {
        $marker = 'PMF_PLUGIN_VIEW_' . strtoupper(bin2hex(random_bytes(6)));
        [$name, $slug, $registrations] = $this->pluginWithExtraFile(
            'View',
            'views/page.php',
            "<?php\ndefine('" . $marker . "', true);\nexit;\n",
        );

        $routes = $this->collect($registrations, RouteContext::Admin);

        self::assertSame(['plugin.' . $slug . '.page-controller'], $this->namesOf($routes));
        self::assertFalse(defined($marker), 'The view was included.');
        $this->assertWarned(
            sprintf('Plugin "%s"', $name),
            'Controller/views/page.php" was not loaded',
            'does not declare the namespace',
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function filesThatAreNoPlainClassFile(): iterable
    {
        $class = static fn(string $body, string $class = 'ExtraController'): string => <<<PHP
            <?php

            declare(strict_types=1);

            namespace {NAMESPACE};

            use phpMyFAQ\Enums\PermissionType;
            use phpMyFAQ\Security\Attribute\IsGranted;
            use Symfony\Component\HttpFoundation\Response;
            use Symfony\Component\Routing\Attribute\Route;

            final class {$class}
            {
                #[Route(path: '/plugins/{SLUG}/extra', name: 'plugin.{SLUG}.extra', methods: ['GET'])]
                #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
                public function show(): Response
                {
                    return new Response('extra');
                }
            }
            {$body}
            PHP;

        yield 'syntax error' => ['ExtraController.php', '<?php namespace {NAMESPACE}; final class ExtraController {', 'does not parse'];
        yield 'class name differs from the file name' => [
            'ExtraController.php',
            $class('', 'OtherController'),
            'declares the class "OtherController" instead of "ExtraController"',
        ];
        yield 'second class' => [
            'ExtraController.php',
            $class('final class SecondController {}'),
            'code outside the class declaration: "final"',
        ];
        yield 'top-level statement' => [
            'ExtraController.php',
            $class("echo 'loaded';"),
            'code outside the class declaration: "echo"',
        ];
        yield 'top-level code before the class' => [
            'ExtraController.php',
            str_replace('final class', "file_put_contents('/tmp/x', 'y');\nfinal class", $class('')),
            'code outside the class declaration: "file_put_contents"',
        ];
        yield 'function' => [
            'ExtraController.php',
            $class('function helper(): void {}'),
            'code outside the class declaration: "function"',
        ];
        yield 'interface' => [
            'ExtraController.php',
            '<?php namespace {NAMESPACE}; interface ExtraController {}',
            'code outside the class declaration: "interface"',
        ];
        yield 'declare with a statement as its body' => [
            'ExtraController.php',
            "<?php declare(ticks=1) echo 'loaded'; namespace {NAMESPACE}; final class ExtraController {}",
            'its declare statement on line 1 is not of the form',
        ];
        yield 'close tag ending a use' => [
            'ExtraController.php',
            "<?php namespace {NAMESPACE}; use A\\B ?><?php echo 'loaded'; final class ExtraController {}",
            'its use statement on line 1 holds something other than names',
        ];
        yield 'oversized file' => [
            'ExtraController.php',
            $class('// ' . str_repeat('x', PluginClassFile::MAX_BYTES)),
            sprintf('larger than %d bytes', PluginClassFile::MAX_BYTES),
        ];
    }

    #[DataProvider('filesThatAreNoPlainClassFile')]
    public function testAFileThatIsNoPlainClassFileIsSkippedAndLogged(string $file, string $contents, string $rule): void
    {
        [$name, $slug, $registrations] = $this->pluginWithExtraFile('Extra', $file, $contents);

        $routes = $this->collect($registrations, RouteContext::Admin);

        self::assertSame(['plugin.' . $slug . '.page-controller'], $this->namesOf($routes));
        self::assertFalse(
            class_exists('phpMyFAQ\Plugin\\' . $name . '\Controller\ExtraController', autoload: false),
            'The file was included.',
        );
        $this->assertWarned(sprintf('Plugin "%s"', $name), 'Controller/' . $file . '" was not loaded', $rule);
    }

    public function testAPlainClassFileWithAttributesModifiersAndACloseTagLoads(): void
    {
        [, $slug, $registrations] = $this->pluginWithExtraFile(
            'Plain',
            'ExtraController.php',
            <<<'PHP'
                <?php
                // The interpolation "{$x}" below must not end the class body early.
                declare(strict_types=1);

                namespace {NAMESPACE};

                use phpMyFAQ\Security\Attribute\{Authenticated};
                use Symfony\Component\HttpFoundation\Response;
                use Symfony\Component\Routing\Attribute\Route;

                #[Marker(['nested' => [1, 2]])]
                final readonly class ExtraController implements \Countable
                {
                    #[Route(path: '/plugins/{SLUG}/extra', name: 'plugin.{SLUG}.extra', methods: ['GET'])]
                    #[Authenticated]
                    public function show(): Response
                    {
                        $x = 'a';

                        return new Response("{$x} {$x}");
                    }

                    public function count(): int
                    {
                        return 0;
                    }
                }
                ?>
                PHP,
        );

        self::assertSame(
            ['plugin.' . $slug . '.extra', 'plugin.' . $slug . '.page-controller'],
            $this->namesOf($this->collect($registrations, RouteContext::Admin)),
        );
    }

    public function testALocalizedPathIsRefused(): void
    {
        [$name, $slug, $registrations] = $this->pluginWithExtraFile(
            'Localized',
            'ExtraController.php',
            <<<'PHP'
                <?php

                namespace {NAMESPACE};

                use phpMyFAQ\Security\Attribute\Authenticated;
                use Symfony\Component\HttpFoundation\Response;
                use Symfony\Component\Routing\Attribute\Route;

                final class ExtraController
                {
                    #[Route(path: ['en' => '/plugins/{SLUG}/en', 'de' => '/plugins/{SLUG}/de'], name: 'plugin.{SLUG}.localized')]
                    #[Authenticated]
                    public function localized(): Response
                    {
                        return new Response('localized');
                    }
                }
                PHP,
        );

        self::assertSame(['plugin.' . $slug . '.page-controller'], $this->namesOf(
            $this->collect($registrations, RouteContext::Admin),
        ));
        $this->assertWarned(
            sprintf('Plugin "%s"', $name),
            'Controller\ExtraController::localized',
            'it needs a single path',
        );
    }

    public function testATrailingSlashIsRefused(): void
    {
        [$name, $slug, $registrations] = $this->pluginWithExtraFile(
            'Slash',
            'ExtraController.php',
            <<<'PHP'
                <?php

                namespace {NAMESPACE};

                use phpMyFAQ\Security\Attribute\Authenticated;
                use Symfony\Component\HttpFoundation\Response;
                use Symfony\Component\Routing\Attribute\Route;

                final class ExtraController
                {
                    #[Route(path: '/plugins/{SLUG}/slash/', name: 'plugin.{SLUG}.slash')]
                    #[Authenticated]
                    public function slash(): Response
                    {
                        return new Response('slash');
                    }
                }
                PHP,
        );

        self::assertSame(['plugin.' . $slug . '.page-controller'], $this->namesOf(
            $this->collect($registrations, RouteContext::Admin),
        ));
        $this->assertWarned(
            sprintf('Plugin "%s"', $name),
            sprintf('"plugin.%s.slash" (/plugins/%s/slash/)', $slug, $slug),
            'Controller\ExtraController::slash',
            'its path must',
        );
    }

    public function testAMethodInheritedFromACoreControllerIsNotRead(): void
    {
        $name = $this->uniquePluginName('Inherits');
        $slug = PluginManifest::slugOf($name);
        mkdir($this->pluginRoot . '/' . $name . '/Pages', 0o777, true);
        file_put_contents($this->pluginRoot . '/' . $name . '/Pages/CategoriesController.php', <<<PHP
            <?php

            namespace phpMyFAQ\\Plugin\\{$name}\\Pages;

            use phpMyFAQ\\Controller\\Frontend\\CategoryController;
            use phpMyFAQ\\Security\\Attribute\\PublicAccess;
            use Symfony\\Component\\HttpFoundation\\Response;
            use Symfony\\Component\\Routing\\Attribute\\Route;

            final class CategoriesController extends CategoryController
            {
                #[Route(path: '/plugin/{$slug}/own', name: 'plugin.{$slug}.own', methods: ['GET'])]
                #[PublicAccess]
                public function own(): Response
                {
                    return new Response('own');
                }
            }
            PHP);
        $registrations = $this->loaded($this->writePlugin(
            $name,
            $this->routesManifest(),
            '$registrar->addControllers(\'Pages\', \phpMyFAQ\Plugin\RouteContext::PublicPages);',
        ));

        self::assertSame(['plugin.' . $slug . '.own'], $this->namesOf(
            $this->collect($registrations, RouteContext::PublicPages),
        ));
        $this->assertWarned(
            sprintf('Plugin "%s"', $name),
            'Pages\CategoriesController::index',
            'the method is declared outside the plugin',
        );
    }

    public function testARouteNameClaimedByAnotherPluginIsRefused(): void
    {
        // Two names with the same slug: "<base>XYz" and "<base>Xyz" both give "<base>-xyz"
        $base = $this->uniquePluginName('Clash');
        $first = $base . 'XYz';
        $second = $base . 'Xyz';
        $slug = PluginManifest::slugOf($first);
        self::assertSame($slug, PluginManifest::slugOf($second));

        mkdir($this->pluginRoot . '/' . $first . '/Controller', 0o777, true);
        file_put_contents($this->pluginRoot . '/' . $first . '/Controller/PageController.php', $this->controllerSource(
            'phpMyFAQ\Plugin\\' . $first . '\Controller',
            'PageController',
            '/plugins/' . $slug . '/page',
            $slug,
        ));
        $firstRegistrations = $this->loaded($this->writePlugin($first, $this->routesManifest(), $this->addControllers()));

        // The second plugin lives in another plugin root, so the two directories never clash
        $root = $this->pluginRoot;
        $this->pluginRoot = $root . '/second';
        try {
            mkdir($this->pluginRoot . '/' . $second . '/Controller', 0o777, true);
            file_put_contents(
                $this->pluginRoot . '/' . $second . '/Controller/OtherController.php',
                str_replace(
                    "name: 'plugin." . $slug . ".other-controller'",
                    "name: 'plugin." . $slug . ".page-controller'",
                    $this->controllerSource(
                        'phpMyFAQ\Plugin\\' . $second . '\Controller',
                        'OtherController',
                        '/plugins/' . $slug . '/other',
                        $slug,
                    ),
                ),
            );
            // PHP class names ignore case: the entry class of the second plugin needs another name
            $secondRegistrations = $this->loaded($this->writePlugin(
                $second,
                [...$this->routesManifest(), 'entry' => 'phpMyFAQ\\Plugin\\' . $second . '\\SecondEntry'],
                files: ['SecondEntry.php' => sprintf(
                    '<?php namespace phpMyFAQ\\Plugin\\%s; final class SecondEntry implements \\phpMyFAQ\\Plugin\\Plugin { public function register(\\phpMyFAQ\\Plugin\\PluginRegistrar $registrar): void { %s } }',
                    $second,
                    $this->addControllers(),
                )],
            ));
        } finally {
            $this->pluginRoot = $root;
        }

        $routes = $this->collect([...$firstRegistrations, ...$secondRegistrations], RouteContext::Admin);

        self::assertSame(['plugin.' . $slug . '.page-controller'], $this->namesOf($routes));
        self::assertSame('/plugins/' . $slug . '/page', $routes->get('plugin.' . $slug . '.page-controller')?->getPath());
        $this->assertWarned(
            sprintf('Plugin "%s"', $second),
            'Controller\OtherController::show',
            'its name is already taken',
        );
    }

    public function testAFileWhosePathGivesNoClassNameIsSkipped(): void
    {
        [$name, $slug, $registrations] = $this->pluginWithExtraFile(
            'Dashed',
            'my-page.php',
            "<?php\nthrow new \\RuntimeException('included');\n",
        );

        self::assertSame(['plugin.' . $slug . '.page-controller'], $this->namesOf(
            $this->collect($registrations, RouteContext::Admin),
        ));
        $this->assertWarned(
            sprintf('Plugin "%s"', $name),
            'Controller/my-page.php',
            'no path a class name can be derived from',
        );
    }

    public function testAnUnreadableControllerDirectoryIsSkipped(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('File permissions do not apply to root.');
        }

        $name = $this->uniquePluginName('Locked');
        $slug = PluginManifest::slugOf($name);
        mkdir($this->pluginRoot . '/' . $name . '/Controller', 0o777, true);
        mkdir($this->pluginRoot . '/' . $name . '/Locked', 0o777, true);
        $this->writeController($name, 'Controller', 'PageController', '/plugins/' . $slug . '/page');
        $this->writeController($name, 'Locked', 'HiddenController', '/plugins/' . $slug . '/hidden');
        $registrations = $this->loaded($this->writePlugin(
            $name,
            $this->routesManifest(),
            $this->addControllers() . ' $registrar->addControllers(\'Locked\', \phpMyFAQ\Plugin\RouteContext::AdminApi);',
        ));
        $locked = $this->pluginRoot . '/' . $name . '/Locked';
        chmod($locked, 0o000);

        try {
            $routes = $this->collect($registrations, RouteContext::AdminApi);
        } finally {
            chmod($locked, 0o777);
        }

        self::assertSame([], $this->namesOf($routes));
        self::assertSame(['plugin.' . $slug . '.page-controller'], $this->namesOf(
            $this->collect($registrations, RouteContext::Admin),
        ));
        $this->assertWarned(sprintf('Plugin "%s"', $name), '/Locked" could not be read');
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
