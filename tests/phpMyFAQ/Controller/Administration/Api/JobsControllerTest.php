<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\JobDriver;
use phpMyFAQ\Queue\Runner\WebCronToken;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Security\AccessControlTestTrait;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Strings;
use phpMyFAQ\Translation;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(JobsController::class)]
#[UsesNamespace('phpMyFAQ')]
final class JobsControllerTest extends TestCase
{
    use AccessControlTestTrait;

    private Session $session;

    private bool $nativeSessionWasActive = false;

    protected function setUp(): void
    {
        parent::setUp();

        Token::resetInstanceForTests();
        Strings::init();
        Translation::create()
            ->setTranslationsDir(PMF_TRANSLATION_DIR)
            ->setDefaultLanguage('en')
            ->setCurrentLanguage('en')
            ->setMultiByteLanguage();

        $this->session = new Session(new MockArraySessionStorage());
        $this->nativeSessionWasActive = session_status() === PHP_SESSION_ACTIVE;
    }

    protected function tearDown(): void
    {
        Token::resetInstanceForTests();
        unset($_COOKIE['pmf-csrf-token-' . substr(md5('jobs'), 0, 10)]);
        if (!$this->nativeSessionWasActive && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        parent::tearDown();
    }

    /**
     * @param list<PermissionType> $granted
     */
    private function container(bool $loggedIn = true, array $granted = [PermissionType::CONFIGURATION_EDIT, PermissionType::BACKUP]): ContainerInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => in_array(
                $right,
                array_map(static fn(PermissionType $type): string => $type->value, $granted),
                true,
            ));

        $currentUser = $this->createStub(CurrentUser::class);
        $currentUser->perm = $permission;
        $currentUser->method('isLoggedIn')->willReturn($loggedIn);
        $currentUser->method('getUserId')->willReturn(42);

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(fn(string $id) => match ($id) {
                'phpmyfaq.configuration' => $this->createStub(Configuration::class),
                'phpmyfaq.user.current_user' => $currentUser,
                'session' => $this->session,
                default => null,
            });

