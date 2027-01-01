<?php

/**
 * Lists the plugins in the plugin directory together with their installation state.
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

final readonly class PluginCatalogue
{
    public function __construct(
        private PluginDiscovery $discovery,
        private PluginRepository $repository,
    ) {
    }

    /**
     * @return list<PluginCatalogueEntry> sorted by name; reads plugin.json files only, no plugin code
     */
    public function entries(): array
    {
        $installedPlugins = [];
        foreach ($this->repository->all() as $installed) {
            $installedPlugins[$installed->name] = $installed;
        }

        $entries = [];
        foreach ($this->discovery->manifests() as $directoryName => $manifest) {
            $name = (string) $directoryName;
            $installed = $installedPlugins[$name] ?? null;
            unset($installedPlugins[$name]);

            $entries[$name] = match (true) {
                $manifest === null => new PluginCatalogueEntry(
                    $name,
                    PluginStatus::NeedsMigration,
                    installed: $installed,
                ),
                $manifest instanceof InvalidManifest => new PluginCatalogueEntry(
                    $name,
                    PluginStatus::Invalid,
                    installed: $installed,
                    problem: $manifest->getMessage(),
                ),
                !$installed instanceof InstalledPlugin => new PluginCatalogueEntry(
                    $name,
                    PluginStatus::Available,
                    $manifest,
                ),
                default => new PluginCatalogueEntry(
                    $name,
                    self::statusOf($installed->state),
                    $manifest,
                    $installed,
                    $installed->deactivationReason,
                ),
            };
        }

        foreach ($installedPlugins as $name => $installed) {
            $entries[(string) $name] = new PluginCatalogueEntry(
                (string) $name,
                PluginStatus::MissingFiles,
                installed: $installed,
            );
        }

        ksort($entries, SORT_STRING);

        return array_values($entries);
    }

    private static function statusOf(PluginState $state): PluginStatus
    {
        return match ($state) {
            PluginState::Installed => PluginStatus::Installed,
            PluginState::Active => PluginStatus::Active,
            PluginState::Deactivated => PluginStatus::Deactivated,
        };
    }
}
