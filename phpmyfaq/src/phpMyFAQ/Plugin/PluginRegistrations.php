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
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Closure;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Setup\Migration\MigrationInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class PluginRegistrations
{
    /**
     * @param list<MigrationInterface> $migrations in the order they have to run
     * @param list<PluginSetting> $settings
     * @param list<PluginPermission> $permissions
     * @param list<EventSubscriberInterface> $subscribers
     * @param array<string, list<string>> $controllerDirectories RouteContext value => absolute directories
     * @param array<string, Closure> $services full service id ("plugin.<slug>.<id>") => factory
     * @param list<string> $templatePaths absolute directories
     * @param list<string> $stylesheets paths relative to the plugin directory, with "/" separators
     * @param list<string> $scripts paths relative to the plugin directory, with "/" separators
     * @param list<string> $translationDirectories absolute directories
     * @param list<AdminNavigationEntry> $adminNavigation
     * @param list<Command> $commands
     * @param list<ScheduledTaskInterface> $scheduledTasks
     */
    /* @mago-expect lint:excessive-parameter-list - one immutable snapshot of everything a plugin registered */
    public function __construct(
        public PluginManifest $manifest,
        public array $migrations = [],
        public array $settings = [],
        public array $permissions = [],
        public array $subscribers = [],
        public array $controllerDirectories = [],
        public array $services = [],
        public array $templatePaths = [],
        public array $stylesheets = [],
        public array $scripts = [],
        public array $translationDirectories = [],
        public array $adminNavigation = [],
        public array $commands = [],
        public array $scheduledTasks = [],
    ) {
    }
}
