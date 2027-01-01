<?php

/**
 * The phpMyFAQ Kernel
 *
 * The phpMyFAQ Kernel provides event-based request handling via Symfony HttpKernel,
 * with exception listeners and a single shared DI container.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-02-15
 */

declare(strict_types=1);

namespace phpMyFAQ;

use phpMyFAQ\Container\ContainerCacheManager;
use phpMyFAQ\Container\ContainerRegistry;
use phpMyFAQ\Controller\ContainerControllerResolver;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\EventListener\ApiExceptionListener;
use phpMyFAQ\EventListener\ApiRateLimiterListener;
use phpMyFAQ\EventListener\ControllerContainerListener;
use phpMyFAQ\EventListener\InRequestRunnerListener;
use phpMyFAQ\EventListener\LanguageListener;
use phpMyFAQ\EventListener\ObjectCheckListener;
use phpMyFAQ\EventListener\PluginTemplateNotFoundListener;
use phpMyFAQ\EventListener\RouterListener;
use phpMyFAQ\EventListener\SecurityHeadersListener;
use phpMyFAQ\EventListener\VisitCounterListener;
use phpMyFAQ\EventListener\WebExceptionListener;
use phpMyFAQ\EventListener\WidgetCorsListener;
use phpMyFAQ\Form\FormsServiceProvider;
use phpMyFAQ\Http\RateLimiter;
use phpMyFAQ\Plugin\NonThrowingLogger;
use phpMyFAQ\Plugin\PluginRoutes;
use phpMyFAQ\Plugin\RouteContext;
use phpMyFAQ\Routing\AttributeRouteLoader;
use phpMyFAQ\Routing\RouteCacheManager;
use phpMyFAQ\Routing\RouteCollectionBuilder;
use phpMyFAQ\Tenant\TenantContext;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouteCollection;

class Kernel implements HttpKernelInterface
{
    private ?ContainerInterface $container = null;

    private ?HttpKernel $httpKernel = null;

    private bool $booted = false;

    private ?RouteCollection $routes = null;

    public function __construct(
        private readonly string $routingContext = 'public',
        private readonly bool $debug = false,
    ) {
    }

    /**
     * Boots the Kernel: builds the DI container, loads routes, registers listeners, and creates the HttpKernel.
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $container = $this->buildContainer();
        $this->container = $container;
        ContainerRegistry::set($container);

        $routes = $this->loadRoutes();
        $this->routes = $routes;

        $this->httpKernel = $this->createHttpKernel($container, $routes);
        $this->booted = true;
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        if (!$this->booted) {
            $this->boot();
        }

        // Mark API context on the request for exception listeners
        if ($this->routingContext === 'api' || $this->routingContext === 'admin-api') {
            $request->attributes->set('_api_context', true);
        }

        if ($this->httpKernel === null) {
            throw new \LogicException('The Kernel booted without creating an HttpKernel.');
        }

        return $this->httpKernel->handle($request, $type, $catch);
    }

    /**
     * Runs the work that has to wait until the response is out. Call it after Response::send().
     */
    public function terminate(Request $request, Response $response): void
    {
        if (!$this->booted || $this->httpKernel === null) {
            return;
        }

        $this->httpKernel->terminate($request, $response);
    }

    public function getContainer(): ContainerInterface
    {
        if (!$this->booted) {
            $this->boot();
        }

        if ($this->container === null) {
            throw new \LogicException('The Kernel booted without building a container.');
        }

        return $this->container;
    }

    /**
     * The routes of this Kernel's routing context, core and plugin: the collection boot() built,
     * from the route cache or not.
     */
    public function getRoutes(): RouteCollection
    {
        if (!$this->booted) {
            $this->boot();
        }

        if ($this->routes === null) {
            throw new \LogicException('The Kernel booted without loading its routes.');
        }

        return $this->routes;
    }

    public function getRoutingContext(): string
    {
        return $this->routingContext;
    }

    public function isDebug(): bool
    {
        return $this->debug;
    }

    private function buildContainer(): ContainerInterface
    {
        $container = $this->resolveContainer();

        // Register kernel-level services ('kernel' is declared synthetic in the builder)
        $container->set('kernel', $this);

        return $container;
    }

