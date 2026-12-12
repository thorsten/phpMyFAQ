<?php

/**
 * Hands out, takes away and changes rights and restrictions on behalf of an acting user.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\User;

/* @mago-expect lint:kan-defect - one class owns every delegation operation so the rule is applied in one place; split by target kind when the user and group operations settle */
/**
 * Hands out, takes away and changes rights, restrictions and memberships on behalf of an acting
 * user. Every operation asks the delegation rule first and writes only when it allows.
 */
final class RightsDelegation
{
    public function __construct(
        private readonly PermissionInterface $store,
        private readonly DelegationRule $rule = new DelegationRule(),
    ) {
    }

    /**
     * Whether the acting user holds every right they want to hand out as a direct right. Asked on
     * its own when the target account does not load: who may not hand the rights out is refused
     * before they learn whether the account exists.
     *
     * @param array<int> $rightIds
     */
    public function mayHandOutUserRights(Delegator $delegator, array $rightIds): DelegationVerdict
    {
        return $this->rule->holdsAll($delegator, $rightIds, Refusal::RightNotHeld);
    }

    /**
     * Whether the acting user may hand out a direct right restricted to the given languages, an
     * empty list meaning every language.
     *
     * @param array<string> $languages
     */
    public function mayHandOutUserRight(Delegator $delegator, int $rightId, array $languages): DelegationVerdict
    {
        return $this->rule->mayHandOut($delegator, $rightId, RightGrant::fromRestrictions([], $languages));
    }

    /**
     * Replaces the direct rights of an account. A right the account keeps stays in the scope it
     * is held in; only the rights the save adds or takes away are judged against the acting
     * user's scope. The acting user's scope is read before any write, because it may itself
     * derive from the account being changed.
     *
     * @param array<int> $rightIds the direct rights the account is to hold
     */
    public function replaceUserRights(Delegator $delegator, User $target, array $rightIds): DelegationOutcome
    {
        $permission = $target->perm;
        $userId = $target->getUserId();

        $verdict = $this->mayHandOutUserRights($delegator, $rightIds);
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        // A direct right is never category-restricted, so it is handed out only for the
        // languages the acting user holds it in across every category.
        $ownLanguages = [];
        foreach ($rightIds as $rightId) {
            $ownLanguages[$rightId] = $delegator->scopeOf($rightId)->languagesInEveryCategory();
        }

        $verdict = $this->rule->mayTouchAccount($delegator, $target->isSuperAdmin(), $target->getStatus());
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        // The save revokes every right it does not list, so the removal direction counts too.
        $verdict = $this->rule->holdsAll(
            $delegator,
            $permission->getAllUserRights($userId),
            Refusal::TargetRightsNotHeld,
        );
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        $storedLanguages = $permission instanceof BasicPermission
            ? $permission->getAllUserLanguageRestrictions($userId)
            : [];
        $heldRightIds = $permission->getUserRights($userId);

        foreach (array_diff($rightIds, $heldRightIds) as $grantedRightId) {
            if ($ownLanguages[$grantedRightId] === []) {
                return DelegationOutcome::refused(DelegationVerdict::refused(
                    Refusal::HandOutExceedsScope,
                    $grantedRightId,
                ));
            }
        }

        foreach (array_diff($heldRightIds, $rightIds) as $revokedRightId) {
            $verdict = $this->rule->mayHandOut(
                $delegator,
                $revokedRightId,
                RightGrant::fromRestrictions([], $storedLanguages[$revokedRightId] ?? []),
            );
            if (!$verdict->isAllowed()) {
                return DelegationOutcome::refused(DelegationVerdict::refused(
                    Refusal::ChangeExceedsScope,
                    $revokedRightId,
                ));
            }
        }

        if (!$permission->refuseAllUserRights($userId)) {
            return DelegationOutcome::failed();
        }

        foreach ($rightIds as $rightId) {
            $languages = in_array($rightId, $heldRightIds, strict: true)
                ? $storedLanguages[$rightId] ?? []
                : $this->rule->narrowLanguages($storedLanguages[$rightId] ?? [], $ownLanguages[$rightId]);

            // Restrict first, grant second: if restricting fails, the right stays ungranted.
            if (
                $languages !== []
                && $permission instanceof BasicPermission
                && !$permission->setUserLanguageRestrictions($userId, $rightId, $languages)
            ) {
                return DelegationOutcome::failed();
            }

            $permission->grantUserRight($userId, $rightId);
        }

        return DelegationOutcome::done();
    }

