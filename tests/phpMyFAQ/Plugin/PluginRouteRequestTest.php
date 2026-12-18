<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\ContainerControllerResolver;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\EventListener\ApiExceptionListener;
use phpMyFAQ\EventListener\ControllerContainerListener;
use phpMyFAQ\EventListener\RouterListener;
use phpMyFAQ\EventListener\WebExceptionListener;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Routing\AttributeRouteLoader;
use phpMyFAQ\Routing\RouteCollectionBuilder;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\User;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Requests to plugin routes through the listeners the Kernel registers (router, controller
 * container, access control, exception listeners), with the real permission system on a private
 * database copy: a plugin right is checked by its name in faqright like a core right.
 */
#[CoversClass(PluginRoutes::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginRouteRequestTest extends TestCase
{
    use TestDatabaseTrait;

    private const string FIXTURE = __DIR__ . '/Fixtures/RoutedPlugin';

    private const string RIGHT = 'plugin.routed-plugin.manage';

    private Configuration $configuration;

    private BasicPermission $permission;

    private int $userId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->permission = new BasicPermission($this->configuration);
        $user = new User($this->configuration);
        self::assertTrue($user->createUser('plugin-route-user', 'a-long-enough-password'));
        self::assertTrue($user->setStatus('active'));
        $this->userId = $user->getUserId();
    }

    protected function tearDown(): void
    {
        PluginLoader::reset();

        parent::tearDown();
    }

    private function request(RouteContext $context, string $path, ?int $userId): Response
    {
        $manifest = PluginManifest::fromFile(self::FIXTURE . '/plugin.json');
        $loaded = new PluginLoader($this->configuration, new NullLogger())->load($manifest);
        $pluginRoutes = new PluginRoutes(new AttributeRouteLoader(), new NullLogger())->collect([
            $manifest->name => $loaded->registrations,
        ], $context);
        $routes = new RouteCollectionBuilder($pluginRoutes)->build($context->value);

        $container = new Container();
        $container->set('phpmyfaq.configuration', $this->configuration);
        $container->set('phpmyfaq.user.current_user', $this->user($userId));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, [new RouterListener($routes), 'onKernelRequest'], 256);
        $dispatcher->addListener(
            KernelEvents::EXCEPTION,
            [new ApiExceptionListener($this->configuration), 'onKernelException'],
            0,
        );
        $dispatcher->addListener(
            KernelEvents::EXCEPTION,
            [new WebExceptionListener($container), 'onKernelException'],
            -10,
        );
        $dispatcher->addListener(
            KernelEvents::CONTROLLER,
            [new ControllerContainerListener($container), 'onKernelController'],
            0,
        );
        $dispatcher->addListener(
            KernelEvents::CONTROLLER,
            [new AccessControlListener($container), 'onKernelController'],
            -10,
        );

        $kernel = new HttpKernel(
            $dispatcher,
            new ContainerControllerResolver($container),
            new RequestStack(),
            new ArgumentResolver(),
        );

        $request = Request::create($path);
        if ($context === RouteContext::Api || $context === RouteContext::AdminApi) {
            $request->attributes->set('_api_context', true);
        }

        return $kernel->handle($request);
    }

    private function user(?int $userId): CurrentUser
    {
        $user = $this->createStub(CurrentUser::class);
        $user->perm = $this->permission;
        $user->method('isLoggedIn')->willReturn($userId !== null);
        $user->method('getUserId')->willReturn($userId ?? -1);
        // User 1 is the super admin of the test database
        $user->method('isSuperAdmin')->willReturn($userId === 1);

        return $user;
    }

    private function grant(string $rightName): void
    {
        $rightId = $this->permission->getRightId($rightName);
        if ($rightId === 0) {
            $rightId = $this->permission->addRight(['name' => $rightName, 'description' => $rightName]);
        }

        self::assertTrue($this->permission->grantUserRight($this->userId, $rightId));
    }

    public function testAGuestIsSentToTheLoginPageOfTheAdminLikeOnACoreRoute(): void
    {
        $response = $this->request(RouteContext::Admin, '/plugins/routed-plugin/settings', null);

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame('/login', $response->headers->get('Location'));
    }

    public function testARightThatIsNotInTheRightsTableRefusesEveryUserButTheSuperAdmin(): void
    {
        self::assertSame(0, $this->permission->getRightId(self::RIGHT));

        self::assertSame(
            Response::HTTP_FORBIDDEN,
            $this->request(RouteContext::Admin, '/plugins/routed-plugin/settings', $this->userId)->getStatusCode(),
        );
        // Core behaviour for every right: the super admin holds all of them
        self::assertSame(
            Response::HTTP_OK,
            $this->request(RouteContext::Admin, '/plugins/routed-plugin/settings', 1)->getStatusCode(),
        );
    }

    public function testASuperAdminRouteAdmitsOnlyASuperAdmin(): void
    {
        $this->permission->addRight(['name' => self::RIGHT, 'description' => 'Manage']);
        self::assertTrue($this->permission->grantUserRight($this->userId, $this->permission->getRightId(self::RIGHT)));

        self::assertSame(
            Response::HTTP_FOUND,
            $this->request(RouteContext::Admin, '/plugins/routed-plugin/super', null)->getStatusCode(),
        );
        self::assertSame(
            Response::HTTP_FORBIDDEN,
            $this->request(RouteContext::Admin, '/plugins/routed-plugin/super', $this->userId)->getStatusCode(),
        );
        self::assertSame(
            'superAdmin',
            $this->request(RouteContext::Admin, '/plugins/routed-plugin/super', 1)->getContent(),
        );
    }

    public function testASuperAdminRouteIsNotRegisteredInThePublicContext(): void
    {
        self::assertSame(
            Response::HTTP_NOT_FOUND,
            $this->request(RouteContext::PublicPages, '/plugin/routed-plugin/super', 1)->getStatusCode(),
        );
    }

    public function testAUserWithoutThePluginRightIsRefused(): void
    {
        $this->permission->addRight(['name' => self::RIGHT, 'description' => 'Manage']);

        $response = $this->request(RouteContext::Admin, '/plugins/routed-plugin/settings', $this->userId);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testTheRightOfAnotherPluginDoesNotOpenTheRoute(): void
    {
        $this->grant('plugin.other-plugin.manage');

        $response = $this->request(RouteContext::Admin, '/plugins/routed-plugin/settings', $this->userId);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testAUserWithThePluginRightIsServed(): void
    {
        $this->grant(self::RIGHT);

        $response = $this->request(RouteContext::Admin, '/plugins/routed-plugin/settings', $this->userId);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('settings', $response->getContent());
    }

    public function testACatchAllRouteServesEverythingBelowItsPrefix(): void
    {
        $this->grant(self::RIGHT);

        $response = $this->request(RouteContext::Admin, '/plugins/routed-plugin/files/a/b.txt', $this->userId);

        self::assertSame('files:a/b.txt', $response->getContent());
    }

    /**
     * @return iterable<string, array{RouteContext, string}>
     */
    public static function refusedRoutes(): iterable
    {
        yield 'right of another plugin' => [RouteContext::Admin, '/plugins/routed-plugin/foreign-right'];
        yield 'right the plugin did not register' => [RouteContext::Admin, '/plugins/routed-plugin/unregistered-right'];
        yield 'public route under the admin' => [RouteContext::Admin, '/plugins/routed-plugin/open'];
        yield 'public route under the admin API' => [RouteContext::AdminApi, '/plugins/routed-plugin/open'];
        yield 'route without access declaration' => [RouteContext::Admin, '/plugins/routed-plugin/undeclared'];
        yield 'placeholder that names the controller' => [
            RouteContext::Admin,
            '/plugins/routed-plugin/run/' . rawurlencode('phpMyFAQ\Controller\Administration\ConfigurationController::index'),
        ];
    }

    #[DataProvider('refusedRoutes')]
    public function testARefusedRouteDoesNotExistEvenForTheSuperAdmin(RouteContext $context, string $path): void
    {
        self::assertSame(Response::HTTP_NOT_FOUND, $this->request($context, $path, 1)->getStatusCode());
    }

    public function testAControllerThatFailsIsAnInternalServerErrorThatHidesItsMessage(): void
    {
        $this->grant(self::RIGHT);
        $errorLog = ini_set('error_log', '/dev/null');

        try {
            $response = $this->request(RouteContext::Admin, '/plugins/routed-plugin/broken', $this->userId);
        } finally {
            ini_set('error_log', (string) $errorLog);
        }

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertStringNotContainsString('secret', (string) $response->getContent());
    }

    public function testThePublicContext(): void
    {
        self::assertSame(
            'hello',
            $this->request(RouteContext::PublicPages, '/plugin/routed-plugin/hello', null)->getContent(),
        );
        self::assertSame(
            Response::HTTP_FOUND,
            $this->request(RouteContext::PublicPages, '/plugin/routed-plugin/members', null)->getStatusCode(),
        );
        self::assertSame(
            'members',
            $this->request(RouteContext::PublicPages, '/plugin/routed-plugin/members', $this->userId)->getContent(),
        );
    }

    /**
     * @return iterable<string, array{RouteContext, string}>
     */
    public static function apiRoutes(): iterable
    {
        yield 'api' => [RouteContext::Api, '/plugin/routed-plugin/status'];
        yield 'admin api' => [RouteContext::AdminApi, '/plugins/routed-plugin/status'];
    }

    #[DataProvider('apiRoutes')]
    public function testTheApiContexts(RouteContext $context, string $path): void
    {
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->request($context, $path, null)->getStatusCode());
        self::assertSame(Response::HTTP_FORBIDDEN, $this->request($context, $path, $this->userId)->getStatusCode());

        $this->grant(self::RIGHT);

        self::assertSame(Response::HTTP_OK, $this->request($context, $path, $this->userId)->getStatusCode());
    }
}
