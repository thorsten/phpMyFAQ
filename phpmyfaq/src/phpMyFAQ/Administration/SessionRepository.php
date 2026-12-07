<?php

/**
 * Session Repository.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-12-02
 */

declare(strict_types=1);

namespace phpMyFAQ\Administration;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;

readonly class SessionRepository
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * Counts users with active sessions from the faquser table.
     */
    public function countOnlineUsersFromFaqUser(int $minTimestamp): int
    {
        $query = sprintf(
            'SELECT COUNT(*) AS cnt FROM %sfaquser WHERE session_id IS NOT NULL AND session_timestamp >= %d AND success = 1',
            Database::getTablePrefix(),
            $minTimestamp,
        );

        $result = $this->configuration->getDb()->query($query);
        if ($result) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (is_object($row) && property_exists($row, 'cnt')) {
                return (int) $row->cnt;
            }
        }

        return 0;
    }
}
