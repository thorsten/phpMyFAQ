<?php

/**
 * Repository for group memberships that must tell a failed read from an empty one.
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
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;

final readonly class GroupMembershipRepository
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * Returns the user IDs of the existing accounts that are members of the group $groupId, or
     * null when they cannot be read. A group without members is an empty list. Like
     * MediumPermissionRepository::getGroupMembers(), a membership of an account that no longer
     * exists is not listed. A database exception (the PDO drivers and Mysqli throw where the
     * native drivers return false) is a failed read as well.
     *
     * @param int $groupId Group ID
     * @return array<int>|null
     */
    public function listGroupMembers(int $groupId): ?array
    {
        if ($groupId <= 0) {
            return null;
        }

        try {
            return $this->readGroupMembers($groupId);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * @return array<int>|null
     * @throws Exception
     */
    private function readGroupMembers(int $groupId): ?array
    {
        $select = sprintf(
            'SELECT fug.user_id AS user_id FROM %sfaquser_group fug JOIN %sfaquser fu ON fu.user_id = fug.user_id '
            . 'WHERE fug.group_id = %d',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $groupId,
        );

        $database = $this->configuration->getDb();
        $result = $database->query($select);
        if ($result === false) {
            return null;
        }

        $memberIds = [];
        while (true) {
            $row = $database->fetchArray($result);
            if ($row === false || $row === null || $row === []) {
                break;
            }

            $memberIds[] = (int) $row['user_id'];
        }

        return $memberIds;
    }

    /**
     * Removes the memberships of the group $groupId that belong to no existing account. The
     * DELETE itself proves the absence, so a failed lookup is never mistaken for one. A database
     * exception is a failed cleanup, like a false query result.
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

        try {
            return (bool) $this->configuration->getDb()->query($delete);
        } catch (Exception) {
            return false;
        }
    }
}
