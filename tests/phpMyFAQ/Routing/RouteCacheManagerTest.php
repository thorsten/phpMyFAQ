<?php

namespace phpMyFAQ\Routing;

use Exception;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class RouteCacheManagerTest extends TestCase
{
    private string $cacheDir;
    private RouteCacheManager $cacheManager;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/phpmyfaq_route_cache_test_' . uniqid();
        $this->cacheManager = new RouteCacheManager($this->cacheDir, false);
    }

    protected function tearDown(): void
    {
        // Clean up cache directory
        if (is_dir($this->cacheDir)) {
            $this->removeDirectory($this->cacheDir);
        }
    }

    public function testConstructorCreatesCacheDirectory(): void
    {
        $this->assertDirectoryExists($this->cacheDir);
    }

    public function testGetRoutesCallsLoaderWhenCacheDoesNotExist(): void
    {
        $wasCalled = false;
        $expectedRoutes = new RouteCollection();
        $expectedRoutes->add('test.route', new Route('/test'));

        $loader = function () use (&$wasCalled, $expectedRoutes) {
            $wasCalled = true;
            return $expectedRoutes;
        };

        $routes = $this->cacheManager->getRoutes('public', $loader);

        $this->assertTrue($wasCalled);
        $this->assertInstanceOf(RouteCollection::class, $routes);
        $this->assertEquals(1, $routes->count());
    }

    public function testGetRoutesRejectsLoadersThatDoNotReturnARouteCollection(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Route loader for context "public" did not return a RouteCollection.');

        $this->cacheManager->getRoutes('public', static fn(): array => []);
    }

    public function testGetRoutesWritesCacheInProductionMode(): void
    {
        $expectedRoutes = new RouteCollection();
        $expectedRoutes->add('test.route', new Route('/test'));

        $loader = function () use ($expectedRoutes) {
            return $expectedRoutes;
        };

        $this->cacheManager->getRoutes('public', $loader);

        // Check that a cache file was created
        $this->assertTrue($this->cacheManager->hasCache('public'));
    }

    public function testGetRoutesDoesNotWriteCacheInDebugMode(): void
    {
        $debugCacheManager = new RouteCacheManager($this->cacheDir, true);

        $expectedRoutes = new RouteCollection();
        $expectedRoutes->add('test.route', new Route('/test'));

        $loader = function () use ($expectedRoutes) {
            return $expectedRoutes;
        };

        $debugCacheManager->getRoutes('public', $loader);

        // Cache should not be written in debug mode
        $this->assertFalse($debugCacheManager->hasCache('public'));
    }

    public function testGetRoutesReadsFromCacheWhenAvailable(): void
    {
        $routes1 = new RouteCollection();
        $routes1->add('test.route', new Route('/test'));

        // First call to populate the cache
        $loader = function () use ($routes1) {
            return $routes1;
        };

        $this->cacheManager->getRoutes('public', $loader);

        // The second call should read from the cache
        $loaderCallCount = 0;
        $loader2 = function () use (&$loaderCallCount) {
            $loaderCallCount++;
            $routes = new RouteCollection();
            $routes->add('other.route', new Route('/other'));
            return $routes;
        };

        $cachedRoutes = $this->cacheManager->getRoutes('public', $loader2);

        // Loader should not be called (reading from cache)
        $this->assertEquals(0, $loaderCallCount);
        $this->assertInstanceOf(RouteCollection::class, $cachedRoutes);
        $this->assertEquals(1, $cachedRoutes->count());
    }

    public function testClearRemovesAllCacheFiles(): void
    {
        $routes = new RouteCollection();
        $routes->add('test.route', new Route('/test'));

        $loader = function () use ($routes) {
            return $routes;
        };

        // Create cache for multiple contexts
        $this->cacheManager->getRoutes('public', $loader);
        $this->cacheManager->getRoutes('admin', $loader);

        $this->assertTrue($this->cacheManager->hasCache('public'));
        $this->assertTrue($this->cacheManager->hasCache('admin'));

        // Clear all caches
        $this->cacheManager->clear();

        $this->assertFalse($this->cacheManager->hasCache('public'));
        $this->assertFalse($this->cacheManager->hasCache('admin'));
    }

    public function testClearSkipsBrokenSymlinkEntries(): void
    {
        if (!function_exists('symlink')) {
            $this->markTestSkipped('Symlinks are not available in this environment.');
        }

        $brokenLink = $this->cacheDir . '/routes_broken.php';
        if (!@symlink($this->cacheDir . '/definitely-missing.php', $brokenLink)) {
            $this->markTestSkipped('Failed to create a broken symlink in this environment.');
        }

        $this->cacheManager->clear();

        $this->assertTrue(is_link($brokenLink));
    }

    public function testClearContextRemovesSpecificCache(): void
    {
        $routes = new RouteCollection();
        $routes->add('test.route', new Route('/test'));

        $loader = function () use ($routes) {
            return $routes;
        };

        // Create cache for multiple contexts
        $this->cacheManager->getRoutes('public', $loader);
        $this->cacheManager->getRoutes('admin', $loader);

        $this->assertTrue($this->cacheManager->hasCache('public'));
        $this->assertTrue($this->cacheManager->hasCache('admin'));

        // Clear only public context
        $this->cacheManager->clearContext('public');

        $this->assertFalse($this->cacheManager->hasCache('public'));
        $this->assertTrue($this->cacheManager->hasCache('admin'));
    }

    public function testHasCacheReturnsFalseForNonExistentCache(): void
    {
        $this->assertFalse($this->cacheManager->hasCache('nonexistent'));
    }

    /**
     * @throws Exception
     */
    public function testCachedRoutesCanBeRead(): void
    {
        $originalRoutes = new RouteCollection();
        $originalRoutes->add(
            'test.route',
            new Route(
                path: '/test/{id}',
                defaults: ['_controller' => 'TestController::index'],
                requirements: ['id' => '\d+'],
                methods: ['GET', 'POST'],
            ),
        );

        $loader = function () use ($originalRoutes) {
            return $originalRoutes;
        };

        $this->cacheManager->getRoutes('public', $loader);

        // Read from cache (second call)
        $cachedRoutes = $this->cacheManager->getRoutes(
            /**
             * @throws Exception
             */ 'public',
            function () {
                throw new Exception('Loader should not be called when reading from cache');
            },
        );

        $this->assertInstanceOf(RouteCollection::class, $cachedRoutes);
        $this->assertEquals(1, $cachedRoutes->count());

        $route = $cachedRoutes->get('test.route');
        $this->assertNotNull($route);
        $this->assertEquals('/test/{id}', $route->getPath());
        $this->assertEquals(['GET', 'POST'], $route->getMethods());
    }

    public function testAVariantHasItsOwnCacheFile(): void
    {
        $calls = 0;
        $loader = static function () use (&$calls): RouteCollection {
            $calls++;
            $routes = new RouteCollection();
            $routes->add('test.route.' . $calls, new Route('/test/' . $calls));

            return $routes;
        };

        $withoutPlugins = $this->cacheManager->getRoutes('admin', $loader);
        $withPlugins = $this->cacheManager->getRoutes('admin', $loader, 'abc123abc123');
        $withPluginsAgain = $this->cacheManager->getRoutes('admin', $loader, 'abc123abc123');

        $this->assertSame(2, $calls);
        $this->assertNotNull($withoutPlugins->get('test.route.1'));
        $this->assertNotNull($withPlugins->get('test.route.2'));
        $this->assertNotNull($withPluginsAgain->get('test.route.2'));
        $this->assertFileExists($this->cacheDir . '/routes_admin_abc123abc123.php');
    }

    public function testWritingAVariantRemovesTheOtherVariantsOfThatContextOnly(): void
    {
        $loader = static function (): RouteCollection {
            $routes = new RouteCollection();
            $routes->add('test.route', new Route('/test'));

            return $routes;
        };

        $this->cacheManager->getRoutes('admin', $loader);
        $this->cacheManager->getRoutes('admin', $loader, 'aaaaaaaaaaaa');
        $this->cacheManager->getRoutes('admin-api', $loader, 'aaaaaaaaaaaa');
        $this->cacheManager->getRoutes('admin', $loader, 'bbbbbbbbbbbb');

        $this->assertFileDoesNotExist($this->cacheDir . '/routes_admin.php');
        $this->assertFileDoesNotExist($this->cacheDir . '/routes_admin_aaaaaaaaaaaa.php');
        $this->assertFileExists($this->cacheDir . '/routes_admin_bbbbbbbbbbbb.php');
        $this->assertFileExists($this->cacheDir . '/routes_admin-api_aaaaaaaaaaaa.php');

        // Back to the core routes only (every plugin deactivated): the plugin variant goes
        $this->cacheManager->getRoutes('admin', $loader);

        $this->assertFileExists($this->cacheDir . '/routes_admin.php');
        $this->assertFileDoesNotExist($this->cacheDir . '/routes_admin_bbbbbbbbbbbb.php');
    }

    public function testClearContextRemovesItsVariantsToo(): void
    {
        $loader = static fn(): RouteCollection => new RouteCollection();
        $this->cacheManager->getRoutes('admin', $loader, 'aaaaaaaaaaaa');
        $this->cacheManager->getRoutes('public', $loader, 'aaaaaaaaaaaa');

        $this->cacheManager->clearContext('admin');

        $this->assertFileDoesNotExist($this->cacheDir . '/routes_admin_aaaaaaaaaaaa.php');
        $this->assertFileExists($this->cacheDir . '/routes_public_aaaaaaaaaaaa.php');
    }

    public function testAVariantThatIsNotAHashIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cacheManager->getRoutes('admin', static fn(): RouteCollection => new RouteCollection(), '../evil');
    }

    public function testAVariantWithATrailingNewlineIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cacheManager->getRoutes('admin', static fn(): RouteCollection => new RouteCollection(), "abc\n");
    }

    /**
     * Runs the call the way the application does: Core\Error turns every PHP warning into an
     * ErrorException, so a warning of the cache manager would fail the request.
     */
    private function withWarningsAsExceptions(callable $call): mixed
    {
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $level, $file, $line);
        });

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    private static function oneRoute(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('test.route', new Route('/test'));

        return $routes;
    }

    public function testAnOtherVariantThatCannotBeRemovedDoesNotFailTheRequest(): void
    {
        // A directory where a variant file was (or a file another request removed a moment ago)
        mkdir($this->cacheDir . '/routes_admin_aaaaaaaaaaaa.php');

        $routes = $this->withWarningsAsExceptions(fn(): RouteCollection => $this->cacheManager->getRoutes(
            'admin',
            self::oneRoute(...),
            'bbbbbbbbbbbb',
        ));

        $this->assertNotNull($routes->get('test.route'));
        $this->assertFileExists($this->cacheDir . '/routes_admin_bbbbbbbbbbbb.php');
    }

    public function testAVariantFileRemovedBetweenTwoWritersDoesNotFailTheSecond(): void
    {
        $other = new RouteCacheManager($this->cacheDir, false);
        $this->cacheManager->getRoutes('admin', self::oneRoute(...), 'aaaaaaaaaaaa');
        // The first writer removes the variant the second one is about to remove as well
        $other->getRoutes('admin', self::oneRoute(...), 'bbbbbbbbbbbb');

        $routes = $this->withWarningsAsExceptions(fn(): RouteCollection => $this->cacheManager->getRoutes(
            'admin',
            self::oneRoute(...),
            'cccccccccccc',
        ));

        $this->assertNotNull($routes->get('test.route'));
        $this->assertSame(
            [$this->cacheDir . '/routes_admin_cccccccccccc.php'],
            glob($this->cacheDir . '/routes_admin*'),
        );
    }

    public function testACacheFileThatCannotBeReadOrReplacedMeansBuildingTheRoutes(): void
    {
        mkdir($this->cacheDir . '/routes_admin.php');
        $calls = 0;

        $loader = static function () use (&$calls): RouteCollection {
            $calls++;

            return self::oneRoute();
        };

        $routes = $this->withWarningsAsExceptions(fn(): RouteCollection => $this->cacheManager->getRoutes(
            'admin',
            $loader,
        ));

        $this->assertSame(1, $calls);
        $this->assertNotNull($routes->get('test.route'));
        $this->assertSame([$this->cacheDir . '/routes_admin.php'], glob($this->cacheDir . '/*'));
        $this->assertSame([], glob($this->cacheDir . '/*.tmp'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenCacheFiles(): iterable
    {
        yield 'syntax error' => ['<?php this is not { php'];
        yield 'torn file' => ["<?php\n\nuse Symfony\\Component\\Routing\\Route;\n\$routes = new Symfony\\Component\\Routing\\RouteCollection();\n\$routes->add('x', new Route("];
        yield 'wrong structure' => ['<?php return [\'test.route\' => \'/test\'];'];
        yield 'object of another class' => ['<?php return new \\stdClass();'];
        yield 'throws' => ['<?php throw new \\RuntimeException(\'broken cache\');'];
        yield 'empty file' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenCacheFiles')]
    public function testABrokenCacheFileMeansBuildingTheRoutesAndReplacingIt(string $contents): void
    {
        file_put_contents($this->cacheDir . '/routes_admin.php', $contents);
        $calls = 0;

        $loader = static function () use (&$calls): RouteCollection {
            $calls++;

            return self::oneRoute();
        };

        $routes = $this->withWarningsAsExceptions(fn(): RouteCollection => $this->cacheManager->getRoutes(
            'admin',
            $loader,
        ));

        $this->assertSame(1, $calls);
        $this->assertNotNull($routes->get('test.route'));
        $this->assertNotNull(new RouteCacheManager($this->cacheDir, false)->getRoutes(
            'admin',
            static fn(): RouteCollection => new RouteCollection(),
        )->get('test.route'));
    }

    public function testTheCacheIsWrittenAtomicallyWithoutLeavingTemporaryFiles(): void
    {
        $this->cacheManager->getRoutes('admin', self::oneRoute(...), 'aaaaaaaaaaaa');

        $this->assertSame([$this->cacheDir . '/routes_admin_aaaaaaaaaaaa.php'], glob($this->cacheDir . '/*'));
    }

    public function testACacheDirectoryThatCannotBeCreatedMeansNoCache(): void
    {
        $blocker = $this->cacheDir . '/blocker';
        file_put_contents($blocker, '');

        $routes = $this->withWarningsAsExceptions(static fn(): RouteCollection => new RouteCacheManager(
            $blocker . '/routes',
            false,
        )->getRoutes('admin', self::oneRoute(...)));

        $this->assertNotNull($routes->get('test.route'));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
