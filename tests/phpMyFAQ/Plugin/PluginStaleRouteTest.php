<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\ContainerControllerResolver;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\EventListener\ControllerContainerListener;
use phpMyFAQ\EventListener\RouterListener;
use phpMyFAQ\EventListener\WebExceptionListener;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The route cache knows the hash of plugin.json, not the hashes of the controller files. A route
 * served from the cache whose controller file was edited by hand after the plugin was activated
 * reaches a class the plugin autoloader declines to include: that one route answers "not found"
 * (no uncaught Error, no 500), the controller code never runs, and every other route keeps working.
 */
#[CoversClass(IncludablePluginFile::class)]
#[CoversClass(ContainerControllerResolver::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginStaleRouteTest extends TestCase
{
    use PluginFixtures;
    use TestDatabaseTrait;

    private Configuration $configuration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
    }

    private function controllerSource(string $name, string $class, string $body): string
    {
        return sprintf(
            "<?php\n\nnamespace phpMyFAQ\\Plugin\\%s\\Pages;\n\nuse phpMyFAQ\\Security\\Attribute\\PublicAccess;\n"
            . "use Symfony\\Component\\HttpFoundation\\Response;\n\nfinal class %s\n{\n    #[PublicAccess]\n"
            . "    public function show(): Response\n    {\n        %s\n    }\n}\n",
            $name,
            $class,
            $body,
        );
    }

    private function handle(RouteCollection $routes, string $path): Response
    {
        $container = new Container();
        $container->set('phpmyfaq.configuration', $this->configuration);
        $container->set('phpmyfaq.user.current_user', $this->createStub(CurrentUser::class));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, [new RouterListener($routes), 'onKernelRequest'], 256);
        $dispatcher->addListener(KernelEvents::EXCEPTION, [new WebExceptionListener($container), 'onKernelException']);
        $dispatcher->addListener(KernelEvents::CONTROLLER, [
            new ControllerContainerListener($container),
            'onKernelController',
        ]);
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

        return $kernel->handle(Request::create($path));
    }

    public function testACachedRouteToAControllerThatWasEditedFailsAloneWithoutRunningIt(): void
    {
        $name = $this->uniquePluginName('Stale');
        $this->writePlugin($name, manifest: ['capabilities' => ['routes']]);
        mkdir($this->pluginRoot . '/' . $name . '/Pages');
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/Pages/EditedController.php',
            $this->controllerSource($name, 'EditedController', "return new Response('listed');"),
        );
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/Pages/IntactController.php',
            $this->controllerSource($name, 'IntactController', "return new Response('intact');"),
        );
        $manifest = $this->relistFiles($name);
        $log = new TestHandler();
        new PluginLoader($this->configuration, new Logger('test', [$log]))->load($manifest);

        // Edited after the activation: the cached routes still point to the class
        file_put_contents(
            $this->pluginRoot . '/' . $name . '/Pages/EditedController.php',
            $this->controllerSource($name, 'EditedController', "return new Response('edited');"),
        );
        $routes = new RouteCollection();
        $routes->add('plugin.stale.edited', new Route('/plugin/stale/edited', [
            '_controller' => 'phpMyFAQ\\Plugin\\' . $name . '\\Pages\\EditedController::show',
        ]));
        $routes->add('plugin.stale.intact', new Route('/plugin/stale/intact', [
            '_controller' => 'phpMyFAQ\\Plugin\\' . $name . '\\Pages\\IntactController::show',
        ]));

        $errorLog = ini_set('error_log', '/dev/null');

        try {
            $edited = $this->handle($routes, '/plugin/stale/edited');
        } finally {
            ini_set('error_log', (string) $errorLog);
        }

        self::assertSame(Response::HTTP_NOT_FOUND, $edited->getStatusCode());
        self::assertStringNotContainsString('edited', (string) $edited->getContent());
        self::assertTrue($log->hasErrorThatContains('Pages/EditedController.php'));
        self::assertSame('intact', $this->handle($routes, '/plugin/stale/intact')->getContent());
    }
}
