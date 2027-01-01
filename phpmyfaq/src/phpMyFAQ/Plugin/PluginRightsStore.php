<?php

/**
 * Stores the rights that belong to plugins.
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

interface PluginRightsStore
{
    /**
     * Makes sure the right exists. Returns true when it exists afterwards.
     */
    public function add(PluginPermission $permission): bool;

    /**
     * Removes every right of the plugin ("plugin.<slug>." exactly) and every grant of those rights.
     *
     * @param string $slug PluginManifest::slug()
     */
    public function removeAllOf(string $slug): bool;
}