        return $container;
    }

    /**
     * @param list<PermissionType> $granted
     */
    private function controller(
        ?JobDriver $driver = null,
        ?DatabaseTransport $transport = null,
        ?WebCronToken $token = null,
        ?DatabaseMessageBus $messageBus = null,
        bool $loggedIn = true,
        array $granted = [PermissionType::CONFIGURATION_EDIT, PermissionType::BACKUP],
    ): JobsController {
        $controller = new JobsController(
            $driver ?? $this->createStub(JobDriver::class),
            $transport ?? $this->createStub(DatabaseTransport::class),
            $token ?? $this->createStub(WebCronToken::class),
            $messageBus ?? new DatabaseMessageBus($this->createStub(DatabaseTransport::class)),
        );
        $controller->setContainer($this->container($loggedIn, $granted));

        return $controller;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function jsonRequest(array $body): Request
    {
        return Request::create('/', 'POST', content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function csrf(): string
    {
        Token::resetInstanceForTests();
        $token = Token::getInstance($this->session)->getTokenString('jobs');
        $_COOKIE['pmf-csrf-token-' . substr(md5('jobs'), 0, 10)] = $token;

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testAdvanceReturnsTheDriverResult(): void
    {
        $driver = $this->createMock(JobDriver::class);
        $driver
            ->expects($this->once())
            ->method('advance')
            ->with(12)
            ->willReturn(['status' => 'continue', 'done' => 3, 'total' => 8]);

        $response = $this->controller(driver: $driver, granted: [])->advance(
            $this->jsonRequest(['csrf' => $this->csrf()]),
            12,
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['status' => 'continue', 'done' => 3, 'total' => 8], $this->decode($response));
    }

    public function testAdvanceWithAWrongOrMissingCsrfTokenIsRejectedAndRunsNothing(): void
    {
        $driver = $this->createMock(JobDriver::class);
        $driver->expects($this->never())->method('advance');
        $controller = $this->controller(driver: $driver);

        foreach ([['csrf' => 'wrong'], ['other' => 1]] as $body) {
            $response = $controller->advance($this->jsonRequest($body), 12);

            $this->assertSame(401, $response->getStatusCode());
            $this->assertSame(['error' => Translation::get(key: 'msgNoPermission')], $this->decode($response));
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stateChangingRoutes(): array
    {
        return ['retry' => ['retry'], 'discard' => ['discard'], 'rotate' => ['rotateToken'], 'backup' => ['startBackup']];
    }

    #[DataProvider('stateChangingRoutes')]
    public function testAMissingCsrfKeyIsRejectedOnEveryStateChangingRoute(string $route): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->never())->method('retryFailed');
        $transport->expects($this->never())->method('discard');
        $transport->expects($this->never())->method('enqueue');
        $token = $this->createMock(WebCronToken::class);
        $token->expects($this->never())->method('rotate');
        $controller = $this->controller(
            transport: $transport,
            token: $token,
            messageBus: new DatabaseMessageBus($transport),
        );
        $request = $this->jsonRequest(['type' => 'logs']);

        $response = in_array($route, ['retry', 'discard'], true)
            ? $controller->{$route}($request, 12)
            : $controller->{$route}($request);

        $this->assertSame(401, $response->getStatusCode());
    }

    public function testTheSessionIsSavedBeforeTheDriverRuns(): void
    {
        $events = [];
        $requestSession = $this->createMock(Session::class);
        $requestSession->method('isStarted')->willReturn(true);
        $requestSession->method('save')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'save';
        });
        $driver = $this->createStub(JobDriver::class);
        $driver->method('advance')->willReturnCallback(static function () use (&$events): array {
            $events[] = 'advance';

            return ['status' => 'finished', 'done' => 0, 'total' => 0];
        });
        $request = $this->jsonRequest(['csrf' => $this->csrf()]);
        $request->setSession($requestSession);

        $this->controller(driver: $driver)->advance($request, 12);

        $this->assertSame(['save', 'advance'], $events);
    }

    public function testAdvanceDoesNotStartASessionForARequestWithout(): void
    {
        $driver = $this->createStub(JobDriver::class);
        $driver->method('advance')->willReturn(['status' => 'finished', 'done' => 0, 'total' => 0]);
        $request = $this->jsonRequest(['csrf' => $this->csrf()]);

        $this->controller(driver: $driver)->advance($request, 12);

        $this->assertFalse($request->hasSession(skipIfUninitialized: true));
        $this->assertSame($this->nativeSessionWasActive, session_status() === PHP_SESSION_ACTIVE);
    }

    public function testNoRouteIsOpenToAnAnonymousUser(): void
    {
        $driver = $this->createMock(JobDriver::class);
        $driver->expects($this->never())->method('advance');
        $driver->expects($this->never())->method('progress');
        $controller = $this->controller(driver: $driver, loggedIn: false);
        $container = $this->container(loggedIn: false);
        $controller->setContainer($container);
        $request = $this->jsonRequest(['csrf' => $this->csrf(), 'type' => 'logs']);

        foreach ([
            fn() => $this->callWithAccessControl($controller, 'advance', $container, $request, 12),
            function () use ($controller, $container, $request) {
                $this->enforceAccessControl($controller, 'show', $container, $request);

                return $controller->show(12);
            },
            fn() => $this->callWithAccessControl($controller, 'retry', $container, $request, 12),
            fn() => $this->callWithAccessControl($controller, 'discard', $container, $request, 12),
            fn() => $this->callWithAccessControl($controller, 'rotateToken', $container, $request),
            fn() => $this->callWithAccessControl($controller, 'startBackup', $container, $request),
        ] as $call) {
            try {
                $call();
                $this->fail('An anonymous user must be rejected.');
            } catch (UnauthorizedHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testShowNeverAdvances(): void
    {
        $driver = $this->createMock(JobDriver::class);
        $driver->expects($this->never())->method('advance');
        $driver->method('progress')->willReturn(['status' => 'continue', 'done' => 1, 'total' => 2]);

        $response = $this->controller(driver: $driver, granted: [])->show(12);

        $this->assertSame(['status' => 'continue', 'done' => 1, 'total' => 2], $this->decode($response));
    }

    public function testRetryRequeuesAFailedJob(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->once())->method('retryFailed')->with(12)->willReturn(true);

        $response = $this->controller(transport: $transport)->retry($this->jsonRequest(['csrf' => $this->csrf()]), 12);

        $this->assertSame(['success' => true], $this->decode($response));
    }

    public function testRetryOfAJobThatIsNotFailedIs404(): void
    {
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('retryFailed')->willReturn(false);

        $response = $this->controller(transport: $transport)->retry($this->jsonRequest(['csrf' => $this->csrf()]), 12);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            ['error' => sprintf(Translation::getString(key: 'msgQueueJobNotFailed'), 12)],
            $this->decode($response),
        );
        $this->assertStringContainsString('12', $this->decode($response)['error']);
    }

    public function testDiscardDeletesAFailedJob(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->once())->method('discard')->with(12)->willReturn(true);

        $response = $this->controller(transport: $transport)->discard(
            $this->jsonRequest(['csrf' => $this->csrf()]),
            12,
        );

        $this->assertSame(['success' => true], $this->decode($response));
    }

    public function testDiscardOfAJobThatIsNotFailedIs404(): void
    {
        $transport = $this->createStub(DatabaseTransport::class);
        $transport->method('discard')->willReturn(false);

        $response = $this->controller(transport: $transport)->discard(
            $this->jsonRequest(['csrf' => $this->csrf()]),
            12,
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testStateChangingRoutesRejectAWrongCsrfTokenBeforeDoingAnything(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->never())->method('retryFailed');
        $transport->expects($this->never())->method('discard');
        $transport->expects($this->never())->method('enqueue');
        $token = $this->createMock(WebCronToken::class);
        $token->expects($this->never())->method('rotate');
        $controller = $this->controller(
            transport: $transport,
            token: $token,
            messageBus: new DatabaseMessageBus($transport),
        );
        $request = $this->jsonRequest(['csrf' => 'wrong', 'type' => 'logs']);

        foreach ([
            $controller->retry($request, 12),
            $controller->discard($request, 12),
            $controller->rotateToken($request),
            $controller->startBackup($request),
        ] as $response) {
            $this->assertSame(401, $response->getStatusCode());
        }
    }

    public function testRetryDiscardAndRotateNeedTheConfigurationPermission(): void
    {
        $controller = $this->controller(granted: [PermissionType::BACKUP]);
        $container = $this->container(granted: [PermissionType::BACKUP]);
        $controller->setContainer($container);
        $request = $this->jsonRequest(['csrf' => $this->csrf()]);

        foreach ([
            fn() => $this->callWithAccessControl($controller, 'retry', $container, $request, 12),
            fn() => $this->callWithAccessControl($controller, 'discard', $container, $request, 12),
            fn() => $this->callWithAccessControl($controller, 'rotateToken', $container, $request),
        ] as $call) {
            try {
                $call();
                $this->fail('A user without the configuration permission must be rejected.');
            } catch (ForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStartBackupNeedsTheBackupPermission(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->never())->method('enqueue');
        $controller = $this->controller(
            messageBus: new DatabaseMessageBus($transport),
            granted: [PermissionType::CONFIGURATION_EDIT],
        );
        $container = $this->container(granted: [PermissionType::CONFIGURATION_EDIT]);
        $controller->setContainer($container);

        $this->expectException(ForbiddenException::class);
        $this->callWithAccessControl(
            $controller,
            'startBackup',
            $container,
            $this->jsonRequest(['csrf' => $this->csrf(), 'type' => 'logs']),
        );
    }

    public function testRotateReturnsTheNewToken(): void
    {
        $token = $this->createMock(WebCronToken::class);
        $token->expects($this->once())->method('rotate')->willReturn(str_repeat('ab', 32));

        $response = $this->controller(token: $token)->rotateToken($this->jsonRequest(['csrf' => $this->csrf()]));

        $this->assertSame(['token' => str_repeat('ab', 32)], $this->decode($response));
    }

    public function testStartBackupEnqueuesTheJobAndReturnsIdAndToken(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->expects($this->once())
            ->method('enqueue')
            ->with($this->stringContains('BackupMessage'), [], 'backup', null, 0)
            ->willReturn(77);

        $response = $this->controller(messageBus: new DatabaseMessageBus($transport))->startBackup(
            $this->jsonRequest(['csrf' => $this->csrf(), 'type' => 'content']),
        );

        $body = $this->decode($response);
        $this->assertSame(77, $body['jobId']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $body['token']);
    }

    public function testStartBackupRejectsAnUnknownType(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->never())->method('enqueue');

        $response = $this->controller(messageBus: new DatabaseMessageBus($transport))->startBackup(
            $this->jsonRequest(['csrf' => $this->csrf(), 'type' => 'everything']),
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['error' => Translation::get(key: 'msgBackupTypeInvalid')], $this->decode($response));
    }
}
