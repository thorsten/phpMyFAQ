<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(GroupRightsDelegation::class)]
#[UsesNamespace('phpMyFAQ')]
final class GroupRightsDelegationTest extends TestCase
{
    use DelegationFixtures;

    private function delegation(): GroupRightsDelegation
    {
        return new GroupRightsDelegation($this->configuration, $this->store);
    }

    /** Advisory 2026-06-14. */
    public function testAGroupDoesNotGetARightTheDelegatorLacks(): void
    {
        $groupId = $this->group([$this->add => []]);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceGroupRights($delegator, $groupId, [$this->add, $this->edit]);

        self::assertSame(Refusal::RightNotHeld, $outcome->verdict()->refusal());
        self::assertSame($this->edit, $outcome->verdict()->rightId());
        self::assertSame([$this->add], $this->store->getGroupRights($groupId));
    }

    /** Advisory 2026-11-16. */
    public function testAnEmptyListDoesNotStripAGroupHoldingARightTheDelegatorLacks(): void
    {
        $groupId = $this->group([$this->edit => []]);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceGroupRights($delegator, $groupId, []);

        self::assertSame(Refusal::TargetRightsNotHeld, $outcome->verdict()->refusal());
        self::assertSame([$this->edit], $this->store->getGroupRights($groupId));
    }

    /** Advisory 2026-10-03. */
    public function testAKeptGroupRightKeepsItsLanguageRestriction(): void
    {
        $groupId = $this->group([$this->add => ['fr']]);

        $outcome = $this->delegation()->replaceGroupRights($this->superAdmin(), $groupId, [$this->add, $this->edit]);

        self::assertTrue($outcome->isDone());
        self::assertSame(['fr'], $this->store->getLanguageRestrictions($groupId, $this->add));
        self::assertEqualsCanonicalizing([$this->add, $this->edit], $this->store->getGroupRights($groupId));
    }

    public function testANewGroupRightIsRestrictedToTheDelegatorsScope(): void
    {
        $groupId = $this->group([]);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        self::assertTrue($this->delegation()->replaceGroupRights($delegator, $groupId, [$this->add])->isDone());
        self::assertSame(['de'], $this->store->getLanguageRestrictions($groupId, $this->add));
    }

    public function testAGroupRightHeldInAWiderScopeIsNotTakenAway(): void
    {
        $groupId = $this->group([$this->add => []]);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        $outcome = $this->delegation()->replaceGroupRights($delegator, $groupId, []);

        self::assertSame(Refusal::ChangeExceedsScope, $outcome->verdict()->refusal());
        self::assertSame([$this->add], $this->store->getGroupRights($groupId));
    }

    /** Advisory 2026-10-03: category restrictions of a group need a scope check. */
    public function testCategoryRestrictionsOfAGroupAreJudgedAgainstTheDelegatorsScope(): void
    {
        $groupId = $this->group([]);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de']]);

        // The group does not hold the right: an unrestricted restriction list is a hand-out in every language.
        $outcome = $this->delegation()->restrictGroupRightToCategories($delegator, $groupId, $this->add, [1]);

        self::assertSame(Refusal::HandOutExceedsScope, $outcome->verdict()->refusal());
        self::assertSame([], $this->store->getCategoryRestrictions($groupId, $this->add));
        self::assertTrue(
            $this->delegation()->restrictGroupRightToCategories($this->superAdmin(), $groupId, $this->add, [1])->isDone(),
        );
        self::assertSame([1], $this->store->getCategoryRestrictions($groupId, $this->add));
    }

    public function testLanguageRestrictionsOfAHeldGroupRightAreJudgedByWhatChanges(): void
    {
        $groupId = $this->group([$this->add => ['de', 'fr']]);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de', 'en']]);

        self::assertTrue(
            $this->delegation()->restrictGroupRightToLanguages($delegator, $groupId, $this->add, ['en', 'fr'])->isDone(),
        );
        self::assertEqualsCanonicalizing(['en', 'fr'], $this->store->getLanguageRestrictions($groupId, $this->add));
        self::assertSame(
            Refusal::ChangeExceedsScope,
            $this->delegation()->restrictGroupRightToLanguages($delegator, $groupId, $this->add, [])->verdict()->refusal(),
        );
        self::assertEqualsCanonicalizing(['en', 'fr'], $this->store->getLanguageRestrictions($groupId, $this->add));
    }

