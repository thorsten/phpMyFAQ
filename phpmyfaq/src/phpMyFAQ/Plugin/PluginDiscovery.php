<?php

/**
 * Finds the plugin directories and reads their manifests.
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
 * @since     2026-07-14
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Throwable;

/**
 * Reads plugin.json of every directory in the plugin directory as data. It never includes a PHP
 * file: whether a plugin may run is decided by its state in faqplugins, not by its presence here.
 *
 * A symbolic link in the plugin directory is refused, and so are plugins whose names have the same
 * slug: the slug prefixes their settings, rights and routes, so neither of them may be installed.
 */
final readonly class PluginDiscovery
{
    public function __construct(
        private string $pluginDir,
    ) {
    }

    /**
     * @return array<string, PluginManifest|InvalidManifest|null> directory name => the manifest, why
     *     it is refused, or null when the directory has no plugin.json (a plugin of API v1)
     */
    public function manifests(): array
    {
        $manifests = [];
        foreach ($this->directories() as $directory) {
            $manifests[basename($directory)] = $this->manifestIn($directory);
        }

        ksort($manifests, SORT_STRING);

        return self::refuseSharedSlugs($manifests);
    }

    /**
     * @return list<string>
     */
    private function directories(): array
    {
        set_error_handler(static fn(): bool => true);

        try {
            $directories = glob(rtrim($this->pluginDir, characters: '/') . '/*', GLOB_ONLYDIR);
        } finally {
            restore_error_handler();
        }

        return $directories === false ? [] : array_values($directories);
    }

    private function manifestIn(string $directory): PluginManifest|InvalidManifest|null
    {
        if (is_link($directory)) {
            return new InvalidManifest(sprintf(
                'The plugin directory "%s" is a symbolic link; plugins are not loaded through links.',
                $directory,
            ));
        }

        $manifestFile = $directory . '/' . PluginManifest::FILE_NAME;
        if (!file_exists($manifestFile)) {
            return null;
        }

        try {
            return PluginManifest::fromFile($manifestFile);
        } catch (InvalidManifest $invalidManifest) {
            return $invalidManifest;
        } catch (Throwable $throwable) {
            // Core\Error turns a warning of the file system into an ErrorException
            return new InvalidManifest(sprintf(
                'Plugin manifest "%s" cannot be read: %s',
                $manifestFile,
                $throwable->getMessage(),
            ));
        }
    }

    /**
     * @param array<string, PluginManifest|InvalidManifest|null> $manifests
     * @return array<string, PluginManifest|InvalidManifest|null>
     */
    private static function refuseSharedSlugs(array $manifests): array
    {
        $namesBySlug = [];
        foreach ($manifests as $name => $manifest) {
            if (!$manifest instanceof PluginManifest) {
                continue;
            }

            $namesBySlug[$manifest->slug()][] = $name;
        }

        foreach ($namesBySlug as $slug => $names) {
            if (count($names) < 2) {
                continue;
            }

            foreach ($names as $name) {
                $manifests[$name] = new InvalidManifest(sprintf(
                    'Plugins %s share the identifier "%s" for their settings, rights and routes; rename all but one.',
                    implode(', ', $names),
                    $slug,
                ));
            }
        }

        return $manifests;
    }
}
