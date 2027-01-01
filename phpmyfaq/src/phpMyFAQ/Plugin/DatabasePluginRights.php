<?php

/**
 * Stores plugin rights in the phpMyFAQ rights tables.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Permission\BasicPermission;
use Throwable;

final readonly class DatabasePluginRights implements PluginRightsStore
{
    public function __construct(
        private BasicPermission $permission,
    ) {
    }

    /**
     * Most drivers throw on a failed statement; this store reports false instead, as Sqlite3 does.
     */
    public function add(PluginPermission $permission): bool
    {
        try {
            if ($this->permission->getRightId($permission->rightName()) > 0) {
                return true;
            }

            return $this->permission->addRight([
                'name' => $permission->rightName(),
                'description' => $permission->description,
            ]) > 0;
        } catch (Throwable) {
            return false;
        }
    }

    public function removeAllOf(string $slug): bool
    {
        if ($slug === '') {
            return false;
        }

        try {
            return $this->permission->removeRightsWithPrefix('plugin.' . $slug . '.');
        } catch (Throwable) {
            return false;
        }
    }
}
