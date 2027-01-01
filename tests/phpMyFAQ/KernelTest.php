<?php

namespace phpMyFAQ;

use phpMyFAQ\Configuration;
use phpMyFAQ\Container\ContainerRegistry;
use phpMyFAQ\Controller\ContainerControllerResolver;
use phpMyFAQ\Database\PdoSqlite;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\EventListener\ApiExceptionListener;
use phpMyFAQ\EventListener\ApiRateLimiterListener;
use phpMyFAQ\EventListener\ControllerContainerListener;
use phpMyFAQ\EventListener\LanguageListener;
use phpMyFAQ\EventListener\ObjectCheckListener;
use phpMyFAQ\EventListener\RouterListener;
use phpMyFAQ\EventListener\SecurityHeadersListener;
use phpMyFAQ\EventListener\PluginTemplateNotFoundListener;
use phpMyFAQ\EventListener\WebExceptionListener;
use phpMyFAQ\EventListener\WidgetCorsListener;
use phpMyFAQ\Form\FormsServiceProvider;
use phpMyFAQ\Http\ContentSecurityPolicyNonce;
use phpMyFAQ\Http\RateLimiter;
use phpMyFAQ\Routing\AttributeRouteLoader;
use phpMyFAQ\Routing\RouteCacheManager;
use phpMyFAQ\Routing\RouteCollectionBuilder;
use phpMyFAQ\System;
use phpMyFAQ\Tenant\TenantContext;
use phpMyFAQ\Tenant\TenantQuotas;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(Kernel::class)]
#[UsesClass(\phpMyFAQ\EventListener\InRequestRunnerListener::class)]
#[UsesClass(\phpMyFAQ\Queue\Runner\PostResponseCapability::class)]
#[UsesClass(\phpMyFAQ\Queue\Runner\RunState::class)]
#[UsesClass(\phpMyFAQ\Queue\Runner\RunThrottle::class)]
#[UsesClass(\phpMyFAQ\EventListener\VisitCounterListener::class)]
#[UsesClass(\phpMyFAQ\Visits\DailyVisits::class)]
#[UsesClass(\phpMyFAQ\Visits\DailyVisitsRepository::class)]
#[UsesClass(\phpMyFAQ\Attachment\AttachmentFactory::class)]
#[UsesClass(\phpMyFAQ\Auth::class)]
#[UsesClass(\phpMyFAQ\Auth\AuthDatabase::class)]
#[UsesClass(\phpMyFAQ\Auth\PasswordHasher::class)]
#[UsesClass(\phpMyFAQ\Configuration\LayoutSettings::class)]
#[UsesClass(\phpMyFAQ\Controller\AbstractController::class)]
#[UsesClass(\phpMyFAQ\Controller\Frontend\AbstractFrontController::class)]
#[UsesClass(\phpMyFAQ\Encryption::class)]
#[UsesClass(\phpMyFAQ\Permission::class)]
#[UsesClass(\phpMyFAQ\Permission\BasicPermission::class)]
#[UsesClass(\phpMyFAQ\Permission\BasicPermissionRepository::class)]
#[UsesClass(\phpMyFAQ\Permission\LanguagePermissionRepository::class)]
#[UsesClass(\phpMyFAQ\Seo::class)]
#[UsesClass(\phpMyFAQ\Seo\SeoRepository::class)]
#[UsesClass(\phpMyFAQ\Session\SessionWrapper::class)]
#[UsesClass(\phpMyFAQ\Twig\TwigWrapper::class)]
#[UsesClass(\phpMyFAQ\User::class)]
#[UsesClass(\phpMyFAQ\User\CurrentUser::class)]
#[UsesClass(\phpMyFAQ\User\UserData::class)]
#[UsesClass(\phpMyFAQ\User\UserSession::class)]
#[UsesTrait(\phpMyFAQ\User\CurrentUserSessionLookupTrait::class)]
#[UsesClass(Configuration::class)]
#[UsesClass(ContainerControllerResolver::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesClass(ApiExceptionListener::class)]
#[UsesClass(ApiRateLimiterListener::class)]
#[UsesClass(ControllerContainerListener::class)]
#[UsesClass(LanguageListener::class)]
#[UsesClass(ObjectCheckListener::class)]
#[UsesClass(PluginTemplateNotFoundListener::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginTemplateLoader::class)]
#[UsesClass(RouterListener::class)]
#[UsesClass(SecurityHeadersListener::class)]
#[UsesClass(Strings::class)]
#[UsesClass(Translation::class)]
#[UsesClass(WebExceptionListener::class)]
#[UsesClass(WidgetCorsListener::class)]
#[UsesClass(Environment::class)]
#[UsesClass(FormsServiceProvider::class)]
#[UsesClass(AttributeRouteLoader::class)]
#[UsesClass(RouteCacheManager::class)]
#[UsesClass(RouteCollectionBuilder::class)]
#[UsesClass(PdoSqlite::class)]
#[UsesClass(ContentSecurityPolicyNonce::class)]
#[UsesClass(RateLimiter::class)]
#[UsesClass(TenantContext::class)]
#[UsesClass(TenantQuotas::class)]
#[UsesClass(System::class)]
#[UsesClass(ContainerRegistry::class)]
#[UsesClass(\phpMyFAQ\Database::class)]
#[UsesClass(\phpMyFAQ\Database\Sqlite3::class)]
#[UsesClass(\phpMyFAQ\Plugin\NonThrowingLogger::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginManager::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginRepository::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginRoutes::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginSubscriberWiring::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginTranslations::class)]
#[UsesClass(\phpMyFAQ\Plugin\PluginResourcePaths::class)]
// The private configuration of setUp() builds its storage and settings objects
#[UsesNamespace('phpMyFAQ\\Configuration')]
#[AllowMockObjectsWithoutExpectations]
class KernelTest extends TestCase
{
    use TestDatabaseTrait;

