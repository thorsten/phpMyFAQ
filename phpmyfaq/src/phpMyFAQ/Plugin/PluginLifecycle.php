<?php

/**
 * The optional lifecycle hooks of a plugin.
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
 * Implemented by the entry class of a plugin that has work to do when it is installed, activated,
 * deactivated, updated or uninstalled. A hook that throws stops the transition; nothing is rolled
 * back, so a hook has to be safe to run again.
 */
interface PluginLifecycle
{
    /** Runs once, after the plugin's migrations and permissions were added and before it is recorded. */
    public function install(PluginContext $context): void;

    /** Runs before the plugin is switched on. */
    public function activate(PluginContext $context): void;

    /** Runs after the plugin was switched off. */
    public function deactivate(PluginContext $context): void;

    /** Runs after the new migrations of a newer plugin version ran. */
    public function update(PluginContext $context, string $fromVersion): void;

    /** Runs before the plugin's tables, settings and permissions are removed. */
    public function uninstall(PluginContext $context): void;
}
