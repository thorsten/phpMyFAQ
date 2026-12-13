<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Closure;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\ContainerControllerResolver;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\EventListener\ApiExceptionListener;
use phpMyFAQ\EventListener\ControllerContainerListener;
use phpMyFAQ\EventListener\PluginTemplateNotFoundListener;
use phpMyFAQ\EventListener\RouterListener;
use phpMyFAQ\EventListener\WebExceptionListener;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\Twig\Extensions\PluginTwigExtension;
use phpMyFAQ\Twig\TwigWrapper;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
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
use Twig\Environment;
use Twig\Extension\AttributeExtension;
use Twig\Loader\ArrayLoader;

/**
 * A plugin template that does not match plugin.json is an integrity failure, and an integrity
 * failure is never a 500: the request answers "not found", as a plugin controller that cannot be
 * loaded does. Every other template error keeps its response.
 */
#[CoversClass(PluginTemplateNotFoundListener::class)]
#[CoversClass(PluginTemplateRefused::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginTemplateResponseTest extends TestCase
{
    use SealedPluginFixtures;
    use TestDatabaseTrait;

    private Configuration $configuration;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->log = new TestHandler();
        new ReflectionProperty(Configuration::class, 'logger')->setValue($this->configuration, new Logger('test', [
            $this->log,
        ]));
    }

    protected function tearDown(): void
    {
        TemplateRenderingController::$render = null;

        parent::tearDown();
    }

    /**
     * @param array<string, string> $templates file name below templates/ => contents
     */
    private function twigWithPlugin(array $templates): TwigWrapper
    {
        $files = [];
        foreach ($templates as $file => $contents) {
            $files['templates/' . $file] = $contents;
        }

        $directory = $this->writeSealedPlugin('Themed', $files, ['capabilities' => ['templates']]);
        $loader = new PluginTemplateLoader($this->configuration->getLogger());
        $loader->addDirectory(PluginManifest::fromFile($directory . '/plugin.json'), $directory . '/templates');
        $twig = new TwigWrapper(PMF_ROOT_DIR . '/assets/templates');
        $twig->addPluginTemplateLoader($loader);

        return $twig;
    }

    private function handle(bool $api = false, bool $withListener = true): Response
    {
        $routes = new RouteCollection();
        $routes->add('plugin.themed.page', new Route('/plugin/themed/page', [
            '_controller' => TemplateRenderingController::class . '::show',
        ]));

        $container = new Container();
        $container->set('phpmyfaq.configuration', $this->configuration);
        $container->set('phpmyfaq.user.current_user', $this->createStub(CurrentUser::class));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::REQUEST, [new RouterListener($routes), 'onKernelRequest'], 256);
        if ($withListener) {
            $dispatcher->addListener(
                KernelEvents::EXCEPTION,
                [new PluginTemplateNotFoundListener($container), 'onKernelException'],
                20,
            );
            $dispatcher->addListener(
                KernelEvents::CONTROLLER_ARGUMENTS,
                [new PluginTemplateNotFoundListener($container), 'onKernelControllerArguments'],
            );
            $dispatcher->addListener(
                KernelEvents::FINISH_REQUEST,
                [new PluginTemplateNotFoundListener($container), 'onKernelFinishRequest'],
            );
        }

        $dispatcher->addListener(KernelEvents::EXCEPTION, [
            new ApiExceptionListener($this->configuration),
            'onKernelException',
        ]);
        $dispatcher->addListener(
            KernelEvents::EXCEPTION,
            [new WebExceptionListener($container), 'onKernelException'],
            -10,
        );
        $dispatcher->addListener(KernelEvents::CONTROLLER, [
            new ControllerContainerListener($container),
            'onKernelController',
        ]);
        $dispatcher->addListener(
            KernelEvents::CONTROLLER,
            [new AccessControlListener($container), 'onKernelController'],
            -10,
        );

        $request = Request::create('/plugin/themed/page');
        if ($api) {
            $request->attributes->set('_api_context', true);
        }

        $errorLog = ini_set('error_log', '/dev/null');

        try {
            return new HttpKernel(
                $dispatcher,
                new ContainerControllerResolver($container),
                new RequestStack(),
                new ArgumentResolver(),
            )->handle($request);
        } finally {
            ini_set('error_log', (string) $errorLog);
        }
    }

    public function testAPluginPageWhoseTemplateWasEditedIsNotFound(): void
    {
        $twig = $this->twigWithPlugin(['page.twig' => 'listed page']);
        file_put_contents($this->pluginRoot . '/Themed/templates/page.twig', 'EDITED-OUTPUT');
        TemplateRenderingController::$render = static fn(): string => $twig->loadTemplate(
            '@plugin_themed/page.twig',
        )->render([]);

        $response = $this->handle();

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringNotContainsString('EDITED-OUTPUT', (string) $response->getContent());
        self::assertTrue($this->log->hasErrorThatContains('A plugin template was not loaded.'));
        $context = $this->log->getRecords()[0]->context;
        self::assertSame('templates/page.twig', $context['file'] ?? null);
        self::assertStringContainsString('does not match its hash', (string) ($context['reason'] ?? ''));
        self::assertSame('Themed', $context['plugin'] ?? null);
        self::assertSame('@plugin_themed/page.twig', $context['template'] ?? null);
        self::assertSame('plugin.themed.page', $context['route'] ?? null);
        self::assertCount(1, $this->log->getRecords());
    }

    public function testAPluginPageWhoseIncludedPartialWasEditedIsNotFound(): void
    {
        $twig = $this->twigWithPlugin([
            'page.twig' => "page {% include '@plugin_themed/partial.twig' %}",
            'partial.twig' => 'listed partial',
        ]);
        file_put_contents($this->pluginRoot . '/Themed/templates/partial.twig', 'EDITED-OUTPUT');
        TemplateRenderingController::$render = static fn(): string => $twig->loadTemplate(
            '@plugin_themed/page.twig',
        )->render([]);

        $response = $this->handle();

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringNotContainsString('EDITED-OUTPUT', (string) $response->getContent());
    }

    public function testAnApiRequestGetsTheSameNotFound(): void
    {
        $twig = $this->twigWithPlugin(['page.twig' => 'listed page']);
        file_put_contents($this->pluginRoot . '/Themed/templates/page.twig', 'EDITED-OUTPUT');
        TemplateRenderingController::$render = static fn(): string => $twig->loadTemplate(
            '@plugin_themed/page.twig',
        )->render([]);

        $response = $this->handle(api: true);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringNotContainsString('EDITED-OUTPUT', (string) $response->getContent());
        self::assertStringNotContainsString('templates/page.twig', (string) $response->getContent());
        self::assertStringNotContainsString($this->pluginRoot, (string) $response->getContent());
    }

    /**
     * The loader does not log a template that does not exist; the request that ends in it does,
     * once, with the same shape.
     */
    public function testAPluginTemplateThatDoesNotExistIsNotFoundAndLoggedOnceByTheRequest(): void
    {
        $twig = $this->twigWithPlugin(['page.twig' => 'listed page']);
        TemplateRenderingController::$render = static fn(): string => $twig
            ->loadTemplate('@plugin_themed/nothing.twig')
            ->render([]);

        self::assertSame(Response::HTTP_NOT_FOUND, $this->handle()->getStatusCode());
        self::assertCount(1, $this->log->getRecords());
        $record = $this->log->getRecords()[0];
        self::assertSame(PluginTemplateRefused::LOG_MESSAGE, $record->message);
        self::assertSame('it was not found', $record->context['reason'] ?? null);
        self::assertSame('plugin.themed.page', $record->context['route'] ?? null);
    }

    public function testAMissingCoreTemplateKeepsItsResponse(): void
    {
        $twig = $this->twigWithPlugin(['page.twig' => 'listed page']);
        TemplateRenderingController::$render = static fn(): string => $twig->loadTemplate(
            'no-such-core-template.twig',
        )->render([]);

        $without = $this->handle(withListener: false)->getStatusCode();

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $without);
        self::assertSame($without, $this->handle()->getStatusCode());
    }

    /**
     * A plugin listener of a template extension point renders an edited plugin template: the core
     * page around it renders without that output.
     */
    public function testACorePageWithAFailingPluginExtensionPointStillRenders(): void
    {
        $twig = $this->twigWithPlugin(['header.twig' => 'listed header']);
        file_put_contents($this->pluginRoot . '/Themed/templates/header.twig', 'EDITED-OUTPUT');
        $this->configuration
            ->getPluginManager()
            ->eventDispatcher()
            ->addListener(TemplateExtensionPoint::PageHeader->value, static function (PluginEvent $event) use (
                $twig,
            ): void {
                $event->setOutput($twig->loadTemplate('@plugin_themed/header.twig')->render([]));
            });
        $core = new Environment(new ArrayLoader([
            'core.twig' => "core [{{ phpMyFAQPlugin('template.page.header')|raw }}] page",
        ]));
        $core->addExtension(new AttributeExtension(PluginTwigExtension::class));
        TemplateRenderingController::$render = static fn(): string => $core->render('core.twig');

        $singleton = new ReflectionProperty(Configuration::class, 'configuration');
        $previous = $singleton->getValue();
        $singleton->setValue(null, $this->configuration);

        try {
            $response = $this->handle();
        } finally {
            $singleton->setValue(null, $previous);
        }

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('core [] page', $response->getContent());
    }
}

/**
 * A route whose controller renders what the test hands it.
 */
final class TemplateRenderingController
{
    public static ?Closure $render = null;

    #[PublicAccess]
    public function show(): Response
    {
        $render = self::$render ?? static fn(): string => '';

        return new Response((string) $render());
    }
}
