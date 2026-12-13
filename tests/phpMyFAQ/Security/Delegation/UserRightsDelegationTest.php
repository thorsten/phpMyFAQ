<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\PermissionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(UserRightsDelegation::class)]
#[UsesNamespace('phpMyFAQ')]
final class UserRightsDelegationTest extends TestCase
{
    use DelegationFixtures;

    private function delegation(): UserRightsDelegation
    {
        return new UserRightsDelegation();
    }

    public function testASuperAdminReplacesUserRights(): void
    {
        $target = $this->account(50);

        $outcome = $this->delegation()->replaceUserRights($this->superAdmin(), $target, [$this->add, $this->edit]);

        self::assertTrue($outcome->isDone());
        self::assertEqualsCanonicalizing([$this->add, $this->edit], $this->store->getUserRights(50));
    }

    public function testAGrantThatCannotBeStoredFailsTheReplacement(): void
    {
        $target = $this->account(50);
        $permission = $this
            ->getMockBuilder(MediumPermission::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['grantUserRight'])
            ->getMock();
        $permission->expects($this->once())->method('grantUserRight')->with(50, $this->add)->willReturn(false);
        $target->perm = $permission;

        $outcome = $this->delegation()->replaceUserRights($this->superAdmin(), $target, [$this->add]);

        self::assertTrue($outcome->isFailed());
        self::assertFalse($outcome->isDone());
    }

    public function testARightThatIsNotHeldIsNotHandedOutAndNothingIsWritten(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, [$this->add, $this->edit]);

