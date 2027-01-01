<?php

/**
 * The stylesheets and scripts of the active plugins, as the layout templates include them.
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

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The stylesheets and scripts of the active plugins, as the layout templates include them. Each
 * path is resolved again against the plugin directory; one that no longer exists, is a symlink,
 * leaves the plugin directory, has the wrong extension, is a path the asset route would not serve, or holds a character that could break out
 * of an HTML attribute or a URL path is left out and logged.
 */
final class PluginAssets
{
    /**
     * @param array<string, PluginRegistrations> $registrations
     * @return list<string> paths relative to the web root
     */
    public static function stylesheets(array $registrations, ?LoggerInterface $logger = null): array
    {
        return self::collect(
            $registrations,
            $logger,
            '.css',
            static fn(PluginRegistrations $r): array => $r->stylesheets,
        );
    }

    /**
     * @param array<string, PluginRegistrations> $registrations
     * @return list<string> paths relative to the web root
     */
    public static function scripts(array $registrations, ?LoggerInterface $logger = null): array
    {
        return self::collect($registrations, $logger, '.js', static fn(PluginRegistrations $r): array => $r->scripts);
    }

    /**
     * @param array<string, PluginRegistrations> $registrations
     * @param callable(PluginRegistrations): list<string> $select
     * @return list<string>
     */
    private static function collect(
        array $registrations,
        ?LoggerInterface $logger,
        string $extension,
        callable $select,
    ): array {
        $resources = new PluginResourcePaths($logger ?? new NullLogger());
        $paths = [];
        foreach ($registrations as $registration) {
            foreach ($select($registration) as $stored) {
                $relative = $resources->file($registration->manifest, $stored, $extension);
                if ($relative !== null && PluginAssetPath::contentTypeOf($relative) === null) {
                    $resources->refuse($registration->manifest, $stored, 'the asset route would never serve this path');
                    continue;
                }

                if ($relative !== null) {
                    $paths[] = self::webPath($registration->manifest, $relative);
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * The one place that builds the web path of an asset.
     *
     * @param string $relativePath relative to the plugin directory, checked at use time
     */
    private static function webPath(PluginManifest $manifest, string $relativePath): string
    {
        // content/plugins/ is closed to the web: PluginAssetController serves the file.
        return PluginAssetPath::of($manifest->slug(), $relativePath);
    }
}
