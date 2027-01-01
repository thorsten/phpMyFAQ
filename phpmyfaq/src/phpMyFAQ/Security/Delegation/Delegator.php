<?php

/**
 * The acting user as the delegation rule sees them.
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

use phpMyFAQ\Permission\PermissionInterface;
use phpMyFAQ\Permission\RightScope;
use phpMyFAQ\User\CurrentUser;

/**
 * The acting user as the delegation rule sees them. A superadmin holds every right in every
 * scope; that special case lives here and nowhere else.
 */
final readonly class Delegator
{
    private function __construct(
        public int $userId,
        public bool $isSuperAdmin,
        private PermissionInterface $permission,
    ) {
    }

    public static function of(CurrentUser $user): self
    {
        return new self($user->getUserId(), $user->isSuperAdmin(), $user->perm);
    }

    public static function acting(int $userId, bool $isSuperAdmin, PermissionInterface $permission): self
    {
        return new self($userId, $isSuperAdmin, $permission);
    }

    public function holds(int $rightId): bool
    {
        return $this->isSuperAdmin || $this->permission->hasPermission($this->userId, $rightId);
    }

    public function scopeOf(int $rightId): RightScope
    {
        return $this->isSuperAdmin
            ? RightScope::unrestricted()
            : $this->permission->getScopeForRight($this->userId, $rightId);
    }

    /**
     * The permission object the acting user was loaded with. Group checks read the rights of
     * a group through it.
     */
    public function permission(): PermissionInterface
    {
        return $this->permission;
    }
}
