<?php

/**
 * Everything one plugin registered, as an immutable snapshot.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Setup\Migration\MigrationInterface;

final readonly class PluginRegistrations
{
    /**
     * @param list<MigrationInterface> $migrations in the order they have to run
     * @param list<PluginSetting> $settings
     * @param list<PluginPermission> $permissions
     */
    public function __construct(
        public PluginManifest $manifest,
        public array $migrations = [],
        public array $settings = [],
        public array $permissions = [],
    ) {
    }
}
