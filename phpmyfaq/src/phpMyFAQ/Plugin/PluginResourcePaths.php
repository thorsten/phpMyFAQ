<?php

/**
 * Resolves what a plugin registered again at the moment it is used.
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
use Throwable;

/**
 * The registrar validates the paths of a plugin once, when register() runs. The directory can
 * change afterwards (a deleted file, a symlink put in its place), and the registered objects are
 * plugin-owned. Every consumer therefore resolves a path again against the manifest directory
 * right before it uses it, and skips, with a log entry, what no longer passes.
 */
final readonly class PluginResourcePaths
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, PluginRegistrations> $registrations
     * @return array<string, PluginRegistrations> the registrations, without a plugin whose slug an earlier one owns
     */
    public function ownersOfTheirSlug(array $registrations): array
    {
        $owners = [];
        $owned = [];
        foreach ($registrations as $name => $registration) {
            $slug = $registration->manifest->slug();
            if (array_key_exists($slug, $owned)) {
                $this->refuse(
                    $registration->manifest,
                    $slug,
                    sprintf('its slug is already used by plugin "%s"', $owned[$slug]),
                );
                continue;
            }

            $owned[$slug] = $registration->manifest->name;
            $owners[$name] = $registration;
        }

        return $owners;
    }

    /**
     * @param string $stored a directory as the registrar stored it: absolute, or relative to the plugin directory
     * @return string|null the real, absolute directory, or null when it is gone, a symlink or outside the plugin
     */
    public function directory(PluginManifest $manifest, string $stored): ?string
    {
        try {
            return $this->paths($manifest)->directory('use', $this->relative($manifest, $stored));
        } catch (Throwable $throwable) {
            $this->refuse($manifest, $stored, $throwable->getMessage());

            return null;
        }
    }

    /**
     * @param string $extension the required ending, such as ".css"
     * @return string|null the path relative to the plugin directory, or null when it must not be emitted
     */
    public function file(PluginManifest $manifest, string $stored, string $extension): ?string
    {
        try {
            $relative = $this->paths($manifest)->file('use', $this->relative($manifest, $stored), $extension);
        } catch (Throwable $throwable) {
            $this->refuse($manifest, $stored, $throwable->getMessage());

            return null;
        }

        // The path ends up in an HTML attribute and in a URL path: nothing beyond a plain file name
        if (preg_match('/^[A-Za-z0-9_.-]+(?:\/[A-Za-z0-9_.-]+)*$/D', $relative) !== 1) {
            $this->refuse(
                $manifest,
                $stored,
                'the path holds a character other than letters, digits, "_", "-", "." and "/"',
            );

            return null;
        }

        return $relative;
    }

    public function refuse(PluginManifest $manifest, string $path, string $reason): void
    {
        $this->logger->warning(sprintf('Plugin "%s" resource "%s" was skipped: %s', $manifest->name, $path, $reason), [
            'plugin' => $manifest->name,
            'path' => $path,
        ]);
    }

    private function paths(PluginManifest $manifest): PluginPaths
    {
        return new PluginPaths($manifest->name, $manifest->directory);
    }

    /**
     * @throws PluginException when the stored absolute path is not below the plugin directory
     */
    private function relative(PluginManifest $manifest, string $stored): string
    {
        if (!str_starts_with($stored, '/') && preg_match('~^[A-Za-z]:[\\\\/]~', $stored) !== 1) {
            return $stored;
        }

        set_error_handler(static fn(): bool => true);
        try {
            $real = realpath($manifest->directory);
        } finally {
            restore_error_handler();
        }

        $prefix = (string) $real . DIRECTORY_SEPARATOR;
        if ($real === false || !str_starts_with($stored, $prefix)) {
            throw new PluginException('the path is not below the plugin directory');
        }

        return str_replace(DIRECTORY_SEPARATOR, replace: '/', subject: substr($stored, strlen($prefix)));
    }
}
