<?php

/**
 * Repository for the cleanup of group memberships.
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

namespace phpMyFAQ\Permission;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;

final readonly class GroupMembershipRepository
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * Removes the memberships of the group $groupId that belong to no existing account. The
     * DELETE itself proves the absence, so a failed lookup is never mistaken for one.
     *
     * @param int $groupId Group ID
     */
    public function removeMembershipsOfVanishedAccounts(int $groupId): bool
    {
        if ($groupId <= 0) {
            return false;
        }

        $delete = sprintf(
            'DELETE FROM %sfaquser_group WHERE group_id = %d AND user_id NOT IN (SELECT user_id FROM %sfaquser)',
            Database::getTablePrefix(),
            $groupId,
            Database::getTablePrefix(),
        );

        return (bool) $this->configuration->getDb()->query($delete);
    }
}