    public function testGroupOperationsAreRefusedWhenTheStoreHasNoGroups(): void
    {
        $delegation = new GroupRightsDelegation($this->configuration, new BasicPermission($this->configuration));

        self::assertSame(
            Refusal::GroupsDisabled,
            $delegation->replaceGroupRights($this->superAdmin(), 1, [])->verdict()->refusal(),
        );
    }

    public function testAGroupRightTheSaveKeepsKeepsItsScopeForARestrictedDelegator(): void
    {
        $groupId = $this->group([$this->add => ['fr']]);
        $delegator = $this->delegatorHolding(60, [$this->add => ['de'], $this->edit => ['de']]);

        $outcome = $this->delegation()->replaceGroupRights($delegator, $groupId, [$this->add, $this->edit]);

        self::assertTrue($outcome->isDone());
        self::assertEqualsCanonicalizing([$this->add, $this->edit], $this->store->getGroupRights($groupId));
        self::assertSame(['fr'], $this->store->getLanguageRestrictions($groupId, $this->add));
        self::assertSame(['de'], $this->store->getLanguageRestrictions($groupId, $this->edit));
    }

    public function testMemberChangesAndDeletionsAreRefusedWhenTheStoreHasNoGroups(): void
    {
        $delegation = new GroupRightsDelegation($this->configuration, new BasicPermission($this->configuration));
        $superAdmin = $this->superAdmin();

        self::assertSame(
            Refusal::GroupsDisabled,
            $delegation->replaceGroupMembers($superAdmin, 1, [])->verdict()->refusal(),
        );
        self::assertSame(
            Refusal::GroupsDisabled,
            $delegation
                ->changeGroup($superAdmin, 1, ['name' => 'Renamed', 'description' => '', 'auto_join' => false])
                ->verdict()
                ->refusal(),
        );
        self::assertSame(Refusal::GroupsDisabled, $delegation->deleteGroup($superAdmin, 1)->verdict()->refusal());
    }

    public function testReplacingGroupRightsNeedsAnActingBackendThatListsGroupRights(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(60);
        $delegator = Delegator::acting(60, false, new BasicPermission($this->configuration));

        $outcome = $this->delegation()->replaceGroupRights($delegator, $groupId, []);

        self::assertSame(Refusal::GroupSupportMissing, $outcome->verdict()->refusal());
        self::assertSame([$this->add], $this->store->getGroupRights($groupId));
    }

    public function testAFailedRevocationOfTheGroupRightsIsReportedAsFailure(): void
    {
        $groupId = $this->group([$this->add => []]);
        $store = $this->storeFailingOn('refuseAllGroupRights');

        $outcome = new GroupRightsDelegation($this->configuration, $store)->replaceGroupRights(
            $this->superAdmin(),
            $groupId,
            [$this->add],
        );

        self::assertTrue($outcome->isFailed());
        self::assertSame([$this->add], $this->store->getGroupRights($groupId));
    }

    public function testAFailedLanguageRestrictionLeavesTheRightUngranted(): void
    {
        $groupId = $this->group([$this->add => ['fr']]);
        $store = $this->storeFailingOn('setLanguageRestrictions');

        $outcome = new GroupRightsDelegation($this->configuration, $store)->replaceGroupRights(
            $this->superAdmin(),
            $groupId,
            [$this->add],
        );

        self::assertTrue($outcome->isFailed());
        self::assertSame([], $this->store->getGroupRights($groupId));
    }

    public function testAFailedCategoryRestrictionLeavesTheRightUngranted(): void
    {
        $groupId = $this->group([]);
        $this->delegatorHolding(60, [$this->add => []]);
        $acting = $this->getMockBuilder(MediumPermission::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['getScopeForRight'])
            ->getMock();
        $acting
            ->expects($this->atLeastOnce())
            ->method('getScopeForRight')
            ->willReturn(RightScope::ofGrants(new RightGrant([1], null)));
        $store = $this->storeFailingOn('setCategoryRestrictions');

        $outcome = new GroupRightsDelegation($this->configuration, $store)->replaceGroupRights(
            Delegator::acting(60, false, $acting),
            $groupId,
            [$this->add],
        );

        self::assertTrue($outcome->isFailed());
        self::assertSame([], $this->store->getGroupRights($groupId));
    }

