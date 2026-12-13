<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin {
    use phpMyFAQ\Plugin\DemoPlugin\PluginServicesTestController;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\UsesClass;
    use PHPUnit\Framework\TestCase;
    use Psr\Log\NullLogger;
    use stdClass;
    use Symfony\Component\DependencyInjection\ContainerBuilder;

    #[CoversClass(PluginServices::class)]
    #[UsesClass(PluginRegistrations::class)]
    #[UsesClass(PluginManifest::class)]
    #[UsesClass(PluginCapability::class)]
    #[UsesClass(VersionConstraint::class)]
    #[UsesClass(PluginOutput::class)]
    #[UsesClass(NonThrowingLogger::class)]
    final class PluginServicesTest extends TestCase
    {
        use PluginRegistrationsTestTrait;

        /**
         * @param array<string, \Closure> $services
         * @return array<string, PluginRegistrations>
         */
        private function registrations(array $services, string $name = 'DemoPlugin'): array
        {
            return [
                $name => new PluginRegistrations(
                    manifest: $this->manifest($name, PluginCapability::Services),
                    services: $services,
                ),
            ];
        }

        private function core(): ContainerBuilder
        {
            $core = new ContainerBuilder();
            $core->set('phpmyfaq.core-thing', new stdClass());

            return $core;
        }

        public function testAServiceIsBuiltOnceAndOnlyWhenAsked(): void
        {
            $built = 0;
            $services = new PluginServices($this->registrations([
                'plugin.demo-plugin.calculator' => static function () use (&$built): object {
                    $built++;

                    return new stdClass();
                },
            ]), $this->core());

            self::assertSame(0, $built);
            self::assertTrue($services->has('plugin.demo-plugin.calculator'));
            self::assertSame(
                $services->get('plugin.demo-plugin.calculator'),
                $services->get('plugin.demo-plugin.calculator'),
            );
            self::assertSame(1, $built);
        }

        public function testAFactoryReachesPluginAndCoreServices(): void
        {
            $core = $this->core();
            $services = new PluginServices($this->registrations([
                'plugin.demo-plugin.calculator' => static fn(): object => new stdClass(),
                'plugin.demo-plugin.report' => static function (PluginServices $services): object {
                    $report = new stdClass();
                    $report->calculator = $services->get('plugin.demo-plugin.calculator');
                    $report->core = $services->get('phpmyfaq.core-thing');

                    return $report;
                },
            ]), $core);

            $report = $services->get('plugin.demo-plugin.report');

            self::assertSame($services->get('plugin.demo-plugin.calculator'), $report->calculator);
            self::assertSame($core->get('phpmyfaq.core-thing'), $report->core);
            self::assertTrue($services->has('phpmyfaq.core-thing'));
            self::assertFalse($services->has('plugin.demo-plugin.unknown'));
        }

        public function testAControllerClassIsFoundByItsClassName(): void
        {
            $controller = new PluginServicesTestController(new stdClass());
            $services = new PluginServices($this->registrations([
                'plugin.demo-plugin.' . PluginServicesTestController::class => static fn(): object => $controller,
            ]), $this->core());

            self::assertSame($controller, $services->forClass(PluginServicesTestController::class));
            self::assertNull($services->forClass(stdClass::class));
        }

        public function testAClassOutsideThePluginNamespaceIsNeverReturned(): void
        {
            $services = new PluginServices($this->registrations([
                'plugin.demo-plugin.' . stdClass::class => static fn(): object => new stdClass(),
                'plugin.demo-plugin.' . PluginServicesTest::class => static fn(): object => $this,
            ]), $this->core());

            self::assertNull($services->forClass(stdClass::class));
            self::assertNull($services->forClass(PluginServicesTest::class));
        }

        public function testAFactoryThatReturnsAnotherClassForAControllerIsReported(): void
        {
            $services = new PluginServices($this->registrations([
                'plugin.demo-plugin.' . PluginServicesTestController::class => static fn(): object => new stdClass(),
            ]), $this->core());

            $this->expectException(PluginException::class);
            $this->expectExceptionMessage(PluginServicesTestController::class);
            $services->forClass(PluginServicesTestController::class);
        }

        public function testACircularDependencyIsReportedInsteadOfRecursingForever(): void
        {
            $services = new PluginServices($this->registrations([
                'plugin.demo-plugin.a' => static fn(PluginServices $services): object => $services->get(
                    'plugin.demo-plugin.b',
                ),
                'plugin.demo-plugin.b' => static fn(PluginServices $services): object => $services->get(
                    'plugin.demo-plugin.a',
                ),
            ]), $this->core());

            $this->expectException(PluginException::class);
            $this->expectExceptionMessage('plugin.demo-plugin.a');
            $services->get('plugin.demo-plugin.a');
        }

        public function testAFactoryThatReturnsNoObjectIsReported(): void
        {
            $services = new PluginServices($this->registrations([
                'plugin.demo-plugin.broken' => static fn(): mixed => 'not an object',
            ]), $this->core());

            $this->expectException(PluginException::class);
            $this->expectExceptionMessage('plugin.demo-plugin.broken');
            $services->get('plugin.demo-plugin.broken');
        }

        public function testAFailedFactoryNamesPluginAndServiceAndCanBeAskedAgain(): void
        {
            $attempts = 0;
            $services = new PluginServices($this->registrations([
                'plugin.demo-plugin.flaky' => static function () use (&$attempts): object {
                    $attempts++;
                    if ($attempts === 1) {
                        throw new \TypeError('first attempt fails');
                    }

                    return new stdClass();
                },
            ]), $this->core());

            try {
                $services->get('plugin.demo-plugin.flaky');
                self::fail('The first attempt must fail.');
            } catch (PluginException $exception) {
                self::assertStringContainsString('DemoPlugin', $exception->getMessage());
                self::assertStringContainsString('plugin.demo-plugin.flaky', $exception->getMessage());
                self::assertInstanceOf(\TypeError::class, $exception->getPrevious());
            }

            self::assertInstanceOf(stdClass::class, $services->get('plugin.demo-plugin.flaky'));
        }

        public function testOutputOfAFactoryIsDiscarded(): void
        {
            $services = new PluginServices($this->registrations([
                'plugin.demo-plugin.noisy' => static function (): object {
                    echo 'leaked output';

                    return new stdClass();
                },
            ]), $this->core(), new NullLogger());

            $level = ob_get_level();
            ob_start();
            $services->get('plugin.demo-plugin.noisy');
            $output = (string) ob_get_clean();

            self::assertSame('', $output);
            self::assertSame($level, ob_get_level());
        }

        public function testAPluginCannotFetchTheServiceOfAnotherPlugin(): void
        {
            $registrations = $this->registrations([
                'plugin.other-plugin.secret' => static fn(): object => new stdClass(),
            ], 'OtherPlugin');
            $registrations += $this->registrations([
                'plugin.demo-plugin.thief' => static fn(PluginServices $services): object => $services->get(
                    'plugin.other-plugin.secret',
                ),
            ]);
            $services = new PluginServices($registrations, $this->core());

            $this->expectException(PluginException::class);
            $this->expectExceptionMessage('plugin.other-plugin.secret');
            $services->get('plugin.demo-plugin.thief');
        }

        public function testRegistrationsAreReadOnlyWhenFirstNeeded(): void
        {
            $reads = 0;
            $services = new PluginServices(function () use (&$reads): array {
                $reads++;

                return $this->registrations(['plugin.demo-plugin.a' => static fn(): object => new stdClass()]);
            }, $this->core());

            self::assertTrue($services->has('phpmyfaq.core-thing'));
            self::assertSame(0, $reads);
            self::assertTrue($services->has('plugin.demo-plugin.a'));
            $services->get('plugin.demo-plugin.a');
            self::assertSame(1, $reads);
        }

        public function testRegistrationsStayUnreadWhileThePluginsAreLoading(): void
        {
            $available = false;
            $services = new PluginServices(
                function () use (&$available): ?array {
                    return $available ? $this->registrations([
                        'plugin.demo-plugin.a' => static fn(): object => new stdClass(),
                    ]) : null;
                },
                $this->core(),
            );

            self::assertFalse($services->has('plugin.demo-plugin.a'));
            $available = true;
            self::assertTrue($services->has('plugin.demo-plugin.a'));
        }
    }
}

namespace phpMyFAQ\Plugin\DemoPlugin {
    final class PluginServicesTestController
    {
        public function __construct(
            public readonly object $dependency,
        ) {
        }

        public function index(): string
        {
            return 'index';
        }
    }
}
