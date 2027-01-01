<?php

/**
 * Decides which lifecycle transitions the administration offers for a plugin.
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
 * A decision only: the lifecycle manager checks every transition again when it runs.
 */
final class OfferedTransitions
{
    /**
     * @return list<PluginTransition> in the order the buttons are shown
     */
    public static function of(PluginCatalogueEntry $entry): array
    {
        $transitions = match ($entry->status) {
            PluginStatus::Available => [PluginTransition::Install],
            PluginStatus::Active => [PluginTransition::Deactivate],
            PluginStatus::Installed, PluginStatus::Deactivated => [
                PluginTransition::Activate,
                PluginTransition::Uninstall,
            ],
            PluginStatus::MissingFiles => [PluginTransition::Uninstall],
            // Without a readable plugin.json nothing can run; a row that is left can be removed.
            PluginStatus::NeedsMigration, PluginStatus::Invalid => $entry->installed instanceof InstalledPlugin
                ? [PluginTransition::Uninstall]
                : [],
        };

        if (
            $entry->manifest instanceof PluginManifest
            && $entry->installed instanceof InstalledPlugin
            && version_compare($entry->manifest->version, $entry->installed->version, operator: '>')
        ) {
            array_unshift($transitions, PluginTransition::Update);
        }

        return $transitions;
    }

    public static function hasSettingsPage(PluginCatalogueEntry $entry): bool
    {
        return (
            $entry->status === PluginStatus::Active
            && $entry->manifest instanceof PluginManifest
            && $entry->manifest->declares(PluginCapability::Settings)
        );
    }
}
