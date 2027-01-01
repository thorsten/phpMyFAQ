<?php

/**
 * One entry in the plugin section of the admin navigation.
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

/**
 * One entry in the "Plugins" section of the admin navigation. It is shown to users who hold the
 * permission.
 */
final readonly class AdminNavigationEntry
{
    /**
     * @param string $labelKey translation key, "plugin.<slug>.<key>"
     * @param string $routeName route name, "plugin.<slug>.<name>"
     */
    public function __construct(
        public string $labelKey,
        public string $routeName,
        public PluginPermission $permission,
    ) {
    }
}
