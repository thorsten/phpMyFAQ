<?php

/**
 * Decides route access from requirement and user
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
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Security;

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\User\CurrentUser;

/**
 * Decides whether a user meets the access requirement of a route. Pure: it neither throws nor
 * writes anything; AccessControlListener carries the verdict out.
 */
final class AccessDecision
{
    public function decide(AccessRequirement $requirement, CurrentUser $user): AccessVerdict
    {
        if ($requirement->mode === AccessMode::Public) {
            return AccessVerdict::granted();
        }

        if (!$user->isLoggedIn()) {
            return AccessVerdict::unauthenticated('User is not authenticated.');
        }

        $holds = static fn(PermissionType $right): bool => $user->perm->hasPermission(
            $user->getUserId(),
            $right->value,
        );

        return match ($requirement->mode) {
            AccessMode::Authenticated => AccessVerdict::granted(),
            AccessMode::AllOf => self::holdingAll($requirement->rights, $holds),
            AccessMode::AnyOf => self::holdingAny($requirement->rights, $holds),
        };
    }

    /**
     * @param list<PermissionType> $rights
     * @param callable(PermissionType): bool $holds
     */
    private static function holdingAll(array $rights, callable $holds): AccessVerdict
    {
        $missing = array_find($rights, static fn(PermissionType $right): bool => !$holds($right));

        return $missing instanceof PermissionType
            ? AccessVerdict::forbidden(sprintf('User has no "%s" permission.', $missing->name))
            : AccessVerdict::granted();
    }

    /**
     * @param list<PermissionType> $rights
     * @param callable(PermissionType): bool $holds
     */
    private static function holdingAny(array $rights, callable $holds): AccessVerdict
    {
        if (array_any($rights, $holds)) {
            return AccessVerdict::granted();
        }

        return AccessVerdict::forbidden(sprintf('User has none of the required permissions: %s.', implode(', ', array_map(
            static fn(PermissionType $right): string => $right->name,
            $rights,
        ))));
    }
}
