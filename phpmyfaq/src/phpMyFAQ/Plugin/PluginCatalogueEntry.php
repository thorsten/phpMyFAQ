<?php

/**
 * One plugin as the plugin directory and the plugin table describe it together.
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

final readonly class PluginCatalogueEntry
{
    /**
     * @param string $problem why plugin.json is refused, or why the plugin was deactivated
     */
    public function __construct(
        public string $name,
        public PluginStatus $status,
        public ?PluginManifest $manifest = null,
        public ?InstalledPlugin $installed = null,
        public string $problem = '',
    ) {
    }

    /**
     * The version of the files, or the installed version when the files are gone or unreadable.
     */
    public function version(): string
    {
        return $this->manifest->version ?? $this->installed->version ?? '';
    }
}