    public function testAFailedGrantIsReportedAsFailure(): void
    {
        $groupId = $this->group([]);
        $store = $this->storeFailingOn('grantGroupRight');

        $outcome = new GroupRightsDelegation($this->configuration, $store)->replaceGroupRights(
            $this->superAdmin(),
            $groupId,
            [$this->add],
        );

        self::assertTrue($outcome->isFailed());
        self::assertSame([], $this->store->getGroupRights($groupId));
    }

    private function storeFailingOn(string $method): MediumPermission
    {
        $store = $this->getMockBuilder(MediumPermission::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods([$method])
            ->getMock();
        $store->expects($this->once())->method($method)->willReturn(false);

        return $store;
    }

    public function testGroupRightRestrictionsAreRefusedWhenTheStoreHasNoGroups(): void
    {
        $delegation = new GroupRightsDelegation($this->configuration, new BasicPermission($this->configuration));

        self::assertSame(
            Refusal::GroupsDisabled,
            $delegation->restrictGroupRightToCategories($this->superAdmin(), 1, $this->add, [1])->verdict()->refusal(),
        );
        self::assertSame(
            Refusal::GroupsDisabled,
            $delegation->restrictGroupRightToLanguages($this->superAdmin(), 1, $this->add, ['de'])->verdict()->refusal(),
        );
    }

    public function testANewGroupRightKeepsTheCategoriesTheDelegatorHoldsItFor(): void
    {
        $this->account(60);
        $holdingGroup = $this->store->addGroup(['name' => 'Editors', 'description' => '', 'auto_join' => 0]);
        $this->store->grantGroupRight($holdingGroup, $this->add);
        $this->store->setCategoryRestrictions($holdingGroup, $this->add, [1]);
        $this->store->addToGroup(60, $holdingGroup);
        $delegator = Delegator::acting(60, false, new MediumPermission($this->configuration));
        $groupId = $this->group([]);

        $outcome = $this->delegation()->replaceGroupRights($delegator, $groupId, [$this->add]);

        self::assertTrue($outcome->isDone());
        self::assertSame([$this->add], $this->store->getGroupRights($groupId));
        self::assertSame([1], $this->store->getCategoryRestrictions($groupId, $this->add));
    }

    /**
     * The hand-out grant and its verdict come from one read of the acting user's scope: a scope
     * that changes between reads ends in the grant of the first read, never in an exception.
     */
    public function testAHandOutReadsTheActingUsersScopeOncePerRight(): void
    {
        $groupId = $this->group([]);
        $this->delegatorHolding(60, [$this->add => [], $this->edit => []]);
        $acting = $this->getMockBuilder(MediumPermission::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['getScopeForRight'])
            ->getMock();
        $reads = [];
        $acting
            ->expects($this->exactly(2))
            ->method('getScopeForRight')
            ->willReturnCallback(static function (int $userId, mixed $right) use (&$reads): RightScope {
                $reads[(int) $right] = ($reads[(int) $right] ?? 0) + 1;

                return $reads[(int) $right] === 1
                    ? RightScope::ofGrants(new RightGrant(null, ['de']))
                    : RightScope::ofGrants(new RightGrant(null, ['de']), new RightGrant([1], null));
            });

        $outcome = $this->delegation()->replaceGroupRights(
            Delegator::acting(60, false, $acting),
            $groupId,
            [$this->add, $this->edit],
        );

        self::assertTrue($outcome->isDone());
        self::assertSame([$this->add => 1, $this->edit => 1], $reads);
        self::assertSame(['de'], $this->store->getLanguageRestrictions($groupId, $this->edit));
    }

    public function testAHandOutFromSeparateGrantsIsARefusalNotAnException(): void
    {
        $groupId = $this->group([]);
        $acting = $this->createMock(PermissionInterface::class);
        $acting->method('hasPermission')->willReturn(true);
        $acting
            ->expects($this->once())
            ->method('getScopeForRight')
            ->willReturn(RightScope::ofGrants(new RightGrant(null, ['de']), new RightGrant([1], null)));

        $outcome = $this->delegation()->replaceGroupRights(Delegator::acting(60, false, $acting), $groupId, [$this->add]);

        self::assertSame(Refusal::SeparateGrants, $outcome->verdict()->refusal());
        self::assertSame([], $this->store->getGroupRights($groupId));
    }

    /** Advisory 2026-07-13. */
    public function testMembersOfAGroupWhoseRightsTheDelegatorLacksAreNotChanged(): void
    {
        $groupId = $this->group([$this->edit => []]);
        $this->account(50);
        $this->store->addToGroup(50, $groupId);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceGroupMembers($delegator, $groupId, []);

        self::assertSame(Refusal::TargetRightsNotHeld, $outcome->verdict()->refusal());
        self::assertSame([50], $this->store->getGroupMembers($groupId));
    }

    public function testMembersOfACoveredGroupAreReplaced(): void
    {
        $groupId = $this->group([$this->add => ['de']]);
        $this->account(50);
        $this->account(51);
        $this->store->addToGroup(50, $groupId);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertTrue($this->delegation()->replaceGroupMembers($delegator, $groupId, [51])->isDone());
        self::assertSame([51], $this->store->getGroupMembers($groupId));
    }

    /** Advisories 2026-10-03 and 2026-10-21. */
    public function testAGroupWhoseRightsTheDelegatorLacksIsNotDeleted(): void
    {
        $groupId = $this->group([$this->edit => []]);
        $name = $this->store->getGroupName($groupId);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertSame(
            Refusal::TargetRightsNotHeld,
            $this->delegation()->deleteGroup($delegator, $groupId)->verdict()->refusal(),
        );
        self::assertSame([$this->edit], $this->store->getGroupRights($groupId));
        self::assertSame($name, $this->store->getGroupName($groupId));
        self::assertTrue($this->delegation()->deleteGroup($this->superAdmin(), $groupId)->isDone());
        self::assertSame([], $this->store->getGroupRights($groupId));
    }

    /** Advisory 2026-12-04. */
    public function testAutoJoinIsNotSwitchedOnForAGroupWhoseRightsTheDelegatorLacks(): void
    {
        $groupId = $this->group([$this->edit => []]);
        $name = $this->store->getGroupName($groupId);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->changeGroup(
            $delegator,
            $groupId,
            ['name' => 'Renamed', 'description' => '', 'auto_join' => true],
        );

        self::assertSame(Refusal::TargetRightsNotHeld, $outcome->verdict()->refusal());
        self::assertSame(0, (int) $this->store->getGroupData($groupId)['auto_join']);
        self::assertSame($name, $this->store->getGroupName($groupId));
    }

    /** The name matters: directory logins join their users to the group that carries the directory group's name. */
    public function testAGroupWhoseRightsTheDelegatorLacksIsNotRenamed(): void
    {
        $groupId = $this->group([$this->edit => []]);
        $name = $this->store->getGroupName($groupId);
        $change = ['name' => 'Renamed', 'description' => '', 'auto_join' => false];

        $outcome = $this->delegation()->changeGroup($this->delegatorHolding(60, [$this->add => []]), $groupId, $change);

        self::assertSame(Refusal::TargetRightsNotHeld, $outcome->verdict()->refusal());
        self::assertSame($name, $this->store->getGroupData($groupId)['name']);

        $outcome = $this->delegation()->changeGroup($this->delegatorHolding(61, [$this->edit => []]), $groupId, $change);

        self::assertTrue($outcome->isDone());
        self::assertSame('Renamed', $this->store->getGroupData($groupId)['name']);
    }

    public function testAGroupOperationIsRefusedWhenTheActingBackendCannotListGroupRights(): void
    {
        $groupId = $this->group([]);
        $this->account(60);
        $delegator = Delegator::acting(60, false, new BasicPermission($this->configuration));

        self::assertSame(
            Refusal::GroupSupportMissing,
            $this->delegation()->deleteGroup($delegator, $groupId)->verdict()->refusal(),
        );
    }

    public function testAPrivilegedAccountIsNeitherAddedToNorRemovedFromAGroupByANonSuperAdmin(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(50, 'active', true);
        $this->account(51, 'protected');
        $this->account(52);
        $this->store->addToGroup(50, $groupId);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        // Removing the superadmin.
        self::assertSame(
            Refusal::TargetPrivileged,
            $this->delegation()->replaceGroupMembers($delegator, $groupId, [52])->verdict()->refusal(),
        );
        // Adding the protected account.
        self::assertSame(
            Refusal::TargetPrivileged,
            $this->delegation()->replaceGroupMembers($delegator, $groupId, [50, 51])->verdict()->refusal(),
        );
        self::assertSame([50], $this->store->getGroupMembers($groupId));

        // Keeping the superadmin and changing others is fine.
        self::assertTrue($this->delegation()->replaceGroupMembers($delegator, $groupId, [50, 52])->isDone());
        self::assertEqualsCanonicalizing([50, 52], $this->store->getGroupMembers($groupId));

        self::assertTrue($this->delegation()->replaceGroupMembers($this->superAdmin(), $groupId, [51])->isDone());
    }

    public function testEveryGroupOperationIsRefusedForAGroupThatDoesNotExist(): void
    {
        $unknownGroupId = 987654;
        $delegation = $this->delegation();
        $superAdmin = $this->superAdmin();
        $this->account(52);

        $outcomes = [
            $delegation->replaceGroupRights($superAdmin, $unknownGroupId, [$this->add]),
            $delegation->restrictGroupRightToCategories($superAdmin, $unknownGroupId, $this->add, [1]),
            $delegation->restrictGroupRightToLanguages($superAdmin, $unknownGroupId, $this->add, ['de']),
            $delegation->replaceGroupMembers($superAdmin, $unknownGroupId, [52]),
            $delegation->changeGroup($superAdmin, $unknownGroupId, [
                'name' => 'Ghost',
                'description' => '',
                'auto_join' => true,
            ]),
            $delegation->deleteGroup($superAdmin, $unknownGroupId),
        ];

        foreach ($outcomes as $outcome) {
            self::assertSame(Refusal::GroupUnknown, $outcome->verdict()->refusal());
        }
        self::assertSame([], $this->store->getGroupRights($unknownGroupId));
        self::assertSame([], $this->store->getAllLanguageRestrictions($unknownGroupId));
        self::assertSame([], $this->store->getCategoryRestrictions($unknownGroupId, $this->add));
        self::assertSame([], $this->store->getGroupMembers($unknownGroupId));
    }

    /**
     * Deleting a group takes every member out of it, so a non-superadmin does not delete a group
     * with a superadmin or protected member, whoever covers its rights.
     */
    public function testANonSuperAdminDoesNotDeleteAGroupWithAPrivilegedMember(): void
    {
        $this->account(50, 'active', true);
        $this->account(51, 'protected');
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        foreach ([50, 51] as $memberId) {
            $groupId = $this->group([$this->add => []]);
            $this->store->addToGroup($memberId, $groupId);

            self::assertSame(
                Refusal::TargetPrivileged,
                $this->delegation()->deleteGroup($delegator, $groupId)->verdict()->refusal(),
            );
            self::assertSame([$memberId], $this->store->getGroupMembers($groupId));
            self::assertSame([$this->add], $this->store->getGroupRights($groupId));
            self::assertTrue($this->delegation()->deleteGroup($this->superAdmin(), $groupId)->isDone());
        }
    }

    public function testANonSuperAdminDeletesACoveredGroupWithOrdinaryMembers(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(50);
        $this->store->addToGroup(50, $groupId);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertTrue($this->delegation()->deleteGroup($delegator, $groupId)->isDone());
        self::assertSame([], $this->store->getGroupMembers($groupId));
        self::assertSame([], $this->store->getGroupData($groupId));
    }

    /**
     * The group row is deleted last, its rights first: when a later step fails, the group stays in
     * place for a retry and holds no right it did not hold before, and no right without its
     * restriction (a missing restriction row means every category or every language).
     */
    public function testAGroupWhoseCleanupFailsStaysInPlaceForARetry(): void
    {
        $groupId = $this->group([$this->add => ['de']]);
        $this->store->setCategoryRestrictions($groupId, $this->add, [1]);
        $this->account(50);
        $this->store->addToGroup(50, $groupId);
        $db = $this->configuration->getDb();
        self::assertNotFalse($db->query(
            "CREATE TRIGGER refuse_group_right_removal BEFORE DELETE ON faqgroup_right BEGIN SELECT RAISE(ABORT, 'refused'); END",
        ));

        self::assertTrue($this->delegation()->deleteGroup($this->superAdmin(), $groupId)->isFailed());
        self::assertNotSame([], $this->store->getGroupData($groupId));
        self::assertSame([$this->add], $this->store->getGroupRights($groupId));
        self::assertSame(['de'], $this->store->getLanguageRestrictions($groupId, $this->add));
        self::assertSame([1], $this->store->getCategoryRestrictions($groupId, $this->add));

        self::assertNotFalse($db->query('DROP TRIGGER refuse_group_right_removal'));

        self::assertTrue($this->delegation()->deleteGroup($this->superAdmin(), $groupId)->isDone());
        self::assertSame([], $this->store->getGroupData($groupId));
        self::assertSame([], $this->store->getGroupRights($groupId));
        self::assertSame([], $this->store->getAllLanguageRestrictions($groupId));
        self::assertSame([], $this->store->getAllCategoryRestrictions($groupId));
        self::assertFalse($this->hasMembershipRow(50, $groupId));
    }

    public function testAGroupWhoseRestrictionCleanupFailsHasLostItsRightsAlready(): void
    {
        $groupId = $this->group([$this->add => ['de']]);
        $this->store->setCategoryRestrictions($groupId, $this->add, [1]);
        $this->account(50);
        $this->store->addToGroup(50, $groupId);
        $db = $this->configuration->getDb();
        self::assertNotFalse($db->query('ALTER TABLE faqgroup_right_language RENAME TO faqgroup_right_language_stored'));

        self::assertTrue($this->delegation()->deleteGroup($this->superAdmin(), $groupId)->isFailed());
        self::assertNotSame([], $this->store->getGroupData($groupId));
        self::assertSame([], $this->store->getGroupRights($groupId));

        self::assertNotFalse($db->query('ALTER TABLE faqgroup_right_language_stored RENAME TO faqgroup_right_language'));

        self::assertTrue($this->delegation()->deleteGroup($this->superAdmin(), $groupId)->isDone());
        self::assertSame([], $this->store->getGroupData($groupId));
        self::assertSame([], $this->store->getAllLanguageRestrictions($groupId));
        self::assertSame([], $this->store->getAllCategoryRestrictions($groupId));
        self::assertFalse($this->hasMembershipRow(50, $groupId));
    }

    /**
     * A deletion that failed after the group's rights were gone leaves a group that holds no right,
     * so an acting user who may delete groups but holds none of its former rights can finish it.
     */
    public function testAPartlyDeletedGroupCanBeDeletedByAnAdminWithoutItsFormerRights(): void
    {
        $groupId = $this->group([$this->add => ['de'], $this->edit => []]);
        $this->store->setCategoryRestrictions($groupId, $this->add, [1]);
        $this->account(50);
        $this->store->addToGroup(50, $groupId);
        $db = $this->configuration->getDb();
        self::assertNotFalse($db->query('ALTER TABLE faqgroup_right_language RENAME TO faqgroup_right_language_stored'));

        self::assertTrue($this->delegation()->deleteGroup($this->superAdmin(), $groupId)->isFailed());
        self::assertNotSame([], $this->store->getGroupData($groupId));
        self::assertSame([], $this->store->getGroupRights($groupId));

        self::assertNotFalse($db->query('ALTER TABLE faqgroup_right_language_stored RENAME TO faqgroup_right_language'));

        $groupDelete = $this->store->getRightId(PermissionType::GROUP_DELETE->value);
        $delegator = $this->delegatorHolding(60, [$groupDelete => []]);

        self::assertTrue($this->delegation()->deleteGroup($delegator, $groupId)->isDone());
        self::assertSame([], $this->store->getGroupData($groupId));
        self::assertFalse($this->hasMembershipRow(50, $groupId));
    }

    /**
     * A membership written for an id that loads no account would be inherited by an account
     * created with that id later. That is a data integrity rule, so it binds a superadmin too.
     */
    public function testNoMemberIsAddedForAnAccountThatDoesNotExist(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(50);
        $this->store->addToGroup(50, $groupId);

        foreach ([$this->superAdmin(), $this->delegatorHolding(60, [$this->add => []])] as $delegator) {
            $outcome = $this->delegation()->replaceGroupMembers($delegator, $groupId, [50, 987654]);

            self::assertSame(Refusal::AccountUnknown, $outcome->verdict()->refusal());
            self::assertSame([50], $this->store->getGroupMembers($groupId));
        }
    }

    /**
     * Whether an added account exists and whether it may be added are judged on one load of it, so
     * the two judgements cannot see different states of the account.
     */
    public function testEachAddedMemberIsLoadedOncePerSave(): void
    {
        $this->account(70);
        $this->account(71);
        $db = $this->configuration->getDb();

        foreach ([$this->superAdmin(), $this->delegatorHolding(60, [$this->add => []])] as $delegator) {
            $groupId = $this->group([$this->add => []]);
            $logBefore = strlen($db->log());

            self::assertTrue($this->delegation()->replaceGroupMembers($delegator, $groupId, [70, 71])->isDone());

            $log = substr($db->log(), $logBefore);
            self::assertSame(1, preg_match_all('/FROM\s+faquser\s+WHERE\s+user_id = 70\b/', $log));
            self::assertSame(1, preg_match_all('/FROM\s+faquser\s+WHERE\s+user_id = 71\b/', $log));
        }
    }

    /**
     * An added id that loads no account is refused for that reason, ahead of a privileged account
     * listed after it.
     */
    public function testAnUnknownAddedAccountIsRefusedAsUnknownForANonSuperAdmin(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(70, 'active', true);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->replaceGroupMembers($delegator, $groupId, [987654, 70]);

        self::assertSame(Refusal::AccountUnknown, $outcome->verdict()->refusal());
        self::assertSame([], $this->store->getGroupMembers($groupId));
    }

    /**
     * A member the save removes was listed by the member query, which joins the user table, so
     * the account exists. If it does not load, its privilege cannot be proven: a user table that
     * answers twice for the account stands in for a failed read.
     */
    public function testAMemberThatDoesNotLoadIsNotRemovedByANonSuperAdmin(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(50);
        $this->account(51);
        $this->store->addToGroup(50, $groupId);
        $this->store->addToGroup(51, $groupId);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);
        $db = $this->configuration->getDb();
        self::assertNotFalse($db->query('ALTER TABLE faquser RENAME TO faquser_stored'));
        self::assertNotFalse($db->query(
            'CREATE VIEW faquser AS SELECT * FROM faquser_stored UNION ALL SELECT * FROM faquser_stored WHERE user_id = 50',
        ));

        self::assertSame(
            Refusal::TargetPrivileged,
            $this->delegation()->replaceGroupMembers($delegator, $groupId, [51])->verdict()->refusal(),
        );
        self::assertSame(
            Refusal::TargetPrivileged,
            $this->delegation()->deleteGroup($delegator, $groupId)->verdict()->refusal(),
        );
        self::assertNotSame([], $this->store->getGroupData($groupId));
        self::assertSame([$this->add], $this->store->getGroupRights($groupId));
        self::assertNotFalse($db->query('DROP VIEW faquser'));
        self::assertNotFalse($db->query('ALTER TABLE faquser_stored RENAME TO faquser'));
        self::assertEqualsCanonicalizing([50, 51], $this->store->getGroupMembers($groupId));
    }

