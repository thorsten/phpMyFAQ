<?php

/**
 * Scans a directory tree for paths the current process cannot write to.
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
 * @since     2026-08-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Setup;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;

final class WritablePathScanner
{
    /**
     * Returns all paths inside the given directory the current process cannot
     * write to. Paths inside the excluded directory are skipped.
     *
     * @return string[]
     */
    public static function getNonWritablePaths(string $directory, string $excludedDirectory): array
    {
        $nonWritablePaths = [];

        // Both sides of the prefix check below must be resolved the same way: the
        // scanned directory may itself sit behind a symlink (macOS /var -> /private/var,
        // hosting setups linking the document root), in which case comparing a resolved
        // exclusion against unresolved item paths would never match.
        $realDirectory = realpath($directory);
        if ($realDirectory === false) {
            $realDirectory = $directory;
        }

        // PHP's own message does not reliably name the directory, so fail with a
        // message the caller can show to the user.
        if (!is_dir($realDirectory)) {
            throw new UnexpectedValueException(sprintf('The directory %s does not exist.', $realDirectory));
        }

        $realExcludedDirectory = realpath($excludedDirectory);

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $realDirectory,
                FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME,
            ),
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );

        foreach ($items as $path) {
            $path = (string) $path;

            if ($realExcludedDirectory !== false && str_starts_with($path, $realExcludedDirectory)) {
                continue;
            }

            if (!is_writable($path)) {
                $nonWritablePaths[] = $path;
            }
        }

        return $nonWritablePaths;
    }

    /**
     * Formats a list of paths for an error message, truncated to the first
     * five entries.
     *
     * @param string[] $paths
     */
    public static function formatPathList(array $paths): string
    {
        $additionalPathCount = count($paths) - 5;

        return (
            implode(', ', array_slice($paths, offset: 0, length: 5))
            . ($additionalPathCount > 0 ? sprintf(' and %d more', $additionalPathCount) : '')
        );
    }
}
