<?php

/**
 * Computes the SHA-256 hash of every file in a plugin directory.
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

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * The canonical "files" block of plugin.json: every regular file below the plugin directory except
 * its plugin.json, hidden files included, keyed by the relative path with "/" separators.
 *
 * The walk never follows a symbolic link and never opens anything but a regular file, so a FIFO or
 * a device cannot block or feed it. It stops after MAX_ENTRIES entries and before it would hash
 * more than MAX_BYTES; files are hashed as a stream, never read into memory as a whole.
 */
final class PluginFileHashes
{
    public const string PREFIX = 'sha256:';

    /** Files and directories below a plugin directory; a plugin with more is refused. */
    public const int MAX_ENTRIES = 5_000;

    /** The bytes of all files of a plugin together (64 MiB); a plugin with more is refused. */
    public const int MAX_BYTES = 67_108_864;

    /**
     * @return array<string, string> relative path with "/" separators => "sha256:<hex>", sorted by path
     * @throws PluginException if the directory is missing, is or contains a symbolic link or a file
     *     that is not a regular file, exceeds a limit or cannot be read
     */
    public static function compute(string $directory): array
    {
        // Core\Error turns every warning into an ErrorException: a failing call returns false instead
        set_error_handler(static fn(): bool => true);

        try {
            return self::hashesBelow(self::root($directory));
        } catch (PluginException $pluginException) {
            throw $pluginException;
        } catch (Throwable $throwable) {
            throw new PluginException(
                sprintf('The plugin directory "%s" cannot be read: %s', $directory, $throwable->getMessage()),
                previous: $throwable,
            );
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Every entry below the root, directories included. A linked directory is yielded but not
     * entered. Callers run it under an error handler that does not throw.
     *
     * @return iterable<string, SplFileInfo> relative path with "/" separators => entry
     * @throws PluginException after MAX_ENTRIES entries
     */
    public static function entries(string $root): iterable
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        $count = 0;
        foreach ($iterator as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }

            if (++$count > self::MAX_ENTRIES) {
                throw new PluginException(sprintf(
                    'The plugin directory "%s" holds more than %d files and directories.',
                    $root,
                    self::MAX_ENTRIES,
                ));
            }

            yield self::relativePath($root, $entry) => $entry;
        }
    }

    /**
     * "sha256:<hex>" of a regular file, or null when it is no regular file or cannot be read.
     */
    public static function of(string $file): ?string
    {
        set_error_handler(static fn(): bool => true);

        try {
            $hash = is_file($file) && is_readable($file) ? hash_file('sha256', $file) : false;
        } finally {
            restore_error_handler();
        }

        return $hash === false ? null : self::PREFIX . $hash;
    }

    /**
     * @throws PluginException
     */
    private static function root(string $directory): string
    {
        $directory = rtrim($directory, characters: '/' . DIRECTORY_SEPARATOR);
        if (is_link($directory)) {
            throw new PluginException(sprintf(
                'The plugin directory "%s" is a symbolic link. Name the real directory.',
                $directory,
            ));
        }

        $root = is_dir($directory) ? realpath($directory) : false;
        if ($root === false) {
            throw new PluginException(sprintf('The plugin directory "%s" does not exist.', $directory));
        }

        return $root;
    }

    /**
     * @return array<string, string>
     * @throws PluginException
     */
    private static function hashesBelow(string $root): array
    {
        $hashes = [];
        $bytes = 0;
        foreach (self::entries($root) as $relativePath => $entry) {
            if ($entry->isLink()) {
                throw new PluginException(sprintf(
                    'The plugin directory contains the symbolic link "%s". Replace it with a real file or directory.',
                    $relativePath,
                ));
            }

            if ($entry->isDir() || $relativePath === PluginManifest::FILE_NAME) {
                continue;
            }

            if (!$entry->isFile()) {
                throw new PluginException(sprintf('"%s" is not a regular file. Remove it.', $relativePath));
            }

            $bytes += (int) $entry->getSize();
            if ($bytes > self::MAX_BYTES) {
                throw new PluginException(sprintf(
                    'The files of the plugin hold more than %d bytes together.',
                    self::MAX_BYTES,
                ));
            }

            $hashes[$relativePath] = self::of($entry->getPathname()) ?? throw new PluginException(sprintf(
                '"%s" cannot be read.',
                $relativePath,
            ));
        }

        ksort($hashes, SORT_STRING);

        return $hashes;
    }

    private static function relativePath(string $root, SplFileInfo $entry): string
    {
        $relativePath = substr($entry->getPathname(), strlen($root) + 1);

        return DIRECTORY_SEPARATOR === '/'
            ? $relativePath
            : str_replace(DIRECTORY_SEPARATOR, replace: '/', subject: $relativePath);
    }
}