        self::assertSame(Refusal::RightNotHeld, $outcome->verdict()->refusal());
        self::assertSame([$this->add], $this->store->getUserRights(50));
    }

    /** Advisory 2026-11-16: an empty list must not strip a target the acting user does not cover. */
    public function testAnEmptyListDoesNotStripATargetHoldingARightTheDelegatorLacks(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->edit);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, []);

        self::assertSame(Refusal::TargetRightsNotHeld, $outcome->verdict()->refusal());
        self::assertSame([$this->edit], $this->store->getUserRights(50));
    }

    /** Advisory 2026-10-03: a right the save keeps keeps its language restriction. */
    public function testAKeptRightKeepsItsLanguageRestriction(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $this->store->setUserLanguageRestrictions(50, $this->add, ['fr']);

        $outcome = $this->delegation()->replaceUserRights($this->superAdmin(), $target, [$this->add, $this->edit]);

        self::assertTrue($outcome->isDone());
        self::assertSame(['fr'], $this->store->getUserLanguageRestrictions(50, $this->add));
        self::assertSame([], $this->store->getUserLanguageRestrictions(50, $this->edit));
    }

    public function testANewRightIsHandedOutInTheDelegatorsLanguagesOnly(): void
    {
        $target = $this->account(50);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, [$this->add]);

        self::assertTrue($outcome->isDone());
        self::assertSame([$this->add], $this->store->getUserRights(50));
        self::assertSame(['de'], $this->store->getUserLanguageRestrictions(50, $this->add));
    }

    public function testARightIsNotTakenAwayFromATargetHoldingItInAWiderScope(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, []);

        self::assertSame(Refusal::ChangeExceedsScope, $outcome->verdict()->refusal());
        self::assertSame([$this->add], $this->store->getUserRights(50));
    }

    public function testAPrivilegedTargetIsNotTouched(): void
    {
        $target = $this->account(50, 'protected');
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertSame(
            Refusal::TargetPrivileged,
            $this->delegation()->replaceUserRights($delegator, $target, [$this->add])->verdict()->refusal(),
        );
        self::assertSame([], $this->store->getUserRights(50));
    }

    public function testRestrictingARightTheTargetDoesNotHoldIsAHandOut(): void
    {
        $target = $this->account(50);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        self::assertTrue($this->delegation()->restrictUserRight($delegator, $target, $this->add, ['de'])->isDone());
        self::assertSame(
            Refusal::HandOutExceedsScope,
            $this->delegation()->restrictUserRight($delegator, $target, $this->add, [])->verdict()->refusal(),
        );
        self::assertSame(['de'], $this->store->getUserLanguageRestrictions(50, $this->add));
    }

    /**
     * A permission backend without restrictions fails the restriction before anything is written.
     */
    public function testRestrictingARightWithoutRestrictionSupportFailsBeforeWriting(): void
    {
        $target = $this->account(50);
        $permission = $this->createStub(PermissionInterface::class);
        $permission->method('checkUserRight')->willReturn(true);
        $target->perm = $permission;

        $outcome = $this->delegation()->restrictUserRight($this->superAdmin(), $target, $this->add, ['de']);

        self::assertTrue($outcome->isFailed());
        self::assertFalse($outcome->mayHaveWritten());
    }

    public function testRestrictingAHeldRightIsJudgedByWhatChanges(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $this->store->setUserLanguageRestrictions(50, $this->add, ['de', 'fr']);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de', 'en']]);

        self::assertTrue($this->delegation()->restrictUserRight($delegator, $target, $this->add, ['en', 'fr'])->isDone());
        self::assertSame(
            Refusal::ChangeExceedsScope,
            $this->delegation()->restrictUserRight($delegator, $target, $this->add, ['en'])->verdict()->refusal(),
        );
        self::assertEqualsCanonicalizing(['en', 'fr'], $this->store->getUserLanguageRestrictions(50, $this->add));
    }

    public function testOnlyAHolderMayHandOutUserRights(): void
    {
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertTrue($this->delegation()->mayHandOutUserRights($delegator, [$this->add])->isAllowed());
        self::assertSame(
            Refusal::RightNotHeld,
            $this->delegation()->mayHandOutUserRights($delegator, [$this->add, $this->edit])->refusal(),
        );
        self::assertTrue($this->delegation()->mayHandOutUserRights($this->superAdmin(), [$this->edit])->isAllowed());
    }

    public function testARestrictedHolderMayNotHandOutAUserRightUnrestricted(): void
    {
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        self::assertTrue($this->delegation()->mayHandOutUserRight($delegator, $this->add, ['de'])->isAllowed());
        self::assertSame(
            Refusal::HandOutExceedsScope,
            $this->delegation()->mayHandOutUserRight($delegator, $this->add, [])->refusal(),
        );
    }

    public function testARightTheSaveKeepsKeepsItsRestrictionForARestrictedDelegator(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $this->store->setUserLanguageRestrictions(50, $this->add, ['fr']);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, [$this->add]);

        self::assertTrue($outcome->isDone());
        self::assertSame([$this->add], $this->store->getUserRights(50));
        self::assertSame(['fr'], $this->store->getUserLanguageRestrictions(50, $this->add));
    }

    public function testARightHeldOnlyThroughACategoryRestrictedGroupIsNotHandedOut(): void
    {
        $target = $this->account(50);
        $this->account(60);
        $groupId = $this->store->addGroup(['name' => 'Editors', 'description' => '', 'auto_join' => 0]);
        $this->store->grantGroupRight($groupId, $this->add);
        $this->store->setCategoryRestrictions($groupId, $this->add, [1]);
        $this->store->addToGroup(60, $groupId);
        $delegator = Delegator::acting(60, false, new MediumPermission($this->configuration));

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, [$this->add]);

        self::assertSame(Refusal::HandOutExceedsScope, $outcome->verdict()->refusal());
        self::assertSame([], $this->store->getUserRights(50));
    }

    public function testARightIsTakenAwayFromATargetHoldingItInAScopeTheDelegatorCovers(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $this->store->setUserLanguageRestrictions(50, $this->add, ['de']);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, []);

        self::assertTrue($outcome->isDone());
        self::assertSame([], $this->store->getUserRights(50));
    }

    public function testRestrictingARightOfAPrivilegedTargetIsRefusedAndNothingIsWritten(): void
    {
        $target = $this->account(50, 'protected');
        $this->store->grantUserRight(50, $this->add);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->restrictUserRight($delegator, $target, $this->add, ['de']);

        self::assertSame(Refusal::TargetPrivileged, $outcome->verdict()->refusal());
        self::assertSame([], $this->store->getUserLanguageRestrictions(50, $this->add));
    }

    public function testReplacingTheRightsOfASuperAdminIsRefusedForANonSuperAdmin(): void
    {
        $target = $this->account(50, 'active', true);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceUserRights($delegator, $target, [$this->add]);

        self::assertSame(Refusal::TargetPrivileged, $outcome->verdict()->refusal());
        self::assertSame([], $this->store->getUserRights(50));
    }

    public function testManagingAnAccountNeedsEveryRightItHoldsInItsScope(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $this->store->setUserLanguageRestrictions(50, $this->add, ['de']);

        $covering = $this->delegatorHolding(60, [$this->add => ['de', 'en']]);
        $narrower = $this->delegatorHolding(61, [$this->add => ['en']]);
        $without = $this->delegatorHolding(62, [$this->edit => []]);

        self::assertTrue($this->delegation()->mayManageAccount($covering, $target)->isAllowed());
        self::assertSame(Refusal::TargetRightsNotHeld, $this->delegation()->mayManageAccount($narrower, $target)->refusal());
        self::assertSame(Refusal::TargetRightsNotHeld, $this->delegation()->mayManageAccount($without, $target)->refusal());
    }

    /** Advisory 2026-12-04: rights that reach the account through a group count as well. */
    public function testRightsFromGroupsCountWhenManagingAnAccount(): void
    {
        $target = $this->account(50);
        $groupId = $this->store->addGroup(['name' => 'Editors', 'description' => '', 'auto_join' => 0]);
        $this->store->grantGroupRight($groupId, $this->edit);
        $this->store->addToGroup(50, $groupId);

        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertSame(Refusal::TargetRightsNotHeld, $this->delegation()->mayManageAccount($delegator, $target)->refusal());
    }

    public function testAPrivilegedAccountIsManagedByASuperAdminOnly(): void
    {
        $protected = $this->account(50, 'protected');
        $superAdmin = $this->account(51, 'active', true);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertSame(Refusal::TargetPrivileged, $this->delegation()->mayTouchAccount($delegator, $protected)->refusal());
        self::assertSame(Refusal::TargetPrivileged, $this->delegation()->mayManageAccount($delegator, $superAdmin)->refusal());
        self::assertTrue($this->delegation()->mayManageAccount($this->superAdmin(), $protected)->isAllowed());
    }

    /**
     * At the basic level the scope of a blocked account reads as empty, although its rights list
     * holds the right. Read as empty, it would be covered by every delegator.
     */
    public function testABlockedAccountAtBasicLevelIsManagedOnlyByAnUnrestrictedHolderOfItsRights(): void
    {
        $this->configuration->set('security.permLevel', 'basic');
        $target = $this->account(50, 'blocked');
        $this->store->grantUserRight(50, $this->add);

        $restricted = $this->basicDelegatorHolding(60, [$this->add => ['de']]);
        $unrestricted = $this->basicDelegatorHolding(61, [$this->add => []]);

        self::assertSame(
            Refusal::TargetRightsNotHeld,
            $this->delegation()->mayManageAccount($restricted, $target)->refusal(),
        );
        self::assertTrue($this->delegation()->mayManageAccount($unrestricted, $target)->isAllowed());
        self::assertTrue($this->delegation()->mayManageAccount($this->superAdmin(), $target)->isAllowed());
    }

    public function testAnActiveAccountAtBasicLevelIsManagedWithinTheScopeOfItsRights(): void
    {
        $this->configuration->set('security.permLevel', 'basic');
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->add);
        $this->store->setUserLanguageRestrictions(50, $this->add, ['de']);

        $covering = $this->basicDelegatorHolding(60, [$this->add => ['de']]);
        $narrower = $this->basicDelegatorHolding(61, [$this->add => ['en']]);

        self::assertTrue($this->delegation()->mayManageAccount($covering, $target)->isAllowed());
        self::assertSame(
            Refusal::TargetRightsNotHeld,
            $this->delegation()->mayManageAccount($narrower, $target)->refusal(),
        );
    }

    /**
     * @param array<int, array<string>> $languagesByRight
     */
    private function basicDelegatorHolding(int $userId, array $languagesByRight): Delegator
    {
        $this->delegatorHolding($userId, $languagesByRight);

        return Delegator::acting($userId, false, new BasicPermission($this->configuration));
    }

    public function testTheStatusProtectedIsReservedForASuperAdmin(): void
    {
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertSame(Refusal::StatusReserved, $this->delegation()->mayAssignStatus($delegator, 'protected')->refusal());
        self::assertTrue($this->delegation()->mayAssignStatus($delegator, 'blocked')->isAllowed());
        self::assertTrue($this->delegation()->mayAssignStatus($this->superAdmin(), 'protected')->isAllowed());
    }

    /** A failed grant does not strand the rights after it: they are granted and the outcome fails. */
    public function testAFailedGrantDoesNotStrandTheRemainingRights(): void
    {
        $target = $this->account(50);
        $this->store->grantUserRight(50, $this->edit);
        $this->store->setUserLanguageRestrictions(50, $this->edit, ['fr']);
        $permission = $this
            ->getMockBuilder(MediumPermission::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['grantUserRight'])
            ->getMock();
        $permission
            ->expects($this->exactly(2))
            ->method('grantUserRight')
            ->willReturnCallback(
                fn(int $userId, int $rightId): bool => $rightId !== $this->add
                && $this->store->grantUserRight($userId, $rightId),
            );
        $target->perm = $permission;

        $outcome = $this->delegation()->replaceUserRights($this->superAdmin(), $target, [$this->add, $this->edit]);

        self::assertTrue($outcome->isFailed());
        self::assertSame([$this->edit], $this->store->getUserRights(50));
        self::assertSame(['fr'], $this->store->getUserLanguageRestrictions(50, $this->edit));
    }
}
