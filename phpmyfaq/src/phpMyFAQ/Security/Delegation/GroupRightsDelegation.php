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

use phpMyFAQ\Configuration;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\User;

/**
 * Hands out, takes away and changes the rights, restrictions and members of groups on behalf of an
 * acting user. Every operation asks the delegation rule first and writes only when it allows.
 *
 * Two permission objects are involved and never merged: the acting user's permission object, read
 * through the delegator, answers what the acting user holds and which rights and restrictions the
 * group holds; every write goes through the store. The members of a group are the exception: they
 * are read once through the store, and that one list is judged and written against, so the
 * members that are judged are the members that are written.
 */
final class GroupRightsDelegation
{
    public function __construct(
        private readonly Configuration $configuration,
        private readonly PermissionInterface $store,
        private readonly DelegationRule $rule = new DelegationRule(),
    ) {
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
            $grantHandOut = $this->rule->handOutAsOneGrant($delegator, $rightId);
            if (!$grantHandOut->isAllowed()) {
                return DelegationOutcome::refused($grantHandOut->verdict());
            }

            $handOut[$rightId] = $grantHandOut->grant();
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

        if (!$this->knowsGroup($this->store, $groupId)) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupUnknown));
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

        if (!$this->knowsGroup($this->store, $groupId)) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupUnknown));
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

        if (!$this->knowsGroup($this->store, $groupId)) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupUnknown));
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

        if (!$this->knowsGroup($this->store, $groupId)) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupUnknown));
        }

        // One read decides and writes the change. A list that cannot be read is no empty list:
        // nothing could be judged, so nothing is written.
        $store = $this->store;
        $currentMemberIds = $store->listGroupMembers($groupId);
        if ($currentMemberIds === null) {
            return DelegationOutcome::failedBeforeWriting();
        }

        $verdict = $this->mayChangeMembersOf($delegator, $currentMemberIds, $memberIds);
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        $verdict = $this->addsExistingAccountsOnly($currentMemberIds, $memberIds);
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        // Only what changes is written: a kept member's row is never touched, so it cannot be lost
        // when another write fails. Every write is tried, even after one fails.
        $written = [
            ...array_map(static fn(int $memberId): bool => $store->removeFromGroup(
                $memberId,
                $groupId,
            ), array_unique(array_diff($currentMemberIds, $memberIds))),
            ...array_map(static fn(int $memberId): bool => $store->addToGroup(
                $memberId,
                $groupId,
            ), array_unique(array_diff($memberIds, $currentMemberIds))),
            // The member list never names a membership of an account that no longer exists, so no
            // save removes it; it is cleaned up on its own.
            $store->removeMembershipsOfVanishedAccounts($groupId),
        ];

        return in_array(false, $written, strict: true) ? DelegationOutcome::failed() : DelegationOutcome::done();
    }

    /**
     * A non-superadmin neither adds a superadmin or protected account to the group nor removes one
     * from it. Members the save keeps are not judged. The current members are the one list the
     * change is written against, read through the store.
     *
     * Fails closed for a member the save removes: the member query joins the user table, so the
     * account exists, and if it does not load, its privilege cannot be proven. A member the save
     * adds that does not load is skipped here only because addsExistingAccountsOnly(), asked right
     * after this method, refuses it; keep that order.
     *
     * @param array<int> $currentMemberIds the members the group has
     * @param array<int> $memberIds        the members the group is to have
     */
    private function mayChangeMembersOf(
        Delegator $delegator,
        array $currentMemberIds,
        array $memberIds,
    ): DelegationVerdict {
        if ($delegator->isSuperAdmin) {
            return DelegationVerdict::allowed();
        }

        $acting = $delegator->permission();
        if (!$acting instanceof MediumPermission) {
            return DelegationVerdict::refused(Refusal::GroupSupportMissing);
        }

        foreach (array_diff($currentMemberIds, $memberIds) as $removedMemberId) {
            $verdict = $this->mayTouchMember($delegator, (int) $removedMemberId);
            if (!$verdict->isAllowed()) {
                return $verdict;
            }
        }

        foreach (array_diff($memberIds, $currentMemberIds) as $addedMemberId) {
            $member = new User($this->configuration);
            if (!$member->getUserById((int) $addedMemberId, allowBlockedUsers: true)) {
                continue;
            }

            $verdict = $this->rule->mayTouchAccount($delegator, $member->isSuperAdmin(), $member->getStatus());
            if (!$verdict->isAllowed()) {
                return $verdict;
            }
        }

        return DelegationVerdict::allowed();
    }

    /**
     * Whether the acting user may take an existing member out of the group. A member that does not
     * load cannot be proven ordinary, so it counts as privileged.
     */
    private function mayTouchMember(Delegator $delegator, int $memberId): DelegationVerdict
    {
        $member = new User($this->configuration);
        if (!$member->getUserById($memberId, allowBlockedUsers: true)) {
            return DelegationVerdict::refused(Refusal::TargetPrivileged);
        }

        return $this->rule->mayTouchAccount($delegator, $member->isSuperAdmin(), $member->getStatus());
    }

    /**
     * Every member the save adds has to be an existing account: a membership written for an id
     * that loads no account would be inherited by an account created with that id later. This is
     * a rule of data integrity, not of privilege, so it binds a superadmin as well. Removing a
     * leftover membership of an account that no longer exists stays allowed.
     *
     * @param array<int> $currentMemberIds the members the group has
     * @param array<int> $memberIds        the members the group is to have
     */
    private function addsExistingAccountsOnly(array $currentMemberIds, array $memberIds): DelegationVerdict
    {
        foreach (array_diff($memberIds, $currentMemberIds) as $memberId) {
            $member = new User($this->configuration);
            if (!$member->getUserById((int) $memberId, allowBlockedUsers: true)) {
                return DelegationVerdict::refused(Refusal::AccountUnknown);
            }
        }

        return DelegationVerdict::allowed();
    }

    /**
     * Changes the name, description and auto-join flag of a group. Switching auto-join on makes
     * every newly registered account inherit the group's rights. The name matters as well: the
     * directory logins join their users to the group that carries the name of the directory group.
     *
     * @param array{name: string, description: string, auto_join: bool} $groupData
     */
    public function changeGroup(Delegator $delegator, int $groupId, array $groupData): DelegationOutcome
    {
        $verdict = $this->coversGroup($delegator, $groupId);
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
        }

        if (!$this->store instanceof MediumPermission) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupsDisabled));
        }

        if (!$this->knowsGroup($this->store, $groupId)) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupUnknown));
        }

        return $this->store->changeGroup($groupId, $groupData)
            ? DelegationOutcome::done()
            : DelegationOutcome::failed();
    }

    /**
     * Deletes a group together with the rights, memberships and restrictions it carries. Deleting
     * it takes every member out of it, which is judged like removing them from the member list.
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

        if (!$this->knowsGroup($this->store, $groupId)) {
            return DelegationOutcome::refused(DelegationVerdict::refused(Refusal::GroupUnknown));
        }

        // Deleting the group takes every member out of it, judged from one read of the members. A
        // list that cannot be read is no empty list: nothing could be judged, so nothing is deleted.
        $currentMemberIds = $this->store->listGroupMembers($groupId);
        if ($currentMemberIds === null) {
            return DelegationOutcome::failedBeforeWriting();
        }

        $verdict = $this->mayChangeMembersOf($delegator, $currentMemberIds, []);
        if (!$verdict->isAllowed()) {
            return DelegationOutcome::refused($verdict);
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

    /**
     * Rights, restrictions and members are written for a group that exists only: rows written for
     * an unknown id would be inherited by a group created with that id later.
     */
    private function knowsGroup(MediumPermission $store, int $groupId): bool
    {
        return $store->getGroupData($groupId) !== [];
    }

    private function grantOfGroup(MediumPermission $permission, int $groupId, int $rightId): RightGrant
    {
        return RightGrant::fromRestrictions(
            $permission->getCategoryRestrictions($groupId, $rightId),
            $permission->getLanguageRestrictions($groupId, $rightId),
        );
    }
}
