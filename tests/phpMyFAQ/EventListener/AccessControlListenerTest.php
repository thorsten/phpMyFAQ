<?php

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Configuration;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\Fixtures\CredentialOwnerFixtureController;
use phpMyFAQ\Security\Fixtures\DeclaredFixtureController;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(AccessControlListener::class)]
#[UsesClass(ForbiddenException::class)]
#[UsesNamespace('phpMyFAQ\Security')]
final class AccessControlListenerTest extends TestCase
{
    private TestHandler $log;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
    }

    public function testPublicRoutePassesForGuest(): void
    {
        $this->dispatch([new DeclaredFixtureController(), 'open'], $this->user(loggedIn: false));

        $this->addToAssertionCount(1);
    }

    public function testGuestIsUnauthenticated(): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->expectExceptionMessage('User is not authenticated.');

        $this->dispatch([new DeclaredFixtureController(), 'loginOnly'], $this->user(loggedIn: false));
    }

    public function testUserWithoutRightIsForbidden(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "FAQ_EDIT" permission.');

        $this->dispatch([new DeclaredFixtureController(), 'needsBoth'], $this->user(true, PermissionType::FAQ_ADD));
    }

    public function testUserWithRightsPasses(): void
    {
        $this->dispatch(
            [new DeclaredFixtureController(), 'needsBoth'],
            $this->user(true, PermissionType::FAQ_ADD, PermissionType::FAQ_EDIT),
        );

        $this->addToAssertionCount(1);
    }

    public function testUndeclaredRouteIsRefusedAndLogged(): void
    {
        try {
            $this->dispatch(
                [new DeclaredFixtureController(), 'undeclared'],
                $this->user(true, PermissionType::FAQ_ADD),
            );
            self::fail('An undeclared route must be refused.');
        } catch (ForbiddenException $exception) {
            self::assertSame('Access to this route is not declared.', $exception->getMessage());
        }

        self::assertTrue($this->log->hasWarningThatContains(DeclaredFixtureController::class . '::undeclared'));
    }

    public function testAmbiguousRouteIsRefused(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->dispatch([new DeclaredFixtureController(), 'twoAccessAttributes'], $this->user(loggedIn: true));
    }

    public function testInvalidAttributeArgumentsAreRefused(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->dispatch([new DeclaredFixtureController(), 'grantWithoutRight'], $this->user(loggedIn: true));
    }

    public function testClosureControllerIsRefused(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->dispatch(static fn(): string => 'closure', $this->user(loggedIn: true));
    }

    public function testInvokableControllerWithoutDeclarationIsRefused(): void
    {
        $controller = new class {
            public function __invoke(): string
            {
                return 'invoked';
            }
        };

        $this->expectException(ForbiddenException::class);

        $this->dispatch($controller, $this->user(loggedIn: true));
    }

    public function testApiTokenIsRequired(): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->expectExceptionMessage('"x-pmf-token" is not valid.');

        $this->dispatch(
            [new DeclaredFixtureController(), 'tokenAndRight'],
            $this->user(true, PermissionType::BACKUP),
            apiClientToken: 'secret',
        );
    }

    public function testWrongApiTokenIsRefused(): void
    {
        $this->expectException(UnauthorizedHttpException::class);

        $this->dispatch(
            [new DeclaredFixtureController(), 'tokenAndRight'],
            $this->user(true, PermissionType::BACKUP),
            apiClientToken: 'secret',
            headers: ['HTTP_X_PMF_TOKEN' => 'wrong'],
        );
    }

    public function testApiTokenIsRefusedWhenNoTokenIsConfigured(): void
    {
        $this->expectException(UnauthorizedHttpException::class);

        $this->dispatch(
            [new DeclaredFixtureController(), 'tokenAndRight'],
            $this->user(true, PermissionType::BACKUP),
            apiClientToken: '',
            headers: ['HTTP_X_PMF_TOKEN' => ''],
        );
    }

    public function testValidApiTokenStillNeedsTheRight(): void
    {
        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('User has no "BACKUP" permission.');

        $this->dispatch(
            [new DeclaredFixtureController(), 'tokenAndRight'],
            $this->user(loggedIn: true),
            apiClientToken: 'secret',
            headers: ['HTTP_X_PMF_TOKEN' => 'secret'],
        );
    }

    public function testValidApiTokenAndRightPass(): void
    {
        $this->dispatch(
            [new DeclaredFixtureController(), 'tokenAndRight'],
            $this->user(true, PermissionType::BACKUP),
            apiClientToken: 'secret',
            headers: ['HTTP_X_PMF_TOKEN' => 'secret'],
        );

        $this->addToAssertionCount(1);
    }

    public function testAccessIsDecidedForTheOwnerOfTheApiCredential(): void
    {
        $owner = $this->user(loggedIn: true);
        $sessionUser = $this->user(true, PermissionType::FAQ_ADD);
        $controller = new CredentialOwnerFixtureController($owner);

        try {
            $this->dispatch([$controller, 'create'], $sessionUser);
            self::fail('The owner of the credential lacks the right.');
        } catch (ForbiddenException $exception) {
            self::assertSame('User has no "FAQ_ADD" permission.', $exception->getMessage());
        }

        self::assertSame(ApiKeyScope::FAQ_WRITE, $controller->requestedScope);
    }

    public function testOwnerOfTheApiCredentialWithRightPasses(): void
    {
        $controller = new CredentialOwnerFixtureController($this->user(true, PermissionType::FAQ_ADD));

        $this->dispatch([$controller, 'create'], $this->user(loggedIn: false));

        $this->addToAssertionCount(1);
    }

    public function testApiCredentialOnAControllerThatCannotActForAnOwnerIsAProgrammingError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ActsForApiCredentialOwner');

        $this->dispatch([new DeclaredFixtureController(), 'credentialAndRight'], $this->user(loggedIn: true));
    }

    public function testAMissingCurrentUserServiceIsAProgrammingError(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn(null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('CurrentUser service not found in container.');

        $this->dispatchWithContainer([new DeclaredFixtureController(), 'open'], $container);
    }

    public function testAMissingConfigurationServiceIsAProgrammingError(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn(null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Configuration service not found in container.');

        $this->dispatchWithContainer([new DeclaredFixtureController(), 'tokenAndRight'], $container);
    }

    private function dispatchWithContainer(callable $controller, ContainerInterface $container): void
    {
        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
        );

        new AccessControlListener($container)->onKernelController($event);
    }

    /**
     * @param array<string, string> $headers
     */
    private function dispatch(
        callable $controller,
        CurrentUser $sessionUser,
        string $apiClientToken = '',
        array $headers = [],
    ): void {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturn($apiClientToken);
        $configuration->method('getLogger')->willReturn(new Logger('test', [$this->log]));

        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id): ?object => match ($id) {
                'phpmyfaq.configuration' => $configuration,
                'phpmyfaq.user.current_user' => $sessionUser,
                default => null,
            });

        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            new Request(server: $headers),
            HttpKernelInterface::MAIN_REQUEST,
        );

        new AccessControlListener($container)->onKernelController($event);
    }

    private function user(bool $loggedIn, PermissionType ...$held): CurrentUser
    {
        $heldValues = array_map(static fn(PermissionType $right): string => $right->value, $held);

        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => in_array($right, $heldValues, true));

        $user = $this->createStub(CurrentUser::class);
        $user->perm = $permission;
        $user->method('isLoggedIn')->willReturn($loggedIn);
        $user->method('getUserId')->willReturn(42);

        return $user;
    }
}
