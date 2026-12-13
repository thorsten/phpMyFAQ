<?php

/**
 * The web path under which the asset controller serves a file of a plugin.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

final class PluginAssetPath
{
    /**
     * @param string $slug         PluginManifest::slug()
     * @param string $relativePath path of the file inside the plugin directory, as listed in plugin.json
     * @return string path relative to the installation root, without a leading slash
     */
    public static function of(string $slug, string $relativePath): string
    {
        $segments = array_map(rawurlencode(...), explode('/', ltrim($relativePath, characters: '/')));

        return 'plugin/' . rawurlencode($slug) . '/assets/' . implode('/', $segments);
    }
}