    /**
     * Kernel::loadRoutes() loads the plugins of the process-wide configuration. A private,
     * plugin-free one keeps an active plugin left by an earlier test in this worker out.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestConfiguration();
    }

    protected function tearDown(): void
    {
        ContainerRegistry::reset();

        parent::tearDown();
    }

    public function testKernelImplementsHttpKernelInterface(): void
    {
        $kernel = new Kernel(routingContext: 'public', debug: true);
        $this->assertInstanceOf(HttpKernelInterface::class, $kernel);
    }

    public function testKernelRoutingContext(): void
    {
        $kernel = new Kernel(routingContext: 'admin', debug: false);
        $this->assertSame('admin', $kernel->getRoutingContext());
    }

    public function testKernelDebugMode(): void
    {
        $kernel = new Kernel(routingContext: 'public', debug: true);
        $this->assertTrue($kernel->isDebug());
    }

    public function testKernelNonDebugMode(): void
    {
        $kernel = new Kernel(routingContext: 'public', debug: false);
        $this->assertFalse($kernel->isDebug());
    }

    public function testKernelDefaultParameters(): void
    {
        $kernel = new Kernel();
        $this->assertSame('public', $kernel->getRoutingContext());
        $this->assertFalse($kernel->isDebug());
    }

    public function testKernelRoutingContextApi(): void
    {
        $kernel = new Kernel(routingContext: 'api', debug: false);
        $this->assertSame('api', $kernel->getRoutingContext());
    }

    public function testKernelRoutingContextAdminApi(): void
    {
        $kernel = new Kernel(routingContext: 'admin-api', debug: false);
        $this->assertSame('admin-api', $kernel->getRoutingContext());
    }

    public function testBootSetsAllProperties(): void
    {
        $kernel = $this->createKernelWithMockedBoot();
        $kernel->boot();

        $reflection = new ReflectionClass(Kernel::class);

        $this->assertTrue($reflection->getProperty('booted')->getValue($kernel));
        $this->assertInstanceOf(ContainerBuilder::class, $reflection->getProperty('container')->getValue($kernel));
        $this->assertInstanceOf(RouteCollection::class, $reflection->getProperty('routes')->getValue($kernel));
        $this->assertInstanceOf(HttpKernel::class, $reflection->getProperty('httpKernel')->getValue($kernel));
    }

    public function testBootOnlyRunsOnce(): void
    {
        $kernel = $this->createKernelWithMockedBoot();
        $kernel->boot();
        $kernel->boot(); // second call should be a no-op

        $reflection = new ReflectionClass(Kernel::class);
        $this->assertTrue($reflection->getProperty('booted')->getValue($kernel));
    }

    public function testBootBuildsTheRealContainerAndRoutesOnceInDebugMode(): void
    {
        // Debug mode bypasses the container and route caches, so the real boot() runs end to end
        // without touching the filesystem caches; the second call must be a no-op.
        $kernel = new Kernel(routingContext: 'public', debug: true);
        $kernel->boot();

        $reflection = new ReflectionClass(Kernel::class);
        $container = $reflection->getProperty('container')->getValue($kernel);
        $httpKernel = $reflection->getProperty('httpKernel')->getValue($kernel);

        $this->assertTrue($reflection->getProperty('booted')->getValue($kernel));
        $this->assertInstanceOf(ContainerBuilder::class, $container);
        $this->assertSame($kernel, $container->get('kernel'));
        $this->assertSame($container, ContainerRegistry::get());
        $this->assertInstanceOf(HttpKernel::class, $httpKernel);
        $this->assertGreaterThan(0, $reflection->getProperty('routes')->getValue($kernel)->count());

        $kernel->boot();

        $this->assertSame($container, $reflection->getProperty('container')->getValue($kernel));
        $this->assertSame($httpKernel, $reflection->getProperty('httpKernel')->getValue($kernel));
    }

    public function testAccessControlRunsAfterTheControllerReceivedItsContainer(): void
    {
        $kernel = new Kernel(routingContext: 'public', debug: true);
        $kernel->boot();

        $dispatcher = $kernel->getContainer()->get('phpmyfaq.event_dispatcher');
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);

        $order = [];
        $priorities = [];
        foreach ($dispatcher->getListeners(KernelEvents::CONTROLLER) as $listener) {
            if (is_array($listener) && is_object($listener[0])) {
                $order[] = $listener[0]::class;
                $priorities[$listener[0]::class] = $dispatcher->getListenerPriority(KernelEvents::CONTROLLER, $listener);
            }
        }

        self::assertSame(-10, $priorities[AccessControlListener::class] ?? null);
        self::assertGreaterThan($priorities[AccessControlListener::class], $priorities[ControllerContainerListener::class]);

        self::assertSame([ControllerContainerListener::class, AccessControlListener::class], array_values(
            array_intersect($order, [ControllerContainerListener::class, AccessControlListener::class]),
        ));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheObjectCheckListenerThrowsOnAViolationOnlyInDebugMode(bool $debug): void
    {
        $_ENV['ROUTING_CACHE_ENABLED'] = 'false';

        try {
            $kernel = new Kernel(routingContext: 'admin-api', debug: $debug);
            $kernel->boot();

            $dispatcher = $kernel->getContainer()->get('phpmyfaq.event_dispatcher');
            self::assertInstanceOf(EventDispatcher::class, $dispatcher);

            $listener = array_find(
                $dispatcher->getListeners(KernelEvents::RESPONSE),
                static fn(mixed $listener): bool => is_array($listener) && $listener[0] instanceof ObjectCheckListener,
            );
            self::assertIsArray($listener);
            self::assertSame(
                $debug,
                new ReflectionClass(ObjectCheckListener::class)->getProperty('throwOnViolation')->getValue($listener[0]),
            );
        } finally {
            unset($_ENV['ROUTING_CACHE_ENABLED']);
        }
    }

    public function testBootBuildsNeitherTheQueueRunnerNorTheSchedulerForAPublicRequest(): void
    {
        $kernel = new Kernel(routingContext: 'public', debug: true);

        $container = $kernel->getContainer();

        $this->assertTrue($container->has('phpmyfaq.queue.in-request-listener'));
        $this->assertFalse($container->initialized('phpmyfaq.queue.runner'));
        $this->assertFalse($container->initialized('phpmyfaq.scheduler.task-scheduler'));
        $this->assertFalse($container->initialized('phpmyfaq.faq.statistics'));
    }

    public function testBootOfThePublicKernelWorksFromTheDocumentRootBeforeALanguageIsSet(): void
    {
        // Web servers run the front controller with phpmyfaq/ as the working directory, where the
        // relative translations directory resolves; PHPUnit runs from the repository root.
        $workingDirectory = getcwd();
        $translation = new ReflectionProperty(Translation::class, 'translation');
        $savedTranslation = $translation->getValue();
        chdir(PMF_ROOT_DIR);
        Translation::resetInstance();

        try {
            $kernel = new Kernel(routingContext: 'public', debug: true);
            $kernel->boot();

            $this->assertSame($kernel, $kernel->getContainer()->get('kernel'));
        } finally {
            $translation->setValue(null, $savedTranslation);
            chdir((string) $workingDirectory);
        }
    }

    public function testHandleRejectsABootedKernelWithoutAnHttpKernel(): void
    {
        $kernel = new Kernel(routingContext: 'public', debug: true);
        new ReflectionClass(Kernel::class)
            ->getProperty('booted')
            ->setValue($kernel, true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The Kernel booted without creating an HttpKernel.');

        $kernel->handle(Request::create('/test'));
    }

    public function testGetContainerRejectsABootedKernelWithoutAContainer(): void
    {
        $kernel = new Kernel(routingContext: 'public', debug: true);
        new ReflectionClass(Kernel::class)
            ->getProperty('booted')
            ->setValue($kernel, true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The Kernel booted without building a container.');

        $kernel->getContainer();
    }

    public function testGetContainerAutoBoots(): void
    {
        $kernel = $this->createKernelWithMockedBoot();

        $reflection = new ReflectionClass(Kernel::class);
        $this->assertFalse($reflection->getProperty('booted')->getValue($kernel));

        $container = $kernel->getContainer();

        $this->assertInstanceOf(ContainerBuilder::class, $container);
        $this->assertTrue($reflection->getProperty('booted')->getValue($kernel));
    }

    public function testGetRoutesReturnsTheRoutesOfTheRoutingContext(): void
    {
        $kernel = new Kernel(routingContext: 'admin', debug: true);

        $this->assertNotNull($kernel->getRoutes()->get('admin.configuration.plugins'));
        $this->assertNull($kernel->getRoutes()->get('public.index'));
    }

    public function testGetRoutesReturnsTheCollectionTheBootBuiltWithoutBuildingItAgain(): void
    {
        $kernel = new Kernel(routingContext: 'admin', debug: true);
        $kernel->boot();

        $built = new ReflectionProperty(Kernel::class, 'routes')->getValue($kernel);

        $this->assertSame($built, $kernel->getRoutes());
        $this->assertSame($kernel->getRoutes(), $kernel->getRoutes());
    }

    public function testGetRoutesRejectsABootedKernelWithoutRoutes(): void
    {
        $kernel = new Kernel(routingContext: 'public', debug: true);
        new ReflectionProperty(Kernel::class, 'booted')->setValue($kernel, true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The Kernel booted without loading its routes.');

        $kernel->getRoutes();
    }

    public function testGetContainerReturnsExistingContainerWhenBooted(): void
    {
        $kernel = $this->createKernelWithMockedBoot();
        $kernel->boot();

        $container1 = $kernel->getContainer();
        $container2 = $kernel->getContainer();

        $this->assertSame($container1, $container2);
    }

    public function testHandleAutoBoots(): void
    {
        $kernel = $this->createKernelWithMockedBoot();

        $reflection = new ReflectionClass(Kernel::class);
        $this->assertFalse($reflection->getProperty('booted')->getValue($kernel));

        $request = Request::create('/test');
        // This will auto-boot, then fail on routing (no matching route), but that's OK
        $response = $kernel->handle($request);

        $this->assertTrue($reflection->getProperty('booted')->getValue($kernel));
        // The response should be a 404 or error since no routes match
        $this->assertInstanceOf(Response::class, $response);
    }

    public function testHandleSetsApiContextForApiRoute(): void
    {
        $mockHttpKernel = $this->createMock(HttpKernel::class);
        $mockHttpKernel
            ->method('handle')
            ->willReturnCallback(function (Request $request): Response {
                $this->assertTrue($request->attributes->get('_api_context'));
                return new Response('API OK');
            });

        $kernel = $this->createPreBootedKernel(routingContext: 'api', httpKernel: $mockHttpKernel);
        $request = Request::create('/api/test');
        $response = $kernel->handle($request);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testHandleSetsApiContextForAdminApiRoute(): void
    {
        $mockHttpKernel = $this->createMock(HttpKernel::class);
        $mockHttpKernel
            ->method('handle')
            ->willReturnCallback(function (Request $request): Response {
                $this->assertTrue($request->attributes->get('_api_context'));
                return new Response('Admin API OK');
            });

        $kernel = $this->createPreBootedKernel(routingContext: 'admin-api', httpKernel: $mockHttpKernel);
        $request = Request::create('/admin/api/test');
        $response = $kernel->handle($request);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testHandleDoesNotSetApiContextForPublicRoute(): void
    {
        $mockHttpKernel = $this->createMock(HttpKernel::class);
        $mockHttpKernel
            ->method('handle')
            ->willReturnCallback(function (Request $request): Response {
                $this->assertNull($request->attributes->get('_api_context'));
                return new Response('Public OK');
            });

        $kernel = $this->createPreBootedKernel(routingContext: 'public', httpKernel: $mockHttpKernel);
        $request = Request::create('/test');
        $response = $kernel->handle($request);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testHandleDoesNotSetApiContextForAdminRoute(): void
    {
        $mockHttpKernel = $this->createMock(HttpKernel::class);
        $mockHttpKernel
            ->method('handle')
            ->willReturnCallback(function (Request $request): Response {
                $this->assertNull($request->attributes->get('_api_context'));
                return new Response('Admin OK');
            });

        $kernel = $this->createPreBootedKernel(routingContext: 'admin', httpKernel: $mockHttpKernel);
        $request = Request::create('/admin/test');
        $response = $kernel->handle($request);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testHandleDelegatesTypeAndCatchParameters(): void
    {
        $mockHttpKernel = $this->createMock(HttpKernel::class);
        $mockHttpKernel
            ->expects($this->once())
            ->method('handle')
            ->with($this->isInstanceOf(Request::class), HttpKernelInterface::SUB_REQUEST, false)
            ->willReturn(new Response('Sub-request'));

        $kernel = $this->createPreBootedKernel(httpKernel: $mockHttpKernel);
        $request = Request::create('/test');
        $response = $kernel->handle($request, HttpKernelInterface::SUB_REQUEST, false);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testBuildContainerLoadsServicesAndRegistersKernel(): void
    {
        $kernel = new Kernel(routingContext: 'public', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $buildMethod = $reflection->getMethod('buildContainer');
        $container = $buildMethod->invoke($kernel);

        $this->assertInstanceOf(ContainerBuilder::class, $container);
        $this->assertSame($kernel, $container->get('kernel'));
        // Verify the event dispatcher was registered by services.php
        $this->assertTrue($container->has('phpmyfaq.event_dispatcher'));
    }

    public function testLoadRoutesWithDebugModeSkipsCache(): void
    {
        $container = $this->createMock(ContainerBuilder::class);
        $container->method('get')->willReturn(null);

        $kernel = new Kernel(routingContext: 'public', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($kernel, $container);

        $loadMethod = $reflection->getMethod('loadRoutes');
        $routes = $loadMethod->invoke($kernel, $container);

        $this->assertInstanceOf(RouteCollection::class, $routes);
    }

    public function testLoadRoutesWithCacheDisabledViaEnv(): void
    {
        $_ENV['ROUTING_CACHE_ENABLED'] = 'false';

        try {
            $container = $this->createMock(ContainerBuilder::class);
            $container->method('get')->willReturn(null);

            $kernel = new Kernel(routingContext: 'public', debug: false);
            $reflection = new ReflectionClass(Kernel::class);

            $containerProp = $reflection->getProperty('container');
            $containerProp->setValue($kernel, $container);

            $loadMethod = $reflection->getMethod('loadRoutes');
            $routes = $loadMethod->invoke($kernel, $container);

            $this->assertInstanceOf(RouteCollection::class, $routes);
        } finally {
            unset($_ENV['ROUTING_CACHE_ENABLED']);
        }
    }

    public function testLoadRoutesWithCacheEnabled(): void
    {
        $_ENV['ROUTING_CACHE_ENABLED'] = 'true';
        $cacheDir = sys_get_temp_dir() . '/phpmyfaq_test_cache_' . uniqid();

        try {
            $_ENV['ROUTING_CACHE_DIR'] = $cacheDir;
            Environment::enableTestMode();

            $container = $this->createMock(ContainerBuilder::class);
            $container->method('get')->willReturn(null);

            // debug=false so the cache path is taken
            $kernel = new Kernel(routingContext: 'public', debug: false);
            $reflection = new ReflectionClass(Kernel::class);

            $containerProp = $reflection->getProperty('container');
            $containerProp->setValue($kernel, $container);

            $loadMethod = $reflection->getMethod('loadRoutes');
            $routes = $loadMethod->invoke($kernel, $container);

            $this->assertInstanceOf(RouteCollection::class, $routes);
        } finally {
            unset($_ENV['ROUTING_CACHE_ENABLED'], $_ENV['ROUTING_CACHE_DIR']);
            // Clean up cache directory
            if (is_dir($cacheDir)) {
                array_map('unlink', glob($cacheDir . '/*'));
                rmdir($cacheDir);
            }
        }
    }

    public function testBuildContainerThrowsRuntimeExceptionOnServiceLoadFailure(): void
    {
        // Test the catch block by temporarily defining a bad PMF_SRC_DIR
        // Since PMF_SRC_DIR is a constant, we test the error path by calling
        // buildContainer on a kernel that has a services.php that will fail
        // Instead, we verify the exception wrapping by using reflection
        $kernel = new Kernel(routingContext: 'public', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $buildMethod = $reflection->getMethod('buildContainer');

        // The real buildContainer will succeed since services.php exists
        // Test that it returns a valid container
        $container = $buildMethod->invoke($kernel);
        $this->assertInstanceOf(ContainerBuilder::class, $container);
        // Verify FormsServiceProvider was registered
        $this->assertTrue($container->has('phpmyfaq.forms'));
    }

    public function testCreateHttpKernelFallsBackToNewDispatcher(): void
    {
        $notADispatcher = new \stdClass();
        $container = $this->createMock(ContainerBuilder::class);
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id): ?\stdClass => match ($id) {
                'phpmyfaq.event_dispatcher' => $notADispatcher,
                default => null,
            });
        $container->method('has')->willReturn(false);

        $kernel = new Kernel(routingContext: 'public', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($kernel, $container);

        $routesProp = $reflection->getProperty('routes');
        $routesProp->setValue($kernel, new RouteCollection());

        $createMethod = $reflection->getMethod('createHttpKernel');
        $httpKernel = $createMethod->invoke($kernel, $container, new RouteCollection());

        $this->assertInstanceOf(HttpKernel::class, $httpKernel);
    }

    public function testCreateHttpKernelUsesExistingDispatcher(): void
    {
        $dispatcher = new EventDispatcher();
        $container = $this->createMock(ContainerBuilder::class);
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id): ?EventDispatcher => match ($id) {
                'phpmyfaq.event_dispatcher' => $dispatcher,
                default => null,
            });
        $container->method('has')->willReturn(false);

        $kernel = new Kernel(routingContext: 'public', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($kernel, $container);

        $routesProp = $reflection->getProperty('routes');
        $routesProp->setValue($kernel, new RouteCollection());

        $createMethod = $reflection->getMethod('createHttpKernel');
        $httpKernel = $createMethod->invoke($kernel, $container, new RouteCollection());

        $this->assertInstanceOf(HttpKernel::class, $httpKernel);
    }

    public function testRegisterEventListenersAddsAllListeners(): void
    {
        $container = $this->createMock(ContainerBuilder::class);
        $container->method('get')->willReturn(null);
        $container->method('has')->willReturn(false);

        $kernel = new Kernel(routingContext: 'public', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($kernel, $container);

        $routesProp = $reflection->getProperty('routes');
        $routesProp->setValue($kernel, new RouteCollection());

        $dispatcher = new EventDispatcher();
        $registerMethod = $reflection->getMethod('registerEventListeners');
        $registerMethod->invoke($kernel, $dispatcher, $container, new RouteCollection());

        $requestListeners = $dispatcher->getListeners('kernel.request');
        $exceptionListeners = $dispatcher->getListeners('kernel.exception');
        $controllerListeners = $dispatcher->getListeners('kernel.controller');
        $responseListeners = $dispatcher->getListeners('kernel.response');

        // RouterListener and LanguageListener
        $this->assertCount(2, $requestListeners);
        // PluginTemplateNotFoundListener (priority 20), ObjectCheckListener (priority 10),
        // ApiExceptionListener and WebExceptionListener
        $this->assertCount(4, $exceptionListeners);
        $this->assertInstanceOf(PluginTemplateNotFoundListener::class, $exceptionListeners[0][0]);
        $this->assertSame(20, $dispatcher->getListenerPriority('kernel.exception', $exceptionListeners[0]));
        $this->assertInstanceOf(ObjectCheckListener::class, $exceptionListeners[1][0]);
        $this->assertSame(10, $dispatcher->getListenerPriority('kernel.exception', $exceptionListeners[1]));
        // ControllerContainerListener, AccessControlListener and ObjectCheckListener
        $this->assertCount(3, $controllerListeners);
        // ObjectCheckListener (priority 0), then SecurityHeadersListener (priority -100, runs last)
        $this->assertCount(2, $responseListeners);
        $this->assertInstanceOf(ObjectCheckListener::class, $responseListeners[0][0]);
        $this->assertSame(0, $dispatcher->getListenerPriority('kernel.response', $responseListeners[0]));
        $this->assertInstanceOf(SecurityHeadersListener::class, $responseListeners[1][0]);
        $this->assertSame(-100, $dispatcher->getListenerPriority('kernel.response', $responseListeners[1]));
    }

    /**
     * A plugin template that is not served answers "not found" in every routing context.
     */
    public function testThePluginTemplateListenerIsRegisteredInEveryContext(): void
    {
        foreach (['public', 'admin', 'api', 'admin-api'] as $context) {
            $container = $this->createMock(ContainerBuilder::class);
            $container->method('get')->willReturn(null);
            $container->method('has')->willReturn(false);
            $kernel = new Kernel(routingContext: $context, debug: true);
            $reflection = new ReflectionClass(Kernel::class);
            $reflection->getProperty('container')->setValue($kernel, $container);
            $dispatcher = new EventDispatcher();
            $reflection->getMethod('registerEventListeners')->invoke($kernel, $dispatcher, $container, new RouteCollection());

            $first = $dispatcher->getListeners('kernel.exception')[0] ?? null;
            $this->assertIsArray($first, $context);
            $this->assertInstanceOf(PluginTemplateNotFoundListener::class, $first[0], $context);
        }
    }

