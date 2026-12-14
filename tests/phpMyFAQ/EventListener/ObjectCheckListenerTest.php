<?php

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use LogicException;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Security\Fixtures\ObjectCheckFixtureController;
use phpMyFAQ\Security\ObjectAccess\FaqAction;
use phpMyFAQ\Security\ObjectAccess\ObjectAccessLog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(ObjectCheckListener::class)]
#[UsesNamespace('phpMyFAQ\Security')]
final class ObjectCheckListenerTest extends TestCase
{
    public function testTheControllerGetsTheLogOfItsRequest(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();

        $this->listener()->onKernelController($this->controllerEvent($controller, 'update', $request));

        self::assertInstanceOf(ObjectAccessLog::class, $controller->log);
        self::assertSame($controller->log, $request->attributes->get(ObjectCheckListener::LOG_ATTRIBUTE));
    }

    public function testASuccessfulResponseThatAskedWhatItDeclaresPasses(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $listener = $this->listener();

        $listener->onKernelController($this->controllerEvent($controller, 'update', $request));
        $controller->log?->record(FaqAction::Edit);
        $listener->onKernelResponse($this->responseEvent($request, 200));

        $this->addToAssertionCount(1);
    }

    public function testASuccessfulResponseThatDidNotAskIsRefusedAndLogged(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('::update declares #[ChecksObject(FaqAction::Edit)]'),
                ['controller' => ObjectCheckFixtureController::class . '::update'],
            );
        $listener = $this->listener($logger);

        $listener->onKernelController($this->controllerEvent($controller, 'update', $request));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('answered without asking for it');
        $listener->onKernelResponse($this->responseEvent($request, 302));
    }

    public function testAnErrorResponseIsNotJudged(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $listener = $this->listener();

        $listener->onKernelController($this->controllerEvent($controller, 'update', $request));
        $listener->onKernelResponse($this->responseEvent($request, 400));
        $listener->onKernelResponse($this->responseEvent($request, 500));

        $this->addToAssertionCount(1);
    }

    public function testAnUndeclaredQuestionIsRefused(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $listener = $this->listener();

        $listener->onKernelController($this->controllerEvent($controller, 'undeclared', $request));
        $controller->log?->record(FaqAction::Delete);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('asked for FaqAction::Delete without declaring it');
        $listener->onKernelResponse($this->responseEvent($request, 200));
    }

    public function testASubRequestIsIgnored(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $listener = $this->listener();

        $listener->onKernelController($this->controllerEvent(
            $controller,
            'update',
            $request,
            HttpKernelInterface::SUB_REQUEST,
        ));

        self::assertNull($controller->log);
        self::assertFalse($request->attributes->has(ObjectCheckListener::LOG_ATTRIBUTE));

        $listener->onKernelResponse($this->responseEvent($request, 200));
    }

    public function testAResponseWithoutAControllerIsIgnored(): void
    {
        $this->listener()->onKernelResponse($this->responseEvent(new Request(), 200));

        $this->addToAssertionCount(1);
    }

    public function testAClosureControllerIsIgnored(): void
    {
        $request = new Request();
        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            static fn(): Response => new Response(),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener()->onKernelController($event);

        self::assertFalse($request->attributes->has(ObjectCheckListener::LOG_ATTRIBUTE));
    }

    public function testAResponseBuiltFromAnExceptionIsNotJudged(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->never())->method('error');
        $listener = $this->listener($logger);

        $listener->onKernelController($this->controllerEvent($controller, 'update', $request));
        $listener->onKernelException(new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new \RuntimeException('denied'),
        ));
        $listener->onKernelResponse($this->redirectEvent($request));

        $this->addToAssertionCount(1);
    }

    public function testARealRedirectThatDidNotAskIsStillJudged(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $listener = $this->listener();

        $listener->onKernelController($this->controllerEvent($controller, 'update', $request));

        $this->expectException(LogicException::class);
        $listener->onKernelResponse($this->redirectEvent($request));
    }

    public function testInProductionAViolationIsOnlyLogged(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('answered without asking for it'),
                ['controller' => ObjectCheckFixtureController::class . '::update'],
            );
        $listener = $this->productionListener($logger);
        $response = new Response('saved', 200);

        $listener->onKernelController($this->controllerEvent($controller, 'update', $request));
        $event = new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        );
        $listener->onKernelResponse($event);

        self::assertSame($response, $event->getResponse());
        self::assertSame(200, $event->getResponse()->getStatusCode());
        self::assertSame('saved', $event->getResponse()->getContent());
    }

    public function testInProductionAnUndeclaredQuestionIsOnlyLogged(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with($this->stringContains('asked for FaqAction::Delete without declaring it'));
        $listener = $this->productionListener($logger);

        $listener->onKernelController($this->controllerEvent($controller, 'undeclared', $request));
        $controller->log?->record(FaqAction::Delete);
        $listener->onKernelResponse($this->responseEvent($request, 200));
    }

    public function testInDebugModeAViolationIsLoggedAndThrown(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())->method('error');
        $listener = new ObjectCheckListener($this->containerWith($logger), throwOnViolation: true);

        $listener->onKernelController($this->controllerEvent($controller, 'update', $request));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('answered without asking for it');
        $listener->onKernelResponse($this->responseEvent($request, 200));
    }

    public function testASubRequestExceptionDoesNotForgetTheRequestOfTheMainRequest(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $listener = $this->listener();

        $listener->onKernelController($this->controllerEvent($controller, 'update', $request));
        $listener->onKernelException(new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::SUB_REQUEST,
            new \RuntimeException('denied'),
        ));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('answered without asking for it');
        $listener->onKernelResponse($this->responseEvent($request, 200));
    }

    public function testTheResponseOfASubRequestIsNotJudged(): void
    {
        $controller = new ObjectCheckFixtureController();
        $request = new Request();
        $listener = $this->listener();

        $listener->onKernelController($this->controllerEvent($controller, 'update', $request));
        $listener->onKernelResponse(new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::SUB_REQUEST,
            new Response('', 200),
        ));

        $this->addToAssertionCount(1);
    }

    private function productionListener(Logger $logger): ObjectCheckListener
    {
        return new ObjectCheckListener($this->containerWith($logger), throwOnViolation: false);
    }

    private function containerWith(Logger $logger): ContainerInterface
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($logger);

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn($configuration);

        return $container;
    }

    private function redirectEvent(Request $request): ResponseEvent
    {
        return new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new RedirectResponse('/login'),
        );
    }

    private function listener(?Logger $logger = null): ObjectCheckListener
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getLogger')->willReturn($logger ?? $this->createStub(Logger::class));

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn($configuration);

        return new ObjectCheckListener($container);
    }

    private function controllerEvent(
        object $controller,
        string $method,
        Request $request,
        int $type = HttpKernelInterface::MAIN_REQUEST,
    ): ControllerEvent {
        return new ControllerEvent($this->createStub(HttpKernelInterface::class), [$controller, $method], $request, $type);
    }

    private function responseEvent(Request $request, int $status): ResponseEvent
    {
        return new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response('', $status),
        );
    }
}
