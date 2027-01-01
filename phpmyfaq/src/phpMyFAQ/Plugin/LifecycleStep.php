<?php

/**
 * The steps of a plugin lifecycle transition that can refuse it.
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

enum LifecycleStep: string
{
    /** The files of the plugin do not match its manifest. */
    case Integrity = 'integrity';

    /** The plugin does not support this phpMyFAQ version. */
    case Compatibility = 'compatibility';

    /** A plugin this one requires is missing, too old or not active. */
    case Dependencies = 'dependencies';

    /** Another installed plugin requires this one. */
    case Dependants = 'dependants';

    /** A database migration of the plugin failed. */
    case Migrations = 'migrations';

    /** A right of the plugin could not be added or removed. */
    case Permissions = 'permissions';

    /** A setting of the plugin could not be removed. */
    case Settings = 'settings';

    /** The plugin's own code failed: register() or a lifecycle hook. */
    case Hook = 'hook';

    /** The plugin is in a state that does not allow the transition, or the state could not be stored. */
    case State = 'state';

    /** The directory of the plugin could not be removed. */
    case Files = 'files';

    /** No such plugin, or its plugin.json is invalid. */
    case Unknown = 'unknown-plugin';
}
