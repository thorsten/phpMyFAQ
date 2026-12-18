<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\ObjectAccess;

use LogicException;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\Security\AccessOutcome;
use phpMyFAQ\User\CurrentUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(ObjectAccessDecision::class)]
#[UsesNamespace('phpMyFAQ')]
final class ObjectAccessDecisionTest extends TestCase
{
    public function testAGuestIsUnauthenticatedAndNeverAskedForRights(): void
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->expects($this->never())->method('hasPermission');
        $permission->expects($this->never())->method('getScopeForRight');

        $verdict = self::decision()->decide(
            $this->user($permission, loggedIn: false),
            FaqAction::Edit,
            Placement::in([1], 'en'),
        );

        self::assertSame(AccessOutcome::Unauthenticated, $verdict->outcome);
        self::assertSame('User is not authenticated.', $verdict->reason);
    }

    public function testAUserWithoutTheRightOfTheActionIsForbiddenByName(): void
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(false);
        $permission->expects($this->never())->method('getScopeForRight');

        $verdict = self::decision()->decide($this->user($permission), FaqAction::Publish, Placement::in([1], 'en'));

        self::assertSame(AccessOutcome::Forbidden, $verdict->outcome);
        self::assertSame('User has no "FAQ_PUBLISH" permission.', $verdict->reason);
    }

    public function testEverySubjectHasToBeGranted(): void
    {
        $permission = $this->permissionWithScope(RightScope::ofGrants(new RightGrant([1])));

        $verdict = self::decision(Placement::in([1], 'en'))->decide(
            $this->user($permission),
            FaqAction::Edit,
            new StoredFaq(5),
            Placement::in([2], 'en'),
        );

        self::assertSame('User has no "FAQ_EDIT" permission for category 2 in language "en".', $verdict->reason);
    }

    public function testAllSubjectsGranted(): void
    {
        $permission = $this->permissionWithScope(RightScope::unrestricted());

        $verdict = self::decision(Placement::in([1], 'en'))->decide(
            $this->user($permission),
            FaqAction::Edit,
            new StoredFaq(5),
            Placement::in([2], 'en'),
        );

        self::assertSame(AccessOutcome::Granted, $verdict->outcome);
    }

    public function testTheScopeOfARightIsLoadedOncePerUser(): void
    {
        $permission = $this->createMock(PermissionInterface::class);
        $permission->expects($this->once())->method('hasPermission')->willReturn(true);
        $permission
            ->expects($this->once())
            ->method('getScopeForRight')
            ->with(42, PermissionType::FAQ_PUBLISH->value)
            ->willReturn(RightScope::unrestricted());

        $decision = self::decision();
        $user = $this->user($permission);

        $decision->decide($user, FaqAction::Publish, Placement::in([1], 'en'));
        $decision->decide($user, FaqAction::Publish, Placement::in([2], 'en'));
    }

    /**
     * The API swaps the current user for the credential owner within one request, so the
     * remembered scope must belong to the user it was looked up for.
     */
    public function testOneDecisionAnswersTwoUsersEachFromTheirOwnScope(): void
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission
            ->method('getScopeForRight')
            ->willReturnCallback(static fn(int $userId): RightScope => RightScope::ofGrants(new RightGrant([
                $userId === 42 ? 1 : 2,
            ])));

        $decision = self::decision();
        $first = $this->user($permission);
        $second = $this->user($permission, userId: 7);

        self::assertSame(AccessOutcome::Granted, $decision->decide(
            $first,
            FaqAction::Edit,
            Placement::in([1], 'en'),
        )->outcome);
        self::assertSame(
            'User has no "FAQ_EDIT" permission for category 1 in language "en".',
            $decision->decide($second, FaqAction::Edit, Placement::in([1], 'en'))->reason,
        );
        self::assertSame(AccessOutcome::Granted, $decision->decide(
            $second,
            FaqAction::Edit,
            Placement::in([2], 'en'),
        )->outcome);
    }

    public function testOneDecisionAnswersTwoRightsEachFromTheirOwnScope(): void
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission
            ->method('getScopeForRight')
            ->willReturnCallback(static fn(int $userId, mixed $right): RightScope => RightScope::ofGrants(new RightGrant([
                $right === PermissionType::FAQ_EDIT->value ? 1 : 2,
            ])));

        $decision = self::decision();
        $user = $this->user($permission);

        self::assertSame(AccessOutcome::Granted, $decision->decide(
            $user,
            FaqAction::Edit,
            Placement::in([1], 'en'),
        )->outcome);
        self::assertSame(
            'User has no "FAQ_DELETE" permission for category 1 in language "en".',
            $decision->decide($user, FaqAction::Delete, Placement::in([1], 'en'))->reason,
        );
        self::assertSame(AccessOutcome::Granted, $decision->decide(
            $user,
            FaqAction::Delete,
            Placement::in([2], 'en'),
        )->outcome);
    }

    public function testAnUnsupportedLanguageIsGrantedToASuperAdminOnly(): void
    {
        $permission = $this->permissionWithScope(RightScope::unrestricted());

        self::assertSame(AccessOutcome::Forbidden, self::decision()->decide(
            $this->user($permission),
            FaqAction::Edit,
            Placement::in([1], 'xx'),
        )->outcome);
        self::assertSame(AccessOutcome::Granted, self::decision()->decide(
            $this->user($permission, superAdmin: true),
            FaqAction::Edit,
            Placement::in([1], 'xx'),
        )->outcome);
    }

    public function testASubjectNoVoterSupportsIsAProgrammingError(): void
    {
        $permission = $this->createStub(PermissionInterface::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'No object voter supports phpMyFAQ\Security\ObjectAccess\CategoryAction::Edit on '
            . 'phpMyFAQ\Security\ObjectAccess\StoredFaq.',
        );

        self::decision()->decide($this->user($permission, loggedIn: false), CategoryAction::Edit, new StoredFaq(1));
    }

    /**
     * Only the edit action is judged for the whole category tree. Any other action on it is a
     * programming error, even for a SuperAdmin: neither granted nor silently refused.
     */
    public function testDeletingTheWholeCategoryTreeIsAProgrammingError(): void
    {
        $permission = $this->permissionWithScope(RightScope::unrestricted());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'No object voter supports phpMyFAQ\Security\ObjectAccess\CategoryAction::Delete on '
            . 'phpMyFAQ\Security\ObjectAccess\WholeCategoryTree.',
        );

        self::decision()->decide(
            $this->user($permission, superAdmin: true),
            CategoryAction::Delete,
            new WholeCategoryTree(),
        );
    }

    public function testADecisionNeedsASubject(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('An object access decision needs at least one subject.');

        self::decision()->decide($this->user($this->createStub(PermissionInterface::class)), FaqAction::Edit);
    }

    private static function decision(Placement ...$storedPlacements): ObjectAccessDecision
    {
        return ObjectAccessDecision::withResolver(new FixedPlacements(...$storedPlacements));
    }

    private function permissionWithScope(RightScope $scope): PermissionInterface
    {
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('hasPermission')->willReturn(true);
        $permission->method('getScopeForRight')->willReturn($scope);

        return $permission;
    }

    private function user(
        PermissionInterface $permission,
        bool $loggedIn = true,
        bool $superAdmin = false,
        int $userId = 42,
    ): CurrentUser {
        $user = $this->createStub(CurrentUser::class);
        $user->perm = $permission;
        $user->method('isLoggedIn')->willReturn($loggedIn);
        $user->method('getUserId')->willReturn($userId);
        $user->method('isSuperAdmin')->willReturn($superAdmin);

        return $user;
    }
}
