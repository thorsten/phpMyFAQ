<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller {
    use phpMyFAQ\Plugin\ResolverDemo\ResolverPluginController;
    use phpMyFAQ\Plugin\NonThrowingLogger;
    use phpMyFAQ\Plugin\PluginCapability;
    use phpMyFAQ\Plugin\PluginException;
    use phpMyFAQ\Plugin\PluginManifest;
    use phpMyFAQ\Plugin\PluginOutput;
    use phpMyFAQ\Plugin\PluginRegistrations;
    use phpMyFAQ\Plugin\PluginRegistrationsTestTrait;
    use phpMyFAQ\Plugin\PluginServiceFailed;
    use phpMyFAQ\Plugin\PluginServices;
    use phpMyFAQ\Plugin\VersionConstraint;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\UsesClass;
    use PHPUnit\Framework\TestCase;
    use Monolog\Handler\TestHandler;
    use Monolog\Logger;
    use phpMyFAQ\Configuration;
    use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
    use Symfony\Component\DependencyInjection\ContainerBuilder;
    use Symfony\Component\DependencyInjection\ContainerInterface;
    use Symfony\Component\HttpFoundation\Request;

    #[CoversClass(ContainerControllerResolver::class)]
    #[UsesClass(PluginServices::class)]
    #[UsesClass(PluginRegistrations::class)]
    #[UsesClass(PluginManifest::class)]
    #[UsesClass(PluginCapability::class)]
    #[UsesClass(VersionConstraint::class)]
    #[UsesClass(PluginOutput::class)]
    #[UsesClass(NonThrowingLogger::class)]
    #[UsesClass(PluginServiceFailed::class)]
    final class ContainerControllerResolverTest extends TestCase
    {
        use PluginRegistrationsTestTrait;

        public function testGetControllerReturnsContainerServiceWhenRegistered(): void
        {
            $service = new ResolverServiceController();

            $container = $this->createMock(ContainerInterface::class);
            $container->expects($this->once())->method('has')->with(ResolverServiceController::class)->willReturn(true);
            $container->expects($this->once())->method('get')->with(ResolverServiceController::class)->willReturn($service);

            $resolver = new ContainerControllerResolver($container);
            $request = new Request();
            $request->attributes->set('_controller', ResolverServiceController::class . '::index');

            $controller = $resolver->getController($request);

            self::assertIsArray($controller);
            self::assertSame($service, $controller[0]);
            self::assertSame('index', $controller[1]);
        }

        public function testGetControllerFallsBackToInstantiatingControllerWhenNotRegistered(): void
        {
            $container = $this->createMock(ContainerInterface::class);
            $container
                ->expects($this->exactly(2))
                ->method('has')
                ->willReturnMap([
                    [ResolverPlainController::class, false],
                    ['phpmyfaq.plugin.services', false],
                ]);
            $container->expects($this->never())->method('get');

            $resolver = new ContainerControllerResolver($container);
            $request = new Request();
            $request->attributes->set('_controller', ResolverPlainController::class . '::show');

            $controller = $resolver->getController($request);

            self::assertIsArray($controller);
            self::assertInstanceOf(ResolverPlainController::class, $controller[0]);
            self::assertSame('show', $controller[1]);
        }

        public function testGetControllerReturnsFalseWhenControllerAttributeIsMissing(): void
        {
            $container = $this->createMock(ContainerInterface::class);
            $container->expects($this->never())->method('has');
            $container->expects($this->never())->method('get');

            $resolver = new ContainerControllerResolver($container);

            self::assertFalse($resolver->getController(new Request()));
        }

        public function testGetControllerThrowsForUnknownControllerClass(): void
        {
            $container = $this->createMock(ContainerInterface::class);
            $container->expects($this->never())->method('has');
            $container->expects($this->never())->method('get');

            $resolver = new ContainerControllerResolver($container);
            $request = new Request();
            $request->attributes->set('_controller', 'phpMyFAQ\\Tests\\MissingController::index');

            $this->expectException(\Error::class);

            $resolver->getController($request);
        }

        public function testGetControllerBypassesContainerForCallableController(): void
        {
            $container = $this->createMock(ContainerInterface::class);
            $container->expects($this->never())->method('has');
            $container->expects($this->never())->method('get');

            $resolver = new ContainerControllerResolver($container);
            $request = new Request();
            $callable = static fn(): string => 'ok';
            $request->attributes->set('_controller', $callable);

            self::assertSame($callable, $resolver->getController($request));
        }

        private function pluginServices(ContainerBuilder $container, string $class, \Closure $factory): PluginServices
        {
            return new PluginServices([
                'ResolverDemo' => new PluginRegistrations(
                    manifest: $this->manifest('ResolverDemo', PluginCapability::Services),
                    services: ['plugin.resolver-demo.' . $class => $factory],
                ),
            ], $container);
        }

        private function resolve(ContainerBuilder $container, string $class): mixed
        {
            $request = new Request();
            $request->attributes->set('_controller', $class . '::index');

            return new ContainerControllerResolver($container)->getController($request);
        }

        public function testGetControllerBuildsAPluginControllerThroughThePluginServices(): void
        {
            $container = new ContainerBuilder();
            $container->set('phpmyfaq.plugin.services', $this->pluginServices(
                $container,
                ResolverPluginController::class,
                static fn(): object => new ResolverPluginController('injected'),
            ));

            $controller = $this->resolve($container, ResolverPluginController::class);

            self::assertIsArray($controller);
            self::assertInstanceOf(ResolverPluginController::class, $controller[0]);
            self::assertSame('injected', $controller[0]->dependency);
            self::assertSame('index', $controller[1]);
        }

        public function testGetControllerPrefersTheCoreContainerOverAPluginService(): void
        {
            $core = new ResolverServiceController();
            $container = new ContainerBuilder();
            $container->set(ResolverServiceController::class, $core);
            $container->set('phpmyfaq.plugin.services', $this->pluginServices(
                $container,
                ResolverServiceController::class,
                static fn(): object => new ResolverServiceController(),
            ));

            $controller = $this->resolve($container, ResolverServiceController::class);

            self::assertIsArray($controller);
            self::assertSame($core, $controller[0]);
        }

        public function testACoreControllerIsResolvedAsBeforeWithAPluginInstalled(): void
        {
            $container = new ContainerBuilder();
            $container->set('phpmyfaq.plugin.services', $this->pluginServices(
                $container,
                ResolverPluginController::class,
                static fn(): object => new ResolverPluginController('injected'),
            ));

            $controller = $this->resolve($container, ResolverServiceController::class);

            self::assertIsArray($controller);
            self::assertInstanceOf(ResolverServiceController::class, $controller[0]);
        }

        public function testACoreControllerIsResolvedAsBeforeWithoutPluginServices(): void
        {
            $controller = $this->resolve(new ContainerBuilder(), ResolverServiceController::class);

            self::assertIsArray($controller);
            self::assertInstanceOf(ResolverServiceController::class, $controller[0]);
        }

        public function testACoreControllerIsResolvedAsBeforeWhenThePluginRegistryIsUnreadable(): void
        {
            $container = new ContainerBuilder();
            $container->set('phpmyfaq.plugin.services', $this->pluginServices(
                $container,
                ResolverPluginController::class,
                static fn(): object => new ResolverPluginController('injected'),
            ));
            $unreadable = $this->createStub(ContainerInterface::class);
            $unreadable->method('has')->willReturnCallback(static fn(string $id): bool => $id === 'phpmyfaq.plugin.services');
            $unreadable->method('get')->willThrowException(new \RuntimeException('registry unreadable'));

            $request = new Request();
            $request->attributes->set('_controller', ResolverServiceController::class . '::index');
            $controller = new ContainerControllerResolver($unreadable)->getController($request);

            self::assertIsArray($controller);
            self::assertInstanceOf(ResolverServiceController::class, $controller[0]);
        }

        public function testAFailingPluginFactoryIsTheErrorOfThatRouteOnly(): void
        {
            $container = new ContainerBuilder();
            $container->set('phpmyfaq.plugin.services', $this->pluginServices(
                $container,
                ResolverPluginController::class,
                static fn(): object => throw new \RuntimeException('boom'),
            ));

            $this->expectException(PluginException::class);
            $this->resolve($container, ResolverPluginController::class);
        }

        private function containerLoggingTo(TestHandler $log): ContainerBuilder
        {
            $configuration = $this->createStub(Configuration::class);
            $configuration->method('getLogger')->willReturn(new Logger('test', [$log]));
            $container = new ContainerBuilder();
            $container->set('phpmyfaq.configuration', $configuration);

            return $container;
        }

        /**
         * A cached plugin route whose controller file the plugin autoloader declined.
         */
        public function testAPluginControllerThatCannotBeLoadedIsNotFoundAndLogged(): void
        {
            $log = new TestHandler();
            $request = new Request();
            $request->attributes->set('_route', 'plugin.gone.show');
            $request->attributes->set('_controller', 'phpMyFAQ\\Plugin\\GonePlugin\\Pages\\ShowController::show');

            try {
                new ContainerControllerResolver($this->containerLoggingTo($log))->getController($request);
                self::fail('The controller was resolved.');
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }

            self::assertTrue($log->hasErrorThatContains('cannot be loaded'));
            $context = $log->getRecords()[0]->context;
            self::assertSame('plugin.gone.show', $context['route'] ?? null);
            self::assertSame('phpMyFAQ\\Plugin\\GonePlugin\\Pages\\ShowController', $context['class'] ?? null);
            self::assertSame('GonePlugin', $context['plugin'] ?? null);
        }

        /**
         * Without a logger the refusal still leaves a trace: the PHP error log.
         */
        public function testAnUnloadablePluginControllerIsWrittenToTheErrorLogWhenThereIsNoConfiguration(): void
        {
            $errorLog = sys_get_temp_dir() . '/pmf-resolver-' . bin2hex(random_bytes(6)) . '.log';
            $previous = ini_set('error_log', $errorLog);
            $request = new Request();
            $request->attributes->set('_controller', 'phpMyFAQ\\Plugin\\GonePlugin\\Pages\\ShowController::show');

            try {
                new ContainerControllerResolver(new ContainerBuilder())->getController($request);
                self::fail('The controller was resolved.');
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            } finally {
                ini_set('error_log', (string) $previous);
            }

            $written = (string) file_get_contents($errorLog);
            unlink($errorLog);
            self::assertStringContainsString(
                'phpMyFAQ: The controller class "phpMyFAQ\\Plugin\\GonePlugin\\Pages\\ShowController" of a plugin route cannot be loaded.',
                $written,
            );
        }

        public function testACoreControllerThatCannotBeLoadedNeverTakesThePluginBranch(): void
        {
            $log = new TestHandler();
            $request = new Request();
            $request->attributes->set('_controller', 'phpMyFAQ\\Controller\\NoSuchController::index');

            try {
                new ContainerControllerResolver($this->containerLoggingTo($log))->getController($request);
                self::fail('The controller was resolved.');
            } catch (NotFoundHttpException) {
                self::fail('A core controller took the branch of the plugin controllers.');
            } catch (\Throwable $throwable) {
                self::assertStringContainsString('NoSuchController', $throwable->getMessage());
            }

            self::assertSame([], $log->getRecords());
        }
    }

    final class ResolverServiceController
    {
        public function index(): string
        {
            return 'ok';
        }
    }

    final class ResolverPlainController
    {
        public function show(): string
        {
            return 'ok';
        }
    }
}

namespace phpMyFAQ\Plugin\ResolverDemo {
    final class ResolverPluginController
    {
        public function __construct(
            public readonly string $dependency,
        ) {
        }

        public function index(): string
        {
            return 'plugin';
        }
    }
}