    public function testALeftoverMembershipOfAVanishedAccountCanBeRemoved(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(50);
        $this->store->addToGroup(50, $groupId);
        $this->store->addToGroup(987654, $groupId);
        self::assertTrue($this->hasMembershipRow(987654, $groupId));

        $outcome = $this->delegation()->replaceGroupMembers($this->delegatorHolding(60, [$this->add => []]), $groupId, [
            50,
        ]);

        self::assertTrue($outcome->isDone());
        self::assertFalse($this->hasMembershipRow(987654, $groupId));
        self::assertSame([50], $this->store->getGroupMembers($groupId));
    }

    /**
     * A member save writes only what changes: a kept member's row is never touched, so it
     * survives when adding another member fails.
     */
    public function testAKeptMemberSurvivesWhenAddingAnotherMemberFails(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(50);
        $this->account(51);
        $this->account(52);
        $this->store->addToGroup(50, $groupId);
        $this->store->addToGroup(52, $groupId);
        $store = $this->storeWith(['addToGroup']);
        $store->expects($this->once())->method('addToGroup')->with(51, $groupId)->willReturn(false);

        $outcome = new GroupRightsDelegation($this->configuration, $store)->replaceGroupMembers(
            $this->superAdmin(),
            $groupId,
            [50, 51],
        );

        self::assertTrue($outcome->isFailed());
        self::assertTrue($this->hasMembershipRow(50, $groupId));
        // The removal is tried although the addition failed.
        self::assertSame([50], $this->store->getGroupMembers($groupId));
    }

