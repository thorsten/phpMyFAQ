<?php

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Language;
use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\TestDatabaseTrait;
use phpMyFAQ\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[CoversClass(RightsDelegation::class)]
#[UsesNamespace('phpMyFAQ')]
final class RightsDelegationTest extends TestCase
{
    use TestDatabaseTrait;

    private Configuration $configuration;

    private MediumPermission $store;

    private int $add;

    private int $edit;

    protected function setUp(): void
    {
        $this->configuration = $this->createTestConfiguration();
        $this->configuration->set('security.permLevel', 'medium');

        $language = new Language($this->configuration, new Session(new MockArraySessionStorage()));
        $language->setLanguageFromConfiguration('en');
        $this->configuration->setLanguage($language);

        $this->store = new MediumPermission($this->configuration);
        $this->add = $this->store->getRightId(PermissionType::FAQ_ADD->value);
        $this->edit = $this->store->getRightId(PermissionType::FAQ_EDIT->value);
    }

    private function account(int $userId, string $status = 'active', bool $isSuperAdmin = false): User
    {
        $db = $this->configuration->getDb();
        self::assertNotFalse($db->query(sprintf(
            "INSERT INTO faquser (
                user_id, login, session_id, session_timestamp, ip, account_status, last_login, auth_source, member_since,
                remember_me, success, is_superadmin, login_attempts, refresh_token, access_token, code_verifier, jwt, webauthnkeys
            ) VALUES (
                %d, 'user%d', '', 0, '', '%s', '20230101120000', 'local', '20230101120000',
                '', 1, %d, 0, NULL, NULL, NULL, NULL, NULL
            )",
            $userId,
            $userId,
            $status,
            $isSuperAdmin ? 1 : 0,
        )));
        self::assertNotFalse($db->query(sprintf(
            "INSERT INTO faquserdata (user_id, last_modified, display_name, email, is_visible, twofactor_enabled, secret)
             VALUES (%d, '20260101010101', 'User %d', 'user%d@example.org', 1, 0, '')",
            $userId,
            $userId,
            $userId,
        )));

        $user = new User($this->configuration);
        self::assertTrue($user->getUserById($userId, allowBlockedUsers: true));

        return $user;
    }

    /**
     * An acting non-superadmin who holds the given rights, each restricted to the given languages ([] = all).
     *
     * @param array<int, array<string>> $languagesByRight
     */
    private function delegatorHolding(int $userId, array $languagesByRight): Delegator
    {
        $this->account($userId);
        foreach ($languagesByRight as $rightId => $languages) {
            $this->store->grantUserRight($userId, $rightId);
            if ($languages !== []) {
                $this->store->setUserLanguageRestrictions($userId, $rightId, $languages);
            }
        }

        return Delegator::acting($userId, false, new MediumPermission($this->configuration));
    }

    private function superAdmin(): Delegator
    {
        return Delegator::acting(1, true, new MediumPermission($this->configuration));
    }

    private function delegation(): RightsDelegation
    {
        return new RightsDelegation($this->store);
    }

    /** A group holding the given rights; languages per right ([] = all). */
    private function group(array $languagesByRight): int
    {
        $groupId = $this->store->addGroup(['name' => 'Group ' . uniqid(), 'description' => '', 'auto_join' => 0]);
        foreach ($languagesByRight as $rightId => $languages) {
            $this->store->grantGroupRight($groupId, $rightId);
            if ($languages !== []) {
                $this->store->setLanguageRestrictions($groupId, $rightId, $languages);
            }
        }

        return $groupId;
    }

    public function testASuperAdminReplacesUserRights(): void
    {
        $target = $this->account(50);

        $outcome = $this->delegation()->replaceUserRights($this->superAdmin(), $target, [$this->add, $this->edit]);

        self::assertTrue($outcome->isDone());
        self::assertEqualsCanonicalizing([$this->add, $this->edit], $this->store->getUserRights(50));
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
        $delegation = new RightsDelegation(new BasicPermission($this->configuration));

        self::assertSame(
            Refusal::GroupsDisabled,
            $delegation->replaceGroupRights($this->superAdmin(), 1, [])->verdict()->refusal(),
        );
    }

    public function testAGroupRightTheSaveKeepsKeepsItsScopeForARestrictedDelegator(): void
    {
        $groupId = $this->group([$this->add => ['fr']]);
        $delegator = $this->delegatorHolding(60, [$this->add => [], $this->edit => ['de']]);

        $outcome = $this->delegation()->replaceGroupRights($delegator, $groupId, [$this->add, $this->edit]);

        self::assertTrue($outcome->isDone());
        self::assertEqualsCanonicalizing([$this->add, $this->edit], $this->store->getGroupRights($groupId));
        self::assertSame(['fr'], $this->store->getLanguageRestrictions($groupId, $this->add));
        self::assertSame(['de'], $this->store->getLanguageRestrictions($groupId, $this->edit));
    }

    public function testGroupRightRestrictionsAreRefusedWhenTheStoreHasNoGroups(): void
    {
        $delegation = new RightsDelegation(new BasicPermission($this->configuration));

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
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        self::assertSame(
            Refusal::TargetRightsNotHeld,
            $this->delegation()->deleteGroup($delegator, $groupId)->verdict()->refusal(),
        );
        self::assertSame([$this->edit], $this->store->getGroupRights($groupId));
        self::assertTrue($this->delegation()->deleteGroup($this->superAdmin(), $groupId)->isDone());
        self::assertSame([], $this->store->getGroupRights($groupId));
    }

    /** Advisory 2026-12-04. */
    public function testAutoJoinIsNotSwitchedOnForAGroupWhoseRightsTheDelegatorLacks(): void
    {
        $groupId = $this->group([$this->edit => []]);
        $delegator = $this->delegatorHolding(60, [$this->add => []]);

        $outcome = $this->delegation()->changeGroup(
            $delegator,
            $groupId,
            ['name' => 'Renamed', 'description' => '', 'auto_join' => true],
        );

        self::assertSame(Refusal::TargetRightsNotHeld, $outcome->verdict()->refusal());
        self::assertSame(0, (int) $this->store->getGroupData($groupId)['auto_join']);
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
}