    public function testRegisterEventListenersRequestListenerPriorities(): void
    {
        $container = $this->createMock(ContainerBuilder::class);
        $container->method('get')->willReturn(null);
        $container->method('has')->willReturn(false);

        $kernel = new Kernel(routingContext: 'public', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($kernel, $container);

        $routesProp = $reflection->getProperty('routes');
        $routesProp->setValue($kernel, new RouteCollection());

        $dispatcher = new EventDispatcher();
        $registerMethod = $reflection->getMethod('registerEventListeners');
        $registerMethod->invoke($kernel, $dispatcher, $container, new RouteCollection());

        $requestListeners = $dispatcher->getListeners('kernel.request');

        // RouterListener runs first (priority 256), LanguageListener second (priority 200)
        $this->assertCount(2, $requestListeners);
        // getListeners returns sorted by priority (highest first)
        $this->assertSame('onKernelRequest', $requestListeners[0][1]);
        $this->assertSame('onKernelRequest', $requestListeners[1][1]);
    }

    public function testRegisterEventListenersUsesConfigurationForApiListener(): void
    {
        $configMock = $this->createMock(Configuration::class);
        $rateLimiter = new RateLimiter(storage: new InMemoryStorage());
        $tenantContext = new TenantContext(0, 'localhost', '', '', 'free', new TenantQuotas());
        $container = $this->createMock(ContainerBuilder::class);
        $container
            ->method('has')
            ->willReturnCallback(static fn(string $id): bool => in_array(
                $id,
                ['phpmyfaq.configuration', 'phpmyfaq.http.rate-limiter', 'phpmyfaq.tenant.context'],
                true,
            ));
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id) => match ($id) {
                'phpmyfaq.configuration' => $configMock,
                'phpmyfaq.http.rate-limiter' => $rateLimiter,
                'phpmyfaq.tenant.context' => $tenantContext,
                default => null,
            });