    public function testAPrivilegedKeptMemberIsNeverRemovedAndAddedAgain(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(50, 'active', true);
        $this->account(51);
        $this->account(52);
        $this->store->addToGroup(50, $groupId);
        $this->store->addToGroup(51, $groupId);
        $store = $this->storeWith(['removeFromGroup', 'addToGroup', 'removeAllUsersFromGroup']);
        $store->expects($this->once())->method('removeFromGroup')->with(51, $groupId)->willReturn(true);
        $store->expects($this->once())->method('addToGroup')->with(52, $groupId)->willReturn(true);
        $store->expects($this->never())->method('removeAllUsersFromGroup');

        $outcome = new GroupRightsDelegation($this->configuration, $store)->replaceGroupMembers(
            $this->delegatorHolding(60, [$this->add => []]),
            $groupId,
            [50, 52],
        );

        self::assertTrue($outcome->isDone());
        self::assertTrue($this->hasMembershipRow(50, $groupId));
    }

    /**
     * A member list that cannot be read is no empty list: without it no member can be judged, so
     * nothing is written, whoever acts.
     */
    public function testAMemberChangeWritesNothingWhenTheMemberListCannotBeRead(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(50, 'active', true);
        $this->store->addToGroup(50, $groupId);
        $delegators = [$this->superAdmin(), $this->delegatorHolding(60, [$this->add => []])];

        foreach ($delegators as $delegator) {
            foreach (['replaceGroupMembers', 'deleteGroup'] as $operation) {
                $store = $this->storeWith([
                    'listGroupMembers',
                    'removeFromGroup',
                    'addToGroup',
                    'removeMembershipsOfVanishedAccounts',
                    'deleteGroup',
                ]);
                $store->expects($this->once())->method('listGroupMembers')->with($groupId)->willReturn(null);
                $store->expects($this->never())->method('removeFromGroup');
                $store->expects($this->never())->method('addToGroup');
                $store->expects($this->never())->method('removeMembershipsOfVanishedAccounts');
                $store->expects($this->never())->method('deleteGroup');
                $delegation = new GroupRightsDelegation($this->configuration, $store);

                $outcome = $operation === 'replaceGroupMembers'
                    ? $delegation->replaceGroupMembers($delegator, $groupId, [])
                    : $delegation->deleteGroup($delegator, $groupId);

                self::assertTrue($outcome->isFailed(), $operation);
                self::assertFalse($outcome->mayHaveWritten(), $operation);
            }
        }

        self::assertSame([50], $this->store->getGroupMembers($groupId));
        self::assertNotSame([], $this->store->getGroupData($groupId));
    }

