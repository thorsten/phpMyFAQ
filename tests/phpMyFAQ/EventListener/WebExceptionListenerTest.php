<?php

namespace phpMyFAQ\EventListener;

use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Controller\Frontend\PageNotFoundController;
use phpMyFAQ\Environment;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

#[AllowMockObjectsWithoutExpectations]
class WebExceptionListenerTest extends TestCase
{
    private WebExceptionListener $listener;
    private bool $originalDebugMode;

    protected function setUp(): void
    {
        $this->listener = new WebExceptionListener();
        $this->originalDebugMode = Environment::isDebugMode();
    }

    protected function tearDown(): void
    {
        $this->setDebugMode($this->originalDebugMode);
    }

    private function createEvent(Request $request, \Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );
    }

    private function invokePrivateMethod(string $method, mixed ...$arguments): mixed
    {
        $reflectionMethod = new ReflectionMethod($this->listener, $method);

        return $reflectionMethod->invoke($this->listener, ...$arguments);
    }

    private function setDebugMode(bool $enabled): void
    {
        $reflectionProperty = new ReflectionProperty(Environment::class, 'debugMode');
        $reflectionProperty->setValue(null, $enabled);
    }

    public function testIgnoresApiRequests(): void
    {
        $request = Request::create('/api/v3.2/version');
        $event = $this->createEvent($request, new \RuntimeException('error'));

        $this->listener->onKernelException($event);

        $this->assertNull($event->getResponse());
    }

    public function testIgnoresApiContextAttribute(): void
    {
        $request = Request::create('/admin/api/something');
        $request->attributes->set('_api_context', true);
        $event = $this->createEvent($request, new \RuntimeException('error'));

        $this->listener->onKernelException($event);

        $this->assertNull($event->getResponse());
    }

    public function testHandlesResourceNotFoundException(): void
    {
        $request = Request::create('/nonexistent-page.html');
        $event = $this->createEvent($request, new ResourceNotFoundException('not found'));

        $this->listener->onKernelException($event);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        // Either PageNotFoundController handles it (404) or fallback (404)
        $this->assertEquals(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testHandlesUnauthorizedHttpException(): void
    {
        $request = Request::create('/secure-page.html');
        $event = $this->createEvent($request, new UnauthorizedHttpException('Bearer', 'Not logged in'));

        $this->listener->onKernelException($event);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        $this->assertEquals(Response::HTTP_FOUND, $response->getStatusCode());
        $this->assertEquals('/login', $response->headers->get('Location'));
    }

    public function testHandlesForbiddenException(): void
    {
        $request = Request::create('/admin/settings.html');
        $event = $this->createEvent($request, new ForbiddenException('No permission'));

        $this->listener->onKernelException($event);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        $this->assertEquals(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testLogsForbiddenExceptionAsSecurityEventWhenConfigurationIsAvailable(): void
    {
        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with($this->logicalAnd(
                $this->stringContains('security-permission-violation'),
                $this->stringContains('No permission'),
                $this->stringContains('path=/admin/settings.html'),
            ));

        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getLogger')->willReturn($logger);

        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())->method('has')->with('phpmyfaq.configuration')->willReturn(true);
        $container->expects($this->once())->method('get')->with('phpmyfaq.configuration')->willReturn($configuration);

        $listener = new WebExceptionListener($container);
        $event = $this->createEvent(Request::create('/admin/settings.html'), new ForbiddenException('No permission'));

        $listener->onKernelException($event);

        $this->assertEquals(Response::HTTP_FORBIDDEN, $event->getResponse()?->getStatusCode());
    }

    public function testHandlesBadRequestException(): void
    {
        $request = Request::create('/page.html');
        $event = $this->createEvent($request, new BadRequestException('Invalid'));

        $this->listener->onKernelException($event);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testHandlesMethodNotAllowedException(): void
    {
        $request = Request::create('/setup/install');
        $event = $this->createEvent($request, new MethodNotAllowedHttpException(['POST'], 'Method not allowed'));

        $this->listener->onKernelException($event);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        $this->assertEquals(Response::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode());
        $this->assertEquals('POST', $response->headers->get('Allow'));
    }

    public function testHandlesGenericException(): void
    {
        $request = Request::create('/page.html');
        $event = $this->createEvent($request, new \RuntimeException('Server error'));

        // Suppress error_log output
        $originalErrorLog = ini_get('error_log');
        ini_set('error_log', '/dev/null');

        $this->listener->onKernelException($event);

        ini_set('error_log', $originalErrorLog);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        $this->assertEquals(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
    }

    public function testHandleErrorResponseReturnsFallbackMessageOutsideDebugMode(): void
    {
        $this->setDebugMode(false);

        $response = $this->invokePrivateMethod(
            'handleErrorResponse',
            'Internal Server Error: :message at line :line at :file',
            'Internal Server Error',
            Response::HTTP_INTERNAL_SERVER_ERROR,
            new \RuntimeException('Server error'),
        );

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertSame('Internal Server Error', $response->getContent());
    }

    public function testHandleErrorResponseReturnsFormattedMessageInDebugMode(): void
    {
        $this->setDebugMode(true);
        $exception = new \RuntimeException('Visible error');

        $response = $this->invokePrivateMethod(
            'handleErrorResponse',
            'Internal Server Error: :message at line :line at :file',
            'Internal Server Error',
            Response::HTTP_INTERNAL_SERVER_ERROR,
            $exception,
        );

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertStringContainsString('Internal Server Error: Visible error', (string) $response->getContent());
        $this->assertStringContainsString((string) $exception->getLine(), (string) $response->getContent());
        $this->assertStringContainsString($exception->getFile(), (string) $response->getContent());
    }

    public function testFormatExceptionMessageReplacesPlaceholders(): void
    {
        $exception = new \RuntimeException('Formatted error');

        $message = $this->invokePrivateMethod(
            'formatExceptionMessage',
            'Oops: :message at :file line :line',
            $exception,
        );

        $this->assertSame(
            sprintf('Oops: %s at %s line %d', $exception->getMessage(), $exception->getFile(), $exception->getLine()),
            $message,
        );
    }

    public function testForbiddenExceptionIsNotLoggedWhenTheConfigurationServiceIsNotAConfiguration(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn(string $id): bool => $id === 'phpmyfaq.configuration');
        $container
            ->expects($this->once())
            ->method('get')
            ->with('phpmyfaq.configuration')
            ->willReturn(new \stdClass());

        $listener = new WebExceptionListener($container);
        $event = $this->createEvent(Request::create('/admin/settings.html'), new ForbiddenException('No permission'));

        $listener->onKernelException($event);

        $this->assertEquals(Response::HTTP_FORBIDDEN, $event->getResponse()?->getStatusCode());
    }

    public function testNotFoundIsRenderedByThePageNotFoundControllerRegisteredInTheContainer(): void
    {
        $controller = new class {
            public function index(Request $request): Response
            {
                return new Response('styled 404 for ' . $request->getPathInfo(), Response::HTTP_NOT_FOUND);
            }
        };

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('has')
            ->willReturnCallback(static fn(string $id): bool => $id === PageNotFoundController::class);
        $container->method('get')->willReturn($controller);

        $listener = new WebExceptionListener($container);
        $request = Request::create('/missing-page.html');
        $event = $this->createEvent($request, new ResourceNotFoundException('No route'));

        $listener->onKernelException($event);

        $this->assertSame(Response::HTTP_NOT_FOUND, $event->getResponse()?->getStatusCode());
        $this->assertSame('styled 404 for /missing-page.html', $event->getResponse()?->getContent());
        $this->assertSame('public.404', $request->attributes->get('_route'));
    }

    public function testNotFoundHandsTheContainerToAnAbstractControllerFromTheContainer(): void
    {
        $controller = new class extends AbstractController {
            public ?ContainerInterface $receivedContainer = null;

            public function __construct()
            {
                // Skip the parent constructor: the listener is responsible for injecting the container.
            }

            public function setContainer(ContainerInterface $container): void
            {
                $this->receivedContainer = $container;
            }

            public function index(Request $request): Response
            {
                return new Response('styled 404', Response::HTTP_NOT_FOUND);
            }
        };

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('has')
            ->willReturnCallback(static fn(string $id): bool => $id === PageNotFoundController::class);
        $container->method('get')->willReturn($controller);

        $listener = new WebExceptionListener($container);
        $event = $this->createEvent(Request::create('/missing-page.html'), new ResourceNotFoundException('No route'));

        $listener->onKernelException($event);

        $this->assertSame($container, $controller->receivedContainer);
        $this->assertSame('styled 404', $event->getResponse()?->getContent());
    }

    public function testNotFoundFallsBackToThePlainResponseWhenNoControllerCanBeResolved(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);

        // A request whose attribute bag drops "_controller" leaves the resolver without a
        // controller, which is the only way Symfony's resolver reports false.
        $request = Request::create('/missing-page.html');
        $request->attributes = new class extends ParameterBag {
            public function set(string $key, mixed $value): void
            {
                if ($key === '_controller') {
                    return;
                }

                parent::set($key, $value);
            }
        };

        $listener = new WebExceptionListener($container);
        $event = $this->createEvent($request, new ResourceNotFoundException('No route'));

        $listener->onKernelException($event);

        $this->assertSame('public.404', $request->attributes->get('_route'));
        $this->assertNull($request->attributes->get('_controller'));
        $this->assertSame(Response::HTTP_NOT_FOUND, $event->getResponse()?->getStatusCode());
        $this->assertStringContainsString('Not Found', (string) $event->getResponse()?->getContent());
    }

    public function testNotFoundFallsBackToThePlainResponseWhenTheControllerReturnsNoResponse(): void
    {
        $controller = new class {
            public function index(Request $request): string
            {
                return 'not a response object';
            }
        };

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('has')
            ->willReturnCallback(static fn(string $id): bool => $id === PageNotFoundController::class);
        $container->method('get')->willReturn($controller);

        $listener = new WebExceptionListener($container);
        $event = $this->createEvent(Request::create('/missing-page.html'), new ResourceNotFoundException('No route'));

        $listener->onKernelException($event);

        $this->assertSame(Response::HTTP_NOT_FOUND, $event->getResponse()?->getStatusCode());
        $this->assertStringContainsString('Not Found', (string) $event->getResponse()?->getContent());
        $this->assertStringNotContainsString('not a response object', (string) $event->getResponse()?->getContent());
    }
}