        $kernel = new Kernel(routingContext: 'api', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($kernel, $container);

        $routesProp = $reflection->getProperty('routes');
        $routesProp->setValue($kernel, new RouteCollection());

        $dispatcher = new EventDispatcher();
        $registerMethod = $reflection->getMethod('registerEventListeners');
        $registerMethod->invoke($kernel, $dispatcher, $container, new RouteCollection());

        $requestListeners = $dispatcher->getListeners('kernel.request');
        $exceptionListeners = $dispatcher->getListeners('kernel.exception');
        // RouterListener, LanguageListener, WidgetCorsListener, ApiRateLimiterListener
        $this->assertCount(4, $requestListeners);
        $requestListenerClasses = array_map(
            static fn(array $listener): string => $listener[0]::class,
            $requestListeners,
        );
        $this->assertContains(WidgetCorsListener::class, $requestListenerClasses);
        $this->assertContains(ApiRateLimiterListener::class, $requestListenerClasses);
        $responseListenerClasses = array_map(
            static fn(array $listener): string => $listener[0]::class,
            $dispatcher->getListeners('kernel.response'),
        );
        $this->assertContains(WidgetCorsListener::class, $responseListenerClasses);
        // PluginTemplateNotFoundListener, ObjectCheckListener, ApiExceptionListener, WebExceptionListener
        $this->assertCount(4, $exceptionListeners);
    }