    /**
     * Sets the language restriction of a direct right, an empty list meaning every language.
     * For an account that does not hold the right yet this is a hand-out; for one that holds
     * it, the languages added and removed are judged.
     *
     * @param array<string> $languages
     */
    public function restrictUserRight(
        Delegator $delegator,
        User $target,
        int $rightId,
        array $languages,
    ): DelegationOutcome {
        $permission = $target->perm;
        $userId = $target->getUserId();
        $targetHoldsRight = $permission->checkUserRight($userId, $rightId);

        if (!$targetHoldsRight) {
            $verdict = $this->mayHandOutUserRight($delegator, $rightId, $languages);
            if (!$verdict->isAllowed()) {
                return DelegationOutcome::refused($verdict);
            }
        }

        $verdict = $this->rule->mayTouchAccount($delegator, $target->isSuperAdmin(), $target->getStatus());
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        if (!$permission instanceof BasicPermission) {
            return DelegationOutcome::failed();
        }

        if ($targetHoldsRight) {
            $verdict = $this->rule->mayChange(
                $delegator,
                $rightId,
                RightGrant::fromRestrictions([], $permission->getUserLanguageRestrictions($userId, $rightId)),
                RightGrant::fromRestrictions([], $languages),
            );
            if (!$verdict->isAllowed()) {
                return DelegationOutcome::refused($verdict);
            }
        }

        return $permission->setUserLanguageRestrictions($userId, $rightId, $languages)
            ? DelegationOutcome::done()
            : DelegationOutcome::failed();
    }

    /**
     * A non-superadmin never alters a superadmin or protected account.
     */
    public function mayTouchAccount(Delegator $delegator, User $target): DelegationVerdict
    {
        return $this->rule->mayTouchAccount($delegator, $target->isSuperAdmin(), $target->getStatus());
    }

    /**
     * Whether the acting user may take over or delete the account: changing its e-mail address,
     * resetting its second factor or deleting it acts on every right it holds, directly or through
     * its groups, in the scope it holds them in.
     */
    public function mayManageAccount(Delegator $delegator, User $target): DelegationVerdict
    {
        $verdict = $this->mayTouchAccount($delegator, $target);
        if (!$verdict->isAllowed() || $delegator->isSuperAdmin) {
            return $verdict;
        }

        $userId = $target->getUserId();
        $scopes = [];
        foreach ($target->perm->getAllUserRights($userId) as $rightId) {
            $scopes[(int) $rightId] = $target->perm->getScopeForRight($userId, (int) $rightId);
        }

        return $this->rule->coversAll($delegator, $scopes);
    }

    /**
     * Replaces the rights of a group. A right the group keeps stays in the scope it is held in;
     * a right the save adds is restricted to the acting user's scope; a right it takes away must
     * be held by the acting user in at least the scope the group holds it in.
     *
     * @param array<int> $rightIds the rights the group is to hold
     */
    public function replaceGroupRights(Delegator $delegator, int $groupId, array $rightIds): DelegationOutcome
    {
        $acting = $delegator->permission();
        $heldRightIds = $acting instanceof MediumPermission ? $acting->getGroupRights($groupId) : [];

        // The acting user's scope per new right is read here, before any write, because it may
        // itself derive from the group being changed.
        $handOut = [];
        foreach (array_diff($rightIds, $heldRightIds) as $rightId) {
            $verdict = $this->rule->mayHandOutAsOneGrant($delegator, $rightId);
            if (!$verdict->isAllowed()) {
                return DelegationOutcome::refused($verdict);
            }

            $handOut[$rightId] = $this->rule->widestSingleGrant($delegator, $rightId);
        }

        // The save revokes every right it does not list, so the rights the group holds count too.
        if (!$delegator->isSuperAdmin) {
            if (!$acting instanceof MediumPermission) {
                return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupSupportMissing));
            }

