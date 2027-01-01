<?php

/**
 * The plugin root directory as the lifecycle manager sees it.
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

use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Reads the manifest of a plugin and removes its directory. Only a valid plugin name ever becomes a
 * path, and only a real directory directly below the plugin root is ever deleted.
 */
final readonly class PluginDirectory
{
    public function __construct(
        private string $pluginDirectory,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * @return PluginManifest|string the manifest, or why there is none
     */
    public function manifest(string $name): PluginManifest|string
    {
        if (preg_match(PluginManifest::NAME_PATTERN, $name) !== 1) {
            return sprintf('"%s" is not a valid plugin name.', $name);
        }

        try {
            return PluginManifest::fromFile($this->pathOf($name) . '/' . PluginManifest::FILE_NAME);
        } catch (Throwable $throwable) {
            return $throwable->getMessage();
        }
    }

    /**
     * Deletes the directory of the plugin without following symbolic links. A directory that is a
     * link itself, or that does not resolve to <plugin root>/<name>, is left alone.
     *
     * @return string|null why the directory was not removed, or null when it is gone
     */
    public function remove(string $name): ?string
    {
        if (preg_match(PluginManifest::NAME_PATTERN, $name) !== 1) {
            return sprintf('"%s" is not a valid plugin name; no directory was removed.', $name);
        }

        $path = $this->pathOf($name);
        set_error_handler(static fn(): bool => true);

        try {
            $isLink = is_link($path);
            // On a case-insensitive file system file_exists("Faqtools") is true for "FaqTools":
            // only an entry of exactly this name in the plugin root counts
            $rootExists = is_dir($this->pluginDirectory);
            $rootUncheckable = !$rootExists && !$this->nearestDirectoryIsSearchable($this->pluginDirectory);
            $entries = $rootExists ? scandir($this->pluginDirectory) : [];
            $exists = is_array($entries) && in_array($name, $entries, strict: true);
            $realRoot = realpath($this->pluginDirectory);
            $realPath = $exists && !$isLink ? realpath($path) : false;
        } finally {
            restore_error_handler();
        }

        if ($rootUncheckable) {
            return sprintf(
                'Whether the plugin directory "%s" exists cannot be checked: a directory above it may not be searched. Remove "%s" by hand.',
                $this->pluginDirectory,
                $name,
            );
        }

        if (!$rootExists) {
            // No plugin root, so no plugin directory: nothing is left to remove
            return null;
        }

        if (!is_array($entries)) {
            return sprintf(
                'The plugin directory "%s" cannot be read. Remove "%s" by hand.',
                $this->pluginDirectory,
                $name,
            );
        }

        if ($isLink) {
            return sprintf('"%s" is a symbolic link and was not followed. Remove it by hand.', $path);
        }

        if (!$exists) {
            return null;
        }

        if (
            $realRoot === false
            || $realPath === false
            || dirname($realPath) !== $realRoot
            || basename($realPath) !== $name
        ) {
            return sprintf(
                '"%s" does not resolve to a directory inside the plugin directory. Remove it by hand.',
                $path,
            );
        }

        try {
            $this->filesystem->remove($path);
        } catch (Throwable $throwable) {
            return sprintf('"%s" could not be removed: %s Remove it by hand.', $path, $throwable->getMessage());
        }

        return null;
    }

    /**
     * is_dir() is false both for a missing path and for one behind a directory without search
     * permission. Only when the nearest existing ancestor may be searched does false mean missing.
     */
    private function nearestDirectoryIsSearchable(string $path): bool
    {
        $ancestor = dirname($path);
        while (!is_dir($ancestor) && dirname($ancestor) !== $ancestor) {
            $ancestor = dirname($ancestor);
        }

        // Windows has no search permission bit; is_executable() is false for every directory there
        return DIRECTORY_SEPARATOR === '\\' || is_executable($ancestor);
    }

    private function pathOf(string $name): string
    {
        return rtrim($this->pluginDirectory, characters: '/') . '/' . $name;
    }
}