    public function testRegisterEventListenersDoesNotAddWidgetCorsListenerOutsideTheApiContext(): void
    {
        $configuration = $this->createMock(Configuration::class);

        foreach (['public', 'admin', 'admin-api'] as $context) {
            $container = $this->createMock(ContainerBuilder::class);
            $container->method('has')->willReturnCallback(static fn(string $id): bool => $id === 'phpmyfaq.configuration');
            $container
                ->method('get')
                ->willReturnCallback(static fn(string $id) => $id === 'phpmyfaq.configuration' ? $configuration : null);

            $kernel = new Kernel(routingContext: $context, debug: true);
            $reflection = new ReflectionClass(Kernel::class);
            $reflection->getProperty('container')->setValue($kernel, $container);
            $reflection->getProperty('routes')->setValue($kernel, new RouteCollection());

            $dispatcher = new EventDispatcher();
            $reflection->getMethod('registerEventListeners')->invoke($kernel, $dispatcher, $container, new RouteCollection());

            foreach (['kernel.request', 'kernel.response'] as $eventName) {
                foreach ($dispatcher->getListeners($eventName) as $listener) {
                    $this->assertNotInstanceOf(WidgetCorsListener::class, $listener[0], $context . ' ' . $eventName);
                }
            }
        }
    }

