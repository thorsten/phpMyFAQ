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
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Closure;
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

    /** The file type bits of stat()'s mode and two of their values. */
    private const int FILE_TYPE = 0o170_000;

    private const int SYMBOLIC_LINK = 0o120_000;

    private const int REGULAR_FILE = 0o100_000;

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
     * entered. A directory that cannot be opened is yielded and skipped, so the walk goes on with
     * the rest; callers tell it by isSearchableDirectory(). Callers run it under an error handler
     * that does not throw.
     *
     * @return iterable<string, SplFileInfo> relative path with "/" separators => entry
     * @throws PluginException after MAX_ENTRIES entries
     */
    public static function entries(string $root): iterable
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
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
     * "sha256:<hex>" of the regular file at this path, or why it is not hashed. The path must not
     * be a symbolic link and must hold at most $maxBytes; the file is hashed through one handle,
     * and only when the handle and the path still name the same regular file after it was opened,
     * so a link or a bigger file swapped in after a walk is neither followed nor read. What remains:
     * a FIFO swapped in between the first check and fopen() blocks the caller; PHP has no
     * O_NOFOLLOW or O_NONBLOCK for fopen().
     */
    public static function ofPlainFile(string $file, int $maxBytes): string|ExcludedFile
    {
        return self::throughHandle($file, $maxBytes, static function ($handle) use ($maxBytes): string|ExcludedFile {
            $context = hash_init('sha256');
            if (hash_update_stream($context, $handle, $maxBytes + 1) > $maxBytes) {
                return ExcludedFile::tampered(sprintf('holds more than the %d bytes left of the limit', $maxBytes));
            }

            return self::PREFIX . hash_final($context);
        });
    }

    /**
     * The bytes of the regular file at this path, read like ofPlainFile() hashes them: never
     * through a link, at most $maxBytes. A caller that compiles them checks their hash itself.
     * Residue, as for ofPlainFile(): a FIFO swapped in between the first lstat() and fopen() blocks
     * the caller, here the rendering of a plugin template.
     */
    public static function readPlainFile(string $file, int $maxBytes): string|ExcludedFile
    {
        return self::throughHandle($file, $maxBytes, static function ($handle) use ($maxBytes): string|ExcludedFile {
            $contents = stream_get_contents($handle, $maxBytes + 1);

            return match (true) {
                $contents === false => ExcludedFile::unavailable('cannot be read'),
                strlen($contents) > $maxBytes => ExcludedFile::tampered(sprintf(
                    'holds more than the %d bytes left of the limit',
                    $maxBytes,
                )),
                default => $contents,
            };
        });
    }

    /**
     * @param Closure(resource): (string|ExcludedFile) $use
     */
    private static function throughHandle(string $file, int $maxBytes, Closure $use): string|ExcludedFile
    {
        set_error_handler(static fn(): bool => true);

        try {
            return self::useHandle($file, $maxBytes, $use);
        } catch (Throwable $throwable) {
            return ExcludedFile::unavailable('cannot be read: ' . $throwable->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Whether the walk could enter the directory. Windows has no search permission bit.
     */
    public static function isSearchableDirectory(SplFileInfo $entry): bool
    {
        return $entry->isReadable() && (DIRECTORY_SEPARATOR === '\\' || $entry->isExecutable());
    }

    /**
     * @param Closure(resource): (string|ExcludedFile) $use
     */
    private static function useHandle(string $file, int $maxBytes, Closure $use): string|ExcludedFile
    {
        clearstatcache(true, $file);
        $before = lstat($file);
        if ($before === false) {
            return ExcludedFile::unavailable('is missing');
        }

        $refusal = self::refusalOf($before, $maxBytes);
        if ($refusal instanceof ExcludedFile) {
            return $refusal;
        }

        $handle = fopen($file, mode: 'rb');
        if ($handle === false) {
            return ExcludedFile::unavailable('cannot be read');
        }

        try {
            $opened = fstat($handle);
            clearstatcache(true, $file);
            $after = lstat($file);
            if ($opened === false || $after === false || !self::sameFile($before, $opened, $after)) {
                return ExcludedFile::tampered('was replaced while it was hashed');
            }

            return $use($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<int|string, int> $stat
     */
    private static function refusalOf(array $stat, int $maxBytes): ?ExcludedFile
    {
        return match (true) {
            ($stat['mode'] & self::FILE_TYPE) === self::SYMBOLIC_LINK => ExcludedFile::tampered('is a symbolic link'),
            ($stat['mode'] & self::FILE_TYPE) !== self::REGULAR_FILE => ExcludedFile::tampered('is not a regular file'),
            $stat['size'] > $maxBytes => ExcludedFile::tampered(sprintf(
                'holds more than the %d bytes left of the limit',
                $maxBytes,
            )),
            default => null,
        };
    }

    /**
     * @param array<int|string, int> $before
     * @param array<int|string, int> $opened
     * @param array<int|string, int> $after
     */
    private static function sameFile(array $before, array $opened, array $after): bool
    {
        return (
            ($after['mode'] & self::FILE_TYPE) === self::REGULAR_FILE
            && $before['dev'] === $opened['dev']
            && $before['ino'] === $opened['ino']
            && $after['dev'] === $opened['dev']
            && $after['ino'] === $opened['ino']
        );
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

            if ($entry->isDir() && !self::isSearchableDirectory($entry)) {
                throw new PluginException(sprintf('The directory "%s" cannot be read.', $relativePath));
            }

            if ($entry->isDir() || $relativePath === PluginManifest::FILE_NAME) {
                continue;
            }

            if (!$entry->isFile()) {
                throw new PluginException(sprintf('"%s" is not a regular file. Remove it.', $relativePath));
            }

            $budget = self::MAX_BYTES - $bytes;
            $bytes += (int) $entry->getSize();
            if ($bytes > self::MAX_BYTES) {
                throw new PluginException(sprintf(
                    'The files of the plugin hold more than %d bytes together.',
                    self::MAX_BYTES,
                ));
            }

            $hash = self::ofPlainFile($entry->getPathname(), $budget);
            if ($hash instanceof ExcludedFile) {
                throw new PluginException(sprintf('"%s" %s.', $relativePath, $hash->reason));
            }

            $hashes[$relativePath] = $hash;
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