    private function resolveContainer(): ContainerInterface
    {
        $cacheEnabled = filter_var(Environment::get('CONTAINER_CACHE_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN);
        $cacheDisabled = $this->debug || Environment::isDebugMode() || System::isDevelopmentVersion();

        if (!$cacheEnabled || $cacheDisabled) {
            return $this->createContainerBuilder();
        }

        /** @var mixed $configuredCacheDir */
        $configuredCacheDir = Environment::get('CONTAINER_CACHE_DIR');
        $cacheDir = is_string($configuredCacheDir) && trim($configuredCacheDir) !== ''
            ? $configuredCacheDir
            : (string) PMF_ROOT_DIR . '/cache/container';

        return new ContainerCacheManager($cacheDir)->getContainer($this->createContainerBuilder(...));
    }

    private function createContainerBuilder(): ContainerBuilder
    {
        $containerBuilder = new ContainerBuilder();
        $phpFileLoader = new PhpFileLoader($containerBuilder, new FileLocator(PMF_SRC_DIR));

        try {
            $phpFileLoader->load(resource: 'services.php');
        } catch (\Throwable $exception) {
            throw new \RuntimeException(
                'Kernel boot failed while loading "services.php"; cannot resolve "phpmyfaq.event_dispatcher".',
                0,
                $exception,
            );
        }

        // Register Forms services
        FormsServiceProvider::register($containerBuilder);

        // The Kernel instance itself is injected after the container is built or loaded
        // from the compiled cache, so it must survive compilation as a synthetic service.
        $containerBuilder->register('kernel')->setSynthetic(true)->setPublic(true);

        return $containerBuilder;
    }

    private function loadRoutes(): RouteCollection
    {
        $cacheEnabled = filter_var(Environment::get('ROUTING_CACHE_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN);
        $cacheDir = (string) Environment::get('ROUTING_CACHE_DIR', (string) PMF_ROOT_DIR . '/cache/routes');

        $configuration = $this->installedConfiguration();
        $registrations = $configuration instanceof Configuration ? PluginRoutes::registrationsOf($configuration) : [];
        $build = function () use ($configuration, $registrations): RouteCollection {
            $context = RouteContext::tryFrom($this->routingContext);
            $pluginRoutes =
                $registrations !== [] && $configuration instanceof Configuration && $context instanceof RouteContext
                    ? new PluginRoutes(
                        new AttributeRouteLoader(),
                        new NonThrowingLogger($configuration->getLogger()),
                    )->collect($registrations, $context)
                    : null;

            return new RouteCollectionBuilder($pluginRoutes)->build($this->routingContext);
        };

        if ($cacheEnabled && !$this->debug && !Environment::isDebugMode()) {
            $cacheManager = new RouteCacheManager($cacheDir, Environment::isDebugMode());
            return $cacheManager->getRoutes($this->routingContext, $build, PluginRoutes::variant($registrations));
        }

        return $build();
    }

    /**
     * The configuration, or null when phpMyFAQ is not installed yet or the database is not
     * reachable. Routing must work in both cases: the setup and the error pages need it.
     */
    private function installedConfiguration(): ?Configuration
    {
        try {
            $configuration = $this->container?->get('phpmyfaq.configuration');
        } catch (\Throwable) {
            return null;
        }

        return $configuration instanceof Configuration ? $configuration : null;
    }

    private function createHttpKernel(ContainerInterface $container, RouteCollection $routes): HttpKernel
    {
        $dispatcher = $container->get('phpmyfaq.event_dispatcher');

        if (!$dispatcher instanceof EventDispatcher) {
            $dispatcher = new EventDispatcher();
        }

        $this->registerEventListeners($dispatcher, $container, $routes);

        $controllerResolver = new ContainerControllerResolver($container);
        $requestStack = new RequestStack();
        $argumentResolver = new ArgumentResolver();

        return new HttpKernel($dispatcher, $controllerResolver, $requestStack, $argumentResolver);
    }

    private function registerEventListeners(
        EventDispatcher $dispatcher,
        ContainerInterface $container,
        RouteCollection $routes,
    ): void {
        // Language listener — initializes Strings and translations (priority 300, runs before router
        // so that the 404/error pages rendered from an exception still have translations available)
        $languageListener = new LanguageListener($container);
        $dispatcher->addListener(KernelEvents::REQUEST, [$languageListener, 'onKernelRequest'], 300);

        // Router listener — matches request to route (priority 256)
        $routerListener = new RouterListener($routes);
        $dispatcher->addListener(KernelEvents::REQUEST, [$routerListener, 'onKernelRequest'], 256);

        if (
            $this->routingContext === 'api'
            && $container->has('phpmyfaq.configuration')
            && $container->has('phpmyfaq.http.rate-limiter')
            && $container->has('phpmyfaq.tenant.context')
        ) {
            $rateLimiterConfiguration = $container->get('phpmyfaq.configuration');
            $rateLimiter = $container->get('phpmyfaq.http.rate-limiter');
            $tenantContext = $container->get('phpmyfaq.tenant.context');
            if (
                $rateLimiterConfiguration instanceof Configuration
                && $rateLimiter instanceof RateLimiter
                && $tenantContext instanceof TenantContext
            ) {
                $apiRateLimiterListener = new ApiRateLimiterListener(
                    $rateLimiterConfiguration,
                    $rateLimiter,
                    $tenantContext,
                );
                $dispatcher->addListener(KernelEvents::REQUEST, [$apiRateLimiterListener, 'onKernelRequest'], 150);
            }
        }

        // Widget origin check — after the router knows the route (256), before the rate limiter
        // (150), so that a refused origin does not use up the rate limit of an allowed one.
        if ($this->routingContext === 'api' && $container->has('phpmyfaq.configuration')) {
            $widgetConfiguration = $container->get('phpmyfaq.configuration');
            if ($widgetConfiguration instanceof Configuration) {
                $widgetCorsListener = new WidgetCorsListener($widgetConfiguration);
                $dispatcher->addListener(KernelEvents::REQUEST, [$widgetCorsListener, 'onKernelRequest'], 200);
                $dispatcher->addListener(KernelEvents::RESPONSE, [$widgetCorsListener, 'onKernelResponse']);
            }
        }

        // In-request queue runner — only for public pages, after the response has been sent
        if ($this->routingContext === 'public' && $container->has('phpmyfaq.queue.in-request-listener')) {
            $inRequestRunnerListener = $container->get('phpmyfaq.queue.in-request-listener');
            if ($inRequestRunnerListener instanceof InRequestRunnerListener) {
                $dispatcher->addListener(KernelEvents::TERMINATE, [$inRequestRunnerListener, 'onKernelTerminate']);
            }
        }

        // Visit counter — only for public pages, counts one visit per day and PHP session
        if ($this->routingContext === 'public' && $container->has('phpmyfaq.visits.counter-listener')) {
            $visitCounterListener = $container->get('phpmyfaq.visits.counter-listener');
            if ($visitCounterListener instanceof VisitCounterListener) {
                $dispatcher->addListener(KernelEvents::RESPONSE, [$visitCounterListener, 'onKernelResponse']);
            }
        }

        // A plugin template that is not served answers "not found" in every context, never a 500
        $pluginTemplateNotFoundListener = new PluginTemplateNotFoundListener($container);
        $dispatcher->addListener(KernelEvents::EXCEPTION, [$pluginTemplateNotFoundListener, 'onKernelException'], 20);
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS, [
            $pluginTemplateNotFoundListener,
            'onKernelControllerArguments',
        ]);
        $dispatcher->addListener(KernelEvents::FINISH_REQUEST, [
            $pluginTemplateNotFoundListener,
            'onKernelFinishRequest',
        ]);

        // API exception listener — converts exceptions to RFC 7807 JSON (priority 0)
        $configurationService = $container->has('phpmyfaq.configuration')
            ? $container->get('phpmyfaq.configuration')
            : null;
        $apiExceptionListener = new ApiExceptionListener(
            $configurationService instanceof Configuration ? $configurationService : null,
        );
        $dispatcher->addListener(KernelEvents::EXCEPTION, [$apiExceptionListener, 'onKernelException'], 0);

        // Web exception listener — handles web (non-API) exceptions (priority -10, after API listener)
        $webExceptionListener = new WebExceptionListener($container);
        $dispatcher->addListener(KernelEvents::EXCEPTION, [$webExceptionListener, 'onKernelException'], -10);

        // Controller container listener — injects shared container into controllers
        $controllerContainerListener = new ControllerContainerListener($container);
        $dispatcher->addListener(KernelEvents::CONTROLLER, [$controllerContainerListener, 'onKernelController'], 0);

        // Access control listener — enforces the access requirement each route declares
        // (priority -10, after the controller received its container)
        $accessControlListener = new AccessControlListener($container);
        $dispatcher->addListener(KernelEvents::CONTROLLER, [$accessControlListener, 'onKernelController'], -10);

        // Object check listener — hands each controller the log of its request and, after a
        // successful response, compares the object actions asked with the ones declared; a
        // violation fails the request in debug mode and is only logged in production
        $objectCheckListener = new ObjectCheckListener($container, throwOnViolation: $this->debug);
        $dispatcher->addListener(KernelEvents::CONTROLLER, [$objectCheckListener, 'onKernelController'], -20);
        $dispatcher->addListener(KernelEvents::RESPONSE, [$objectCheckListener, 'onKernelResponse'], 0);
        // Runs before the exception listeners (API 0, web -10) build their response from the exception
        $dispatcher->addListener(KernelEvents::EXCEPTION, [$objectCheckListener, 'onKernelException'], 10);

        // Security headers listener — CSP and hardening headers on HTML responses (priority -100, runs last
        // so headers set by controllers or other listeners win)
        $securityHeadersListener = new SecurityHeadersListener(
            $configurationService instanceof Configuration ? $configurationService : null,
        );
        $dispatcher->addListener(KernelEvents::RESPONSE, [$securityHeadersListener, 'onKernelResponse'], -100);
    }
}