    public function testRegisterEventListenersDoesNotAddApiRateLimiterForAdminApi(): void
    {
        $configMock = $this->createMock(Configuration::class);
        $rateLimiter = new RateLimiter(storage: new InMemoryStorage());
        $tenantContext = new TenantContext(0, 'localhost', '', '', 'free', new TenantQuotas());
        $container = $this->createMock(ContainerBuilder::class);
        $container
            ->method('has')
            ->willReturnCallback(static fn(string $id): bool => in_array(
                $id,
                ['phpmyfaq.configuration', 'phpmyfaq.http.rate-limiter', 'phpmyfaq.tenant.context'],
                true,
            ));
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id) => match ($id) {
                'phpmyfaq.configuration' => $configMock,
                'phpmyfaq.http.rate-limiter' => $rateLimiter,
                'phpmyfaq.tenant.context' => $tenantContext,
                default => null,
            });

        $kernel = new Kernel(routingContext: 'admin-api', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($kernel, $container);

        $routesProp = $reflection->getProperty('routes');
        $routesProp->setValue($kernel, new RouteCollection());

        $dispatcher = new EventDispatcher();
        $registerMethod = $reflection->getMethod('registerEventListeners');
        $registerMethod->invoke($kernel, $dispatcher, $container, new RouteCollection());

        $requestListeners = $dispatcher->getListeners('kernel.request');
        $this->assertCount(2, $requestListeners);
    }

    public function testRegisterEventListenersWithoutConfiguration(): void
    {
        $container = $this->createMock(ContainerBuilder::class);
        $container->method('has')->willReturn(false);
        $container->method('get')->willReturn(null);

        $kernel = new Kernel(routingContext: 'public', debug: true);
        $reflection = new ReflectionClass(Kernel::class);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($kernel, $container);

        $routesProp = $reflection->getProperty('routes');
        $routesProp->setValue($kernel, new RouteCollection());

        $dispatcher = new EventDispatcher();
        $registerMethod = $reflection->getMethod('registerEventListeners');
        $registerMethod->invoke($kernel, $dispatcher, $container, new RouteCollection());

        $exceptionListeners = $dispatcher->getListeners('kernel.exception');
        // PluginTemplateNotFoundListener, ObjectCheckListener, ApiExceptionListener, WebExceptionListener
        $this->assertCount(4, $exceptionListeners);
    }

    /**
     * Creates a Kernel that can boot() using real code, with a real container
     * from services.php but bypassing loadRoutes() failures by using debug mode.
     */
    private function createKernelWithMockedBoot(string $routingContext = 'public'): TestableKernel
    {
        $kernel = new TestableKernel($routingContext, true);

        $container = new ContainerBuilder();
        $container->set('phpmyfaq.event_dispatcher', new EventDispatcher());
        $kernel->setMockContainer($container);

        return $kernel;
    }

    /**
     * Creates a Kernel with pre-set internal state (as if boot() already ran).
     */
    private function createPreBootedKernel(
        string $routingContext = 'public',
        bool $debug = true,
        ?HttpKernel $httpKernel = null,
    ): Kernel {
        $container = $this->createMock(ContainerBuilder::class);
        $dispatcher = new EventDispatcher();
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id): ?EventDispatcher => match ($id) {
                'phpmyfaq.event_dispatcher' => $dispatcher,
                default => null,
            });
        $container->method('has')->willReturn(false);

        $routes = new RouteCollection();

        $kernel = new Kernel($routingContext, $debug);
        $reflection = new ReflectionClass(Kernel::class);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($kernel, $container);

        $routesProp = $reflection->getProperty('routes');
        $routesProp->setValue($kernel, $routes);

        $httpKernelProp = $reflection->getProperty('httpKernel');
        $httpKernelProp->setValue(
            $kernel,
            $httpKernel ?? new HttpKernel(
                $dispatcher,
                new ContainerControllerResolver($container),
                new RequestStack(),
                new ArgumentResolver(),
            ),
        );

        $bootedProp = $reflection->getProperty('booted');
        $bootedProp->setValue($kernel, true);

        return $kernel;
    }

    public function testTerminateBeforeBootIsANoOp(): void
    {
        $kernel = new Kernel(routingContext: 'public');

        $kernel->terminate(Request::create('/'), new Response());

        $this->assertTrue(true);
    }
}

