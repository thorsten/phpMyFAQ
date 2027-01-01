<?php

/**
 * What an administrator sees as the status of a plugin.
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

enum PluginStatus: string
{
    /** In the plugin directory with a valid plugin.json, not installed. */
    case Available = 'available';

    /** A directory without plugin.json: a plugin of API v1, which is no longer loaded. */
    case NeedsMigration = 'needs-migration';

    /** Its plugin.json is refused. */
    case Invalid = 'invalid';

    case Installed = 'installed';

    case Active = 'active';

    case Deactivated = 'deactivated';

    /** Installed, but its directory is gone. It can only be uninstalled. */
    case MissingFiles = 'missing-files';
}