    /**
     * The members that are judged are the members that are written: one read through the store
     * decides and writes a member change, so an empty read by the acting user's permission object
     * cannot let a privileged member go unjudged.
     */
    public function testAPrivilegedMemberIsJudgedFromTheOneMemberListTheChangeIsWrittenAgainst(): void
    {
        $groupId = $this->group([$this->add => []]);
        $this->account(50, 'active', true);
        $this->account(51);
        $this->store->addToGroup(50, $groupId);
        $this->store->addToGroup(51, $groupId);
        $this->delegatorHolding(60, [$this->add => []]);
        $acting = $this->getMockBuilder(MediumPermission::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods(['getGroupMembers'])
            ->getMock();
        // The acting user's permission object is not asked for the members at all.
        $acting->expects($this->never())->method('getGroupMembers');
        $delegator = Delegator::acting(60, false, $acting);

        foreach (['replaceGroupMembers', 'deleteGroup'] as $operation) {
            $store = $this->storeWith(['listGroupMembers']);
            $store->expects($this->once())->method('listGroupMembers')->with($groupId)->willReturn([50, 51]);
            $delegation = new GroupRightsDelegation($this->configuration, $store);

            $outcome = $operation === 'replaceGroupMembers'
                ? $delegation->replaceGroupMembers($delegator, $groupId, [51])
                : $delegation->deleteGroup($delegator, $groupId);

            self::assertSame(Refusal::TargetPrivileged, $outcome->verdict()->refusal(), $operation);
        }

        self::assertEqualsCanonicalizing([50, 51], $this->store->getGroupMembers($groupId));
    }

    /**
     * @param list<non-empty-string> $methods
     */
    private function storeWith(array $methods): MediumPermission&\PHPUnit\Framework\MockObject\MockObject
    {
        return $this->getMockBuilder(MediumPermission::class)
            ->setConstructorArgs([$this->configuration])
            ->onlyMethods($methods)
            ->getMock();
    }

    private function hasMembershipRow(int $userId, int $groupId): bool
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf(
            'SELECT user_id FROM %sfaquser_group WHERE user_id = %d AND group_id = %d',
            \phpMyFAQ\Database::getTablePrefix(),
            $userId,
            $groupId,
        ));
        self::assertNotFalse($result);

        return $db->numRows($result) === 1;
    }
}
