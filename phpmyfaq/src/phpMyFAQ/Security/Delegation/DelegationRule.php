<?php

/**
 * The pure rule for delegating rights, groups and accounts.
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

use LogicException;
use phpMyFAQ\Permission\RightGrant;
use phpMyFAQ\Permission\RightScope;

/**
 * Nobody grants, revokes or changes more than they hold themselves, and never outside their
 * scope. The rule reads nothing and writes nothing: it judges the values it is given.
 */
final class DelegationRule
{
    /**
     * A new grant must lie within the acting user's scope. An unrestricted grant is a grant,
     * not a narrowing, so only an unrestricted holder hands it out.
     */
    public function mayHandOut(Delegator $delegator, int $rightId, RightGrant $grant): DelegationVerdict
    {
        return $delegator->scopeOf($rightId)->covers($grant->categoryIds, $grant->languages)
            ? DelegationVerdict::allowed()
            : DelegationVerdict::refused(Refusal::HandOutExceedsScope, $rightId);
    }

    /**
     * Everything a change adds or takes away must lie within the acting user's scope. What the
     * grant holds outside that scope has to survive the change.
     */
    public function mayChange(
        Delegator $delegator,
        int $rightId,
        RightGrant $held,
        RightGrant $submitted,
    ): DelegationVerdict {
        return $delegator->scopeOf($rightId)->coversChange($held, $submitted)
            ? DelegationVerdict::allowed()
            : DelegationVerdict::refused(Refusal::ChangeExceedsScope, $rightId);
    }

    /**
     * Nobody revokes what they could not grant.
     */
    public function mayTakeAway(Delegator $delegator, int $rightId, RightGrant $held): DelegationVerdict
    {
        return $delegator->holds($rightId)
        && $delegator->scopeOf($rightId)->covers($held->categoryIds, $held->languages)
            ? DelegationVerdict::allowed()
            : DelegationVerdict::refused(Refusal::ChangeExceedsScope, $rightId);
    }

    /**
     * Whether the acting user holds every listed right, in whatever scope.
     *
     * @param array<int> $rightIds
     */
    public function holdsAll(Delegator $delegator, array $rightIds, Refusal $refusal): DelegationVerdict
    {
        foreach ($rightIds as $rightId) {
            if (!$delegator->holds($rightId)) {
                return DelegationVerdict::refused($refusal, $rightId);
            }
        }

        return DelegationVerdict::allowed();
    }

    /**
     * Whether the acting user holds every right of a target account or group in at least the
     * scope the target holds it in. Acting on the target acts on its rights in their full scope.
     *
     * @param array<int, RightScope> $scopesOfTarget scope per right id
     */
    public function coversAll(Delegator $delegator, array $scopesOfTarget): DelegationVerdict
    {
        foreach ($scopesOfTarget as $rightId => $scope) {
            if (!$delegator->holds($rightId) || !$delegator->scopeOf($rightId)->coversScope($scope)) {
                return DelegationVerdict::refused(Refusal::TargetRightsNotHeld, $rightId);
            }
        }

        return DelegationVerdict::allowed();
    }

    /**
     * A group grant carries one set of languages and one set of categories. Every language and
     * category the acting user holds is only safe to hand out together if they hold each
     * combination; holding them through separate grants must not merge into a wider grant.
     */
    public function mayHandOutAsOneGrant(Delegator $delegator, int $rightId): DelegationVerdict
    {
        if (!$delegator->holds($rightId)) {
            return DelegationVerdict::refused(Refusal::RightNotHeld, $rightId);
        }

        $scope = $delegator->scopeOf($rightId);

        return $scope->covers($scope->categoryIdsInAnyLanguage(), $scope->languagesInAnyCategory())
            ? DelegationVerdict::allowed()
            : DelegationVerdict::refused(Refusal::SeparateGrants, $rightId);
    }

    /**
     * The grant a right is handed out in when the acting user passes on all they hold. Ask
     * mayHandOutAsOneGrant() first: a right that is not held has no such grant.
     *
     * @throws LogicException if the right cannot be handed out as one grant
     */
    public function widestSingleGrant(Delegator $delegator, int $rightId): RightGrant
    {
        if (!$this->mayHandOutAsOneGrant($delegator, $rightId)->isAllowed()) {
            throw new LogicException(sprintf(
                'The right %d cannot be handed out as one grant; ask mayHandOutAsOneGrant() first.',
                $rightId,
            ));
        }

        $scope = $delegator->scopeOf($rightId);

        return new RightGrant($scope->categoryIdsInAnyLanguage(), $scope->languagesInAnyCategory());
    }

    /**
     * The language restriction a newly granted right gets, an empty list meaning unrestricted.
     * Restriction rows stored ahead of the grant are kept. An acting user whose own scope is
     * restricted (a non-null list) hands the right out within that scope only: the stored
     * restriction is narrowed to the languages they hold, and an unrestricted or disjoint
     * restriction becomes exactly their own scope. An empty own scope (a right held in no
     * language) is refused, as an empty list would read as unrestricted.
     *
     * @param array<string>      $storedLanguages
     * @param array<string>|null $ownLanguages    null means every language
     * @return array<string>
     * @throws LogicException if the acting user holds the right in no language
     */
    public function narrowLanguages(array $storedLanguages, ?array $ownLanguages): array
    {
        if ($ownLanguages === null) {
            return $storedLanguages;
        }

        if ($ownLanguages === []) {
            throw new LogicException('A right held in no language cannot be handed out.');
        }

        $languages = array_values(array_intersect($storedLanguages, $ownLanguages));

        return $languages === [] ? $ownLanguages : $languages;
    }

    /**
     * A non-superadmin never alters a superadmin or protected account.
     */
    public function mayTouchAccount(
        Delegator $delegator,
        bool $targetIsSuperAdmin,
        string $targetStatus,
    ): DelegationVerdict {
        if ($delegator->isSuperAdmin) {
            return DelegationVerdict::allowed();
        }

        return $targetIsSuperAdmin || strtolower($targetStatus) === 'protected'
            ? DelegationVerdict::refused(Refusal::TargetPrivileged)
            : DelegationVerdict::allowed();
    }

    /**
     * A protected account is out of reach of every non-superadmin, so only a superadmin makes
     * an account protected.
     */
    public function mayAssignStatus(Delegator $delegator, string $status): DelegationVerdict
    {
        return $delegator->isSuperAdmin || strtolower($status) !== 'protected'
            ? DelegationVerdict::allowed()
            : DelegationVerdict::refused(Refusal::StatusReserved);
    }
}
