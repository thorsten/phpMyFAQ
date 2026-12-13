<?php

declare(strict_types=1);

namespace phpMyFAQ\Security;

use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\EventListener\AccessControlListener;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Security\Attribute\SuperAdmin;
use phpMyFAQ\Security\Fixtures\SuperAdminFixtureController;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(SuperAdmin::class)]
#[CoversClass(AccessDecision::class)]
#[UsesClass(AccessControlListener::class)]
#[UsesClass(AccessRequirement::class)]
#[UsesClass(AccessVerdict::class)]
#[UsesClass(ForbiddenException::class)]
#[UsesNamespace('phpMyFAQ\Security')]
final class SuperAdminAccessTest extends TestCase
{
    use AccessControlTestTrait;

    public function testTheAttributeDeclaresSuperAdminModeAndNoRight(): void
    {
        $attribute = new SuperAdmin();

        self::assertSame(AccessMode::SuperAdmin, $attribute->mode());
        self::assertSame([], $attribute->rights());
    }

    public function testAUserHoldingEveryRightIsRefusedWhenNotSuperAdmin(): void
    {
        $verdict = new AccessDecision()->decide($this->requirement(), $this->user(loggedIn: true, superAdmin: false));

        self::assertSame(AccessOutcome::Forbidden, $verdict->outcome);
        self::assertSame('User is not a super admin.', $verdict->reason);
    }

    public function testASuperAdminIsAdmitted(): void
    {
        $verdict = new AccessDecision()->decide($this->requirement(), $this->user(loggedIn: true, superAdmin: true));

        self::assertSame(AccessOutcome::Granted, $verdict->outcome);
    }

    public function testAGuestIsUnauthenticated(): void
    {
        $verdict = new AccessDecision()->decide($this->requirement(), $this->user(loggedIn: false, superAdmin: false));

        self::assertSame(AccessOutcome::Unauthenticated, $verdict->outcome);
    }

    public function testTheKernelListenerAnswers403ToAUserHoldingEveryRight(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->callWithAccessControl(
            new SuperAdminFixtureController(),
            'manage',
            $this->container($this->user(loggedIn: true, superAdmin: false)),
            new Request(),
        );
    }

    public function testTheKernelListenerLetsASuperAdminThrough(): void
    {
        $result = $this->callWithAccessControl(
            new SuperAdminFixtureController(),
            'manage',
            $this->container($this->user(loggedIn: true, superAdmin: true)),
            new Request(),
        );

        self::assertSame('managed', $result);
    }

    public function testTheKernelListenerAnswers401ToAGuest(): void
    {
        $this->expectException(UnauthorizedHttpException::class);

        $this->callWithAccessControl(
            new SuperAdminFixtureController(),
            'manage',
            $this->createGuestContainer(),
            new Request(),
        );
    }

    private function requirement(): AccessRequirement
    {
        return AccessRequirement::ofControllerMethod(SuperAdminFixtureController::class, 'manage');
    }

    /**
     * The permission object answers every right with yes: only the super admin flag differs.
     */
    private function user(bool $loggedIn, bool $superAdmin): CurrentUser
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);

        $user = $this->createStub(CurrentUser::class);
        $user->perm = $permission;
        $user->method('isLoggedIn')->willReturn($loggedIn);
        $user->method('isSuperAdmin')->willReturn($superAdmin);
        $user->method('getUserId')->willReturn(42);

        return $user;
    }

    private function container(CurrentUser $user): ContainerInterface
    {
        $container = $this->createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturnCallback(static fn(string $id): ?CurrentUser => $id === 'phpmyfaq.user.current_user'
                ? $user
                : null);

        return $container;
    }
}
