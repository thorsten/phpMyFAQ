<?php

/**
 * The five transitions of a plugin.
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
 * What the console and the administration call. PluginLifecycleManager carries the transitions
 * out; a decorator can record them without knowing how they work.
 */
interface PluginLifecycleActions
{
    public function install(string $name): LifecycleOutcome;

    public function activate(string $name): LifecycleOutcome;

    /**
     * @param string $reason stored with the plugin and shown to administrators
     */
    public function deactivate(string $name, string $reason = ''): LifecycleOutcome;

    public function update(string $name): LifecycleOutcome;

    public function uninstall(string $name): LifecycleOutcome;
}