            $verdict = $this->rule->holdsAll($delegator, $heldRightIds, Refusal::TargetRightsNotHeld);
            if (!$verdict->isAllowed()) {
                return DelegationOutcome::refused($verdict);
            }

            foreach (array_diff($heldRightIds, $rightIds) as $revokedRightId) {
                $verdict = $this->rule->mayTakeAway(
                    $delegator,
                    $revokedRightId,
                    $this->grantOfGroup($acting, $groupId, $revokedRightId),
                );
                if (!$verdict->isAllowed()) {
                    return DelegationOutcome::refused($verdict);
                }
            }
        }

        if (!$this->store instanceof MediumPermission) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupsDisabled));
        }

        // refuseAllGroupRights() drops the language restriction rows along with the rights, and a
        // missing row means "all languages". Capture them first so a kept right keeps its scope.
        $storedLanguages = $this->store->getAllLanguageRestrictions($groupId);

        if (!$this->store->refuseAllGroupRights($groupId)) {
            return DelegationOutcome::failed();
        }

        $failed = false;
        foreach ($rightIds as $rightId) {
            // A kept right has no hand-out grant: its languages are put back as they were and its
            // categories are not touched.
            $grant = $handOut[$rightId] ?? null;
            $languages = $this->rule->narrowLanguages($storedLanguages[$rightId] ?? [], $grant?->languages);

            // Restrict first, grant second: if restricting fails, the right stays ungranted.
            if ($languages !== [] && !$this->store->setLanguageRestrictions($groupId, $rightId, $languages)) {
                $failed = true;
                continue;
            }

            if (
                $grant?->categoryIds !== null
                && !$this->store->setCategoryRestrictions($groupId, $rightId, $grant->categoryIds)
            ) {
                $failed = true;
                continue;
            }

            if (!$this->store->grantGroupRight($groupId, $rightId)) {
                $failed = true;
            }
        }

        return $failed ? DelegationOutcome::failed() : DelegationOutcome::done();
    }

    /**
     * @param array<int> $categoryIds an empty list means every category
     */
    public function restrictGroupRightToCategories(
        Delegator $delegator,
        int $groupId,
        int $rightId,
        array $categoryIds,
    ): DelegationOutcome {
        if (!$this->store instanceof MediumPermission) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupsDisabled));
        }

        $languages = $this->store->getLanguageRestrictions($groupId, $rightId);
        $verdict = $this->mayRestrictGroupRight(
            $this->store,
            $delegator,
            $groupId,
            $rightId,
            RightGrant::fromRestrictions($this->store->getCategoryRestrictions($groupId, $rightId), $languages),
            RightGrant::fromRestrictions($categoryIds, $languages),
        );
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        return $this->store->setCategoryRestrictions($groupId, $rightId, $categoryIds)
            ? DelegationOutcome::done()
            : DelegationOutcome::failed();
    }

    /**
     * @param array<string> $languages an empty list means every language
     */
    public function restrictGroupRightToLanguages(
        Delegator $delegator,
        int $groupId,
        int $rightId,
        array $languages,
    ): DelegationOutcome {
        if (!$this->store instanceof MediumPermission) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupsDisabled));
        }

        $categoryIds = $this->store->getCategoryRestrictions($groupId, $rightId);
        $verdict = $this->mayRestrictGroupRight(
            $this->store,
            $delegator,
            $groupId,
            $rightId,
            RightGrant::fromRestrictions($categoryIds, $this->store->getLanguageRestrictions($groupId, $rightId)),
            RightGrant::fromRestrictions($categoryIds, $languages),
        );
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        return $this->store->setLanguageRestrictions($groupId, $rightId, $languages)
            ? DelegationOutcome::done()
            : DelegationOutcome::failed();
    }

    /**
     * Restrictions saved for a right the group does not hold yet are a hand-out, judged by the
     * scope being handed out; for a right it holds they are a change, judged by what is added and
     * taken away. The rest of the group's restriction, which may exceed the acting user's scope,
     * is submitted back unchanged.
     */
    private function mayRestrictGroupRight(
        MediumPermission $store,
        Delegator $delegator,
        int $groupId,
        int $rightId,
        RightGrant $held,
        RightGrant $submitted,
    ): DelegationVerdict {
        return in_array($rightId, $store->getGroupRights($groupId), strict: true)
            ? $this->rule->mayChange($delegator, $rightId, $held, $submitted)
            : $this->rule->mayHandOut($delegator, $rightId, $submitted);
    }

    /**
     * Replaces the members of a group. Group rights are inherited by every member, so the acting
     * user must hold every right of the group in at least the scope the group holds it in.
     *
     * @param array<int> $memberIds
     */
    public function replaceGroupMembers(Delegator $delegator, int $groupId, array $memberIds): DelegationOutcome
    {
        $verdict = $this->coversGroup($delegator, $groupId);
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        if (!$this->store instanceof MediumPermission) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupsDisabled));
        }

        if (!$this->store->removeAllUsersFromGroup($groupId)) {
            return DelegationOutcome::failed();
        }

        $failed = false;
        foreach ($memberIds as $memberId) {
            if ($this->store->addToGroup($memberId, $groupId)) {
                continue;
            }

            $failed = true;
        }

        return $failed ? DelegationOutcome::failed() : DelegationOutcome::done();
    }

    /**
     * Changes the name, description and auto-join flag of a group. Switching auto-join on makes
     * every newly registered account inherit the group's rights.
     *
     * @param array{name: string, description: string, auto_join: bool} $groupData
     */
    public function changeGroup(Delegator $delegator, int $groupId, array $groupData): DelegationOutcome
    {
        if ($groupData['auto_join']) {
            $verdict = $this->coversGroup($delegator, $groupId);
            if (!$verdict->isAllowed()) {
                return DelegationOutcome::refused($verdict);
            }
        }

        if (!$this->store instanceof MediumPermission) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupsDisabled));
        }

        return $this->store->changeGroup($groupId, $groupData)
            ? DelegationOutcome::done()
            : DelegationOutcome::failed();
    }

    /**
     * Deletes a group together with the rights, memberships and restrictions it carries.
     */
    public function deleteGroup(Delegator $delegator, int $groupId): DelegationOutcome
    {
        $verdict = $this->coversGroup($delegator, $groupId);
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        if (!$this->store instanceof MediumPermission) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupsDisabled));
        }

        return $this->store->deleteGroup($groupId) ? DelegationOutcome::done() : DelegationOutcome::failed();
    }

    /**
     * Whether the acting user holds every right of the group in at least the scope the group holds
     * it in. Fails closed: a backend that cannot enumerate group rights cannot prove it.
     */
    private function coversGroup(Delegator $delegator, int $groupId): DelegationVerdict
    {
        if ($delegator->isSuperAdmin) {
            return DelegationVerdict::allowed();
        }

        $acting = $delegator->permission();
        if (!$acting instanceof MediumPermission) {
            return DelegationVerdict::refused(Refusal::GroupSupportMissing);
        }

        $scopes = [];
        foreach ($acting->getGroupRights($groupId) as $rightId) {
            $scopes[(int) $rightId] = RightScope::ofGrants($this->grantOfGroup($acting, $groupId, (int) $rightId));
        }

        return $this->rule->coversAll($delegator, $scopes);
    }

    private function grantOfGroup(MediumPermission $permission, int $groupId, int $rightId): RightGrant
    {
        return RightGrant::fromRestrictions(
            $permission->getCategoryRestrictions($groupId, $rightId),
            $permission->getLanguageRestrictions($groupId, $rightId),
        );
    }
}