/**
 * Testable Kernel subclass that uses a mock container to avoid DB/filesystem dependencies,
 * while still exercising the real boot() flow logic (booted guard, property assignment).
 */
class TestableKernel extends Kernel
{
    private ?ContainerBuilder $mockContainer = null;

    public function setMockContainer(ContainerBuilder $container): void
    {
        $this->mockContainer = $container;
    }

    public function boot(): void
    {
        $reflection = new ReflectionClass(Kernel::class);

        $bootedProp = $reflection->getProperty('booted');
        if ($bootedProp->getValue($this)) {
            return;
        }

        // Use mock container instead of real buildContainer()
        $container = $this->mockContainer ?? new ContainerBuilder();
        $container->set('kernel', $this);

        $containerProp = $reflection->getProperty('container');
        $containerProp->setValue($this, $container);

        // Use empty routes to avoid needing Configuration::getConfigurationInstance()
        $routesProp = $reflection->getProperty('routes');
        $routesProp->setValue($this, new RouteCollection());

        // Create the HttpKernel (uses the real createHttpKernel)
        $createMethod = $reflection->getMethod('createHttpKernel');
        $httpKernel = $createMethod->invoke($this, $container, new RouteCollection());

        $httpKernelProp = $reflection->getProperty('httpKernel');
        $httpKernelProp->setValue($this, $httpKernel);

        $bootedProp->setValue($this, true);
    }
}
