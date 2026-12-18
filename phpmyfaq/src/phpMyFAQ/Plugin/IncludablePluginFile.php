<?php

/**
 * Decides whether a file of a plugin may be included: listed in plugin.json with the hash it has now.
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

use Throwable;

/**
 * The stored manifest hash vouches for plugin.json, and plugin.json vouches for every other file
 * through its "files" block. A file is included only when it is listed there, is a regular file
 * inside the plugin directory, no step of its path is a symbolic link, and its SHA-256 equals the
 * listed one. resolve() hashes the file every time it is asked, right before the caller includes
 * it; PHP has no way to include exactly the bytes that were hashed without eval(), so a file
 * replaced between the hash and the include is not caught.
 *
 * currentHash() serves the loader's check for code that changed after it was included. It hashes a
 * file once per file state (device, inode, size, modification and change time) and process, so a
 * long-running worker does not hash every included file in every request. A changed file gets a
 * new change time, which the owner of the file cannot set back; a file changed in the last two
 * seconds is not remembered at all, because stat() has whole seconds. Residue: on Windows stat()
 * reports no inode, and with clock skew between a file server and this host the two-second rule
 * may not hold; there the stale-code check can miss a change (an include always hashes anew). The
 * record outlives
 * PluginLoader::reset() like the loader's record of included files does.
 *
 * Core\Error turns every PHP warning into an ErrorException, so the checks run under an error
 * handler that swallows warnings, and nothing here throws.
 */
final class IncludablePluginFile
{
    /** @var array<string, array{string, string}> real path => [file state, "sha256:<hex>"] */
    private static array $hashes = [];

    /**
     * @param string $realDirectory the real path of the plugin directory
     * @param string $relativePath with "/" separators
     * @return string|ExcludedFile the real path of the file, or why it may not be included
     */
    public static function resolve(
        PluginManifest $manifest,
        string $realDirectory,
        string $relativePath,
    ): string|ExcludedFile {
        set_error_handler(static fn(): bool => true);

        try {
            return self::check($manifest, $realDirectory, $relativePath);
        } catch (Throwable $throwable) {
            return ExcludedFile::unavailable('cannot be checked: ' . $throwable->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The real path of a listed file and its listed hash, after every check but the hash: listed,
     * no symbolic link on the way, a regular file inside the plugin directory. A caller that reads
     * the file compares the hash of the bytes it read (PluginTemplateLoader).
     *
     * @return array{string, string}|ExcludedFile [real path, "sha256:<hex>" as listed], or why not
     */
    public static function locate(
        PluginManifest $manifest,
        string $realDirectory,
        string $relativePath,
    ): array|ExcludedFile {
        set_error_handler(static fn(): bool => true);

        try {
            return self::listedFile($manifest, $realDirectory, $relativePath);
        } catch (Throwable $throwable) {
            return ExcludedFile::unavailable('cannot be checked: ' . $throwable->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The hash of a file as it is now, "" when it cannot be read.
     */
    public static function currentHash(string $realFile): string
    {
        set_error_handler(static fn(): bool => true);

        try {
            $state = self::stateOf($realFile);
            [$knownState, $knownHash] = self::$hashes[$realFile] ?? ['', ''];
            if ($state !== '' && $state === $knownState) {
                return $knownHash;
            }

            return self::hashAndRemember($realFile, $state) ?? '';
        } finally {
            restore_error_handler();
        }
    }

    private static function check(
        PluginManifest $manifest,
        string $realDirectory,
        string $relativePath,
    ): string|ExcludedFile {
        $listed = self::listedFile($manifest, $realDirectory, $relativePath);
        if ($listed instanceof ExcludedFile) {
            return $listed;
        }

        [$realFile, $expectedHash] = $listed;
        $actualHash = self::hashAndRemember($realFile, self::stateOf($realFile));

        return match (true) {
            $actualHash === null => ExcludedFile::unavailable('cannot be read'),
            !hash_equals($expectedHash, $actualHash) => ExcludedFile::tampered(
                'does not match its hash in plugin.json',
            ),
            default => $realFile,
        };
    }

    /**
     * @return array{string, string}|ExcludedFile
     */
    private static function listedFile(
        PluginManifest $manifest,
        string $realDirectory,
        string $relativePath,
    ): array|ExcludedFile {
        $file =
            $realDirectory
            . DIRECTORY_SEPARATOR
            . str_replace('/', replace: DIRECTORY_SEPARATOR, subject: $relativePath);
        $expectedHash = $manifest->files[$relativePath] ?? null;
        if ($expectedHash === null) {
            return self::unlisted($manifest, $file, $relativePath);
        }

        $excluded = self::linkOnTheWay($realDirectory, $relativePath) ?? match (true) {
            !file_exists($file) => ExcludedFile::unavailable('is missing'),
            !is_file($file) => ExcludedFile::unavailable('is not a regular file'),
            default => null,
        };
        if ($excluded instanceof ExcludedFile) {
            return $excluded;
        }

        $realFile = realpath($file);
        if ($realFile === false || !str_starts_with($realFile, $realDirectory . DIRECTORY_SEPARATOR)) {
            return ExcludedFile::tampered('lies outside the plugin directory');
        }

        return [$realFile, $expectedHash];
    }

    /**
     * Nothing there is no violation. A file there is tampering, unless plugin.json lists a path
     * that differs only in case: on a case-insensitive file system that is the listed file under a
     * misspelled class or template name, a mistake of the plugin and no attack. It is not loaded
     * either way.
     */
    private static function unlisted(PluginManifest $manifest, string $file, string $relativePath): ExcludedFile
    {
        if (!file_exists($file) && !is_link($file)) {
            return ExcludedFile::absent();
        }

        $listedSpelling = array_find(
            array_keys($manifest->files),
            static fn(string $listed): bool => strcasecmp($listed, $relativePath) === 0,
        );

        return $listedSpelling === null
            ? ExcludedFile::tampered('is not listed in the "files" of plugin.json')
            : ExcludedFile::misspelled(sprintf(
                'is not listed in plugin.json, which lists "%s"; the spelling differs only in case',
                $listedSpelling,
            ));
    }

    /**
     * A symbolic link anywhere on the path, also one that points into the plugin directory.
     */
    private static function linkOnTheWay(string $realDirectory, string $relativePath): ?ExcludedFile
    {
        $path = $realDirectory;
        foreach (explode('/', $relativePath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return ExcludedFile::tampered('is no plain path inside the plugin directory');
            }

            $path .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($path)) {
                return ExcludedFile::tampered('is a symbolic link or lies behind one');
            }
        }

        return null;
    }

    /**
     * Takes the state before hashing: a file that changes while it is hashed has another state
     * afterwards, so the remembered hash is never used for it.
     */
    private static function hashAndRemember(string $realFile, string $state): ?string
    {
        $hash = PluginFileHashes::of($realFile);
        if ($hash !== null && $state !== '') {
            self::$hashes[$realFile] = [$state, $hash];
        }

        return $hash;
    }

    /**
     * "" when the file cannot be stat'ed or changed in the last two seconds: stat() times have whole
     * seconds, so a rewrite of the same size in the second of the hash would keep the state. A file
     * whose change time is older can only get a newer one, which its owner cannot set back.
     */
    private static function stateOf(string $file): string
    {
        clearstatcache(true, $file);
        $stat = stat($file);
        if ($stat === false || $stat['ctime'] >= (time() - 1)) {
            return '';
        }

        return implode(':', [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']]);
    }
}
