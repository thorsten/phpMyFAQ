<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(Delegator::class)]
#[UsesNamespace('phpMyFAQ')]
final class DelegatorTest extends TestCase
{
    public function testASuperAdminHoldsEveryRightUnrestrictedWhateverTheBackendSays(): void
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(false);
        $permission->method('getScopeForRight')->willReturn(RightScope::none());

        $delegator = Delegator::acting(1, true, $permission);

        self::assertTrue($delegator->holds(7));
        self::assertTrue($delegator->scopeOf(7)->isUnrestricted());
    }

    public function testAnyoneElseHoldsWhatTheBackendSays(): void
    {
        $scope = RightScope::ofGrants(new RightGrant(null, ['de']));
        $permission = $this->createStub(PermissionInterface::class);
        $permission
            ->method('hasPermission')
            ->willReturnCallback(static fn(int $userId, mixed $right): bool => $userId === 5 && $right === 7);
        $permission->method('getScopeForRight')->willReturn($scope);

        $delegator = Delegator::acting(5, false, $permission);

        self::assertTrue($delegator->holds(7));
        self::assertFalse($delegator->holds(8));
        self::assertSame($scope, $delegator->scopeOf(7));
        self::assertSame($permission, $delegator->permission());
    }

    public function testItIsBuiltFromTheCurrentUser(): void
    {
        $permission = $this->createStub(PermissionInterface::class);
        $user = $this->createStub(CurrentUser::class);
        $user->perm = $permission;
        $user->method('getUserId')->willReturn(9);
        $user->method('isSuperAdmin')->willReturn(true);

        $delegator = Delegator::of($user);

        self::assertSame(9, $delegator->userId);
        self::assertTrue($delegator->isSuperAdmin);
        self::assertSame($permission, $delegator->permission());
    }
}
