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
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

final class PluginAssetPath
{
    /** @var array<string, string> extension (lower case) => content type of the files the asset route serves */
    public const array CONTENT_TYPES = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'map' => 'application/json',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
    ];

    /** Segments of letters, digits, "_", "-" and "."; none empty, none starting with a dot. */
    private const string SERVED_PATH_PATTERN = '/^[A-Za-z0-9_-][A-Za-z0-9_.-]*(?:\/[A-Za-z0-9_-][A-Za-z0-9_.-]*)*$/D';

    /**
     * The one rule for what the asset route serves: a plain path and an allow-listed extension.
     * PluginAssetController answers with it, PluginAssets emits URLs only for paths that pass it.
     *
     * @return string|null the content type, or null when the route would never serve the path
     */
    public static function contentTypeOf(string $relativePath): ?string
    {
        if (preg_match(self::SERVED_PATH_PATTERN, $relativePath) !== 1) {
            return null;
        }

        return self::CONTENT_TYPES[strtolower(pathinfo($relativePath, PATHINFO_EXTENSION))] ?? null;
    }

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
