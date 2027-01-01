<?php

/**
 * The lifecycle transitions of a plugin as they are named on the command line and in the admin API.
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

use phpMyFAQ\Enums\PermissionType;

enum PluginTransition: string
{
    case Install = 'install';
    case Activate = 'activate';
    case Deactivate = 'deactivate';
    case Update = 'update';
    case Uninstall = 'uninstall';

    /**
     * @param string $reason stored with the plugin when it is deactivated; ignored otherwise
     */
    public function apply(PluginLifecycleActions $actions, string $name, string $reason = ''): LifecycleOutcome
    {
        return match ($this) {
            self::Install => $actions->install($name),
            self::Activate => $actions->activate($name),
            self::Deactivate => $actions->deactivate($name, $reason),
            self::Update => $actions->update($name),
            self::Uninstall => $actions->uninstall($name),
        };
    }

    /**
     * The right a user needs to run the transition in the administration.
     */
    public function permission(): PermissionType
    {
        return match ($this) {
            self::Install, self::Update => PermissionType::PLUGIN_INSTALL,
            self::Activate, self::Deactivate => PermissionType::PLUGIN_ACTIVATE,
            self::Uninstall => PermissionType::PLUGIN_UNINSTALL,
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Install => 'Install a plugin from content/plugins: run its migrations and add its permissions',
            self::Activate => 'Activate an installed plugin',
            self::Deactivate => 'Deactivate an active plugin; its data is kept',
            self::Update => 'Update an installed plugin to the version of its files',
            self::Uninstall => 'Uninstall a plugin and remove its tables, settings, permissions and files',
        };
    }
}
