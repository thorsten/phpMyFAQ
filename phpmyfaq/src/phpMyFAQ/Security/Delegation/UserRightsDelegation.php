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
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Security\Delegation;

use phpMyFAQ\Permission\BasicPermission;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\User;

/**
 * Hands out, takes away and changes the direct rights of accounts, and judges who may act on an
 * account. Every operation asks the delegation rule first and writes only when it allows; writes
 * go through the permission object of the target account.
 */
final class UserRightsDelegation
{
    public function __construct(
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

        // Every right revoked above is put back or granted, even after one write fails: returning
        // early would leave the rights after it revoked.
        $failed = false;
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
                $failed = true;
                continue;
            }

            if (!$permission->grantUserRight($userId, $rightId)) {
                $failed = true;
            }
        }

        return $failed ? DelegationOutcome::failed() : DelegationOutcome::done();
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
            return DelegationOutcome::failedBeforeWriting();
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
     * Whether the acting user may give an account the given status. The status `protected` is
     * reserved for a superadmin.
     */
    public function mayAssignStatus(Delegator $delegator, string $status): DelegationVerdict
    {
        return $this->rule->mayAssignStatus($delegator, $status);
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
            $scopes[(int) $rightId] = $this->scopeOfListedRight($target->perm->getScopeForRight(
                $userId,
                (int) $rightId,
            ));
        }

        return $this->rule->coversAll($delegator, $scopes);
    }

    /**
     * The scope of a right the account's rights list names. An empty scope cannot be what the
     * account holds: the basic permission level reads no scope for a blocked account, although its
     * rights list names the right. Read as empty, every acting user would cover it, so it counts
     * as unrestricted.
     */
    private function scopeOfListedRight(RightScope $scope): RightScope
    {
        return $scope->isEmpty() ? RightScope::unrestricted() : $scope;
    }
}
