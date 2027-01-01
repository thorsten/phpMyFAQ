<?php

/**
 * The capabilities a plugin manifest can declare.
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
 * A plugin may only use a PluginRegistrar method whose capability its plugin.json declares.
 */
enum PluginCapability: string
{
    case Subscribers = 'subscribers';
    case Routes = 'routes';
    case Services = 'services';
    case Migrations = 'migrations';
    case Templates = 'templates';
    case Assets = 'assets';
    case Translations = 'translations';
    case Settings = 'settings';
    case Permissions = 'permissions';
    case AdminNavigation = 'admin-navigation';
    case Commands = 'commands';
    case ScheduledTasks = 'scheduled-tasks';
}
