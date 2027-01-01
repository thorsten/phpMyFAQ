<?php

/**
 * Verifies that a plugin directory holds exactly the files its manifest lists.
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

use SplFileInfo;
use Throwable;

/**
 * The full check that install, activate and update run before any code of the plugin: the "files"
 * block of plugin.json must not be empty, every file below the plugin directory (hidden ones too)
 * must be listed with its SHA-256 hash, and every listed file must be there with that hash. Only
 * plugin.json itself is left out; the stored manifest hash vouches for it. A symbolic link
 * anywhere in the tree (also one pointing into the plugin directory) and anything that is neither a
 * regular file nor a directory is refused; the walk never follows a link and never opens a FIFO, a
 * device or a socket. It stops at PluginFileHashes::MAX_ENTRIES entries and hashes nothing when the
 * listed files hold more than PluginFileHashes::MAX_BYTES.
 *
 * A file or directory that is missing or cannot be read now is unavailable; everything else is
 * tampering. The check walks the whole tree, so it runs in lifecycle operations, never per request.
 * Core\Error turns every PHP warning into an ErrorException, so it runs under an error handler that
 * swallows warnings, and it never throws.
 */
final class PluginIntegrity implements PluginIntegrityCheck
{
    public function verify(PluginManifest $manifest): IntegrityResult
    {
        set_error_handler(static fn(): bool => true);

        try {
            return IntegrityResult::of(...$this->violations($manifest));
        } catch (Throwable $throwable) {
            return IntegrityResult::of(IntegrityViolation::unavailable(sprintf(
                'The plugin directory cannot be read completely: %s',
                $throwable->getMessage(),
            )));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return list<IntegrityViolation>
     */
    private function violations(PluginManifest $manifest): array
    {
        $directory = rtrim($manifest->directory, characters: '/' . DIRECTORY_SEPARATOR);
        if (is_link($directory)) {
            return [IntegrityViolation::tampered('The plugin directory is a symbolic link.')];
        }

        $root = is_dir($directory) ? realpath($directory) : false;
        if ($root === false) {
            return [IntegrityViolation::unavailable('The plugin directory is missing.')];
        }

        if ($manifest->files === []) {
            return [IntegrityViolation::tampered(sprintf(
                'plugin.json lists no files. Run "php bin/console phpmyfaq:plugin:hash %s" and check what it lists.',
                $directory,
            ))];
        }

        try {
            [$files, $directories, $violations] = $this->scan($root);
        } catch (PluginException $pluginException) {
            return [IntegrityViolation::tampered($pluginException->getMessage())];
        }

        $violations += $this->unlisted($manifest->files, $files);
        $violations += $this->missing($manifest->files, $files, $directories, $violations);
        $violations += $this->changed($manifest->files, $files);
        ksort($violations, SORT_STRING);

        return array_values($violations);
    }

    /**
     * @return array{array<string, SplFileInfo>, array<string, bool>, array<string, IntegrityViolation>}
     *     the regular files but plugin.json; every directory (true when it could be entered); and the
     *     entries that may not be there at all or could not be read
     * @throws PluginException after PluginFileHashes::MAX_ENTRIES entries
     */
    private function scan(string $root): array
    {
        $files = [];
        $directories = [];
        $violations = [];
        foreach (PluginFileHashes::entries($root) as $relativePath => $entry) {
            // Below a directory that cannot be searched nothing can be examined: reported for it
            if (self::isBelowUnsearchable($relativePath, $directories)) {
                continue;
            }

            $violation = $this->entryViolation($relativePath, $entry);
            if ($violation instanceof IntegrityViolation) {
                $violations[$relativePath] = $violation;
            }

            if ($entry->isLink() || $relativePath === PluginManifest::FILE_NAME) {
                continue;
            }

            if ($entry->isDir()) {
                $directories[$relativePath] = $violation === null;
                continue;
            }

            if ($violation === null) {
                $files[$relativePath] = $entry;
            }
        }

        return [$files, $directories, $violations];
    }

    /**
     * @param array<string, bool> $directories relative path => whether it could be searched
     */
    private static function isBelowUnsearchable(string $relativePath, array $directories): bool
    {
        return array_any(
            array_keys(array_filter($directories, static fn(bool $searchable): bool => !$searchable)),
            static fn(string $directory): bool => str_starts_with($relativePath, $directory . '/'),
        );
    }

    /**
     * An entry that cannot even be lstat'ed is a permission problem, never tampering.
     */
    private function entryViolation(string $relativePath, SplFileInfo $entry): ?IntegrityViolation
    {
        if (lstat($entry->getPathname()) === false) {
            return IntegrityViolation::unavailable(sprintf('The entry "%s" cannot be read.', $relativePath));
        }

        return match (true) {
            $entry->isLink() => IntegrityViolation::tampered(sprintf(
                'The entry "%s" is a symbolic link.',
                $relativePath,
            )),
            $entry->isDir() => PluginFileHashes::isSearchableDirectory($entry)
                ? null
                : IntegrityViolation::unavailable(sprintf('The directory "%s" cannot be read.', $relativePath)),
            !$entry->isFile() => IntegrityViolation::tampered(sprintf(
                'The entry "%s" is not a regular file.',
                $relativePath,
            )),
            default => null,
        };
    }

    /**
     * @param array<string, string> $listed relative path => "sha256:<hex>"
     * @param array<string, SplFileInfo> $files
     * @return array<string, IntegrityViolation>
     */
    private function unlisted(array $listed, array $files): array
    {
        $violations = [];
        foreach (array_keys(array_diff_key($files, $listed)) as $relativePath) {
            $violations[$relativePath] = IntegrityViolation::tampered(sprintf(
                'The file "%s" is not listed in plugin.json.',
                $relativePath,
            ));
        }

        return $violations;
    }

    /**
     * A listed file the walk did not find is missing, unless a directory took its place (tampering)
     * or it lies in a directory that could not be read (reported for the directory).
     *
     * @param array<string, string> $listed
     * @param array<string, SplFileInfo> $files
     * @param array<string, bool> $directories
     * @param array<string, IntegrityViolation> $found the entries refused already
     * @return array<string, IntegrityViolation>
     */
    private function missing(array $listed, array $files, array $directories, array $found): array
    {
        $violations = [];
        foreach (array_keys(array_diff_key($listed, $files, $found)) as $relativePath) {
            if (array_key_exists($relativePath, $directories)) {
                $violations[$relativePath] = IntegrityViolation::tampered(sprintf(
                    'The file "%s" is listed, but it is a directory.',
                    $relativePath,
                ));
                continue;
            }

            $behindUnreadable = self::isBelowUnsearchable($relativePath, $directories);
            if (!$behindUnreadable) {
                $violations[$relativePath] = IntegrityViolation::unavailable(sprintf(
                    'The file "%s" is listed but missing.',
                    $relativePath,
                ));
            }
        }

        return $violations;
    }

    /**
     * Hashes the listed files that are there, each through a handle that follows no link, within
     * what is left of PluginFileHashes::MAX_BYTES.
     *
     * @param array<string, string> $listed
     * @param array<string, SplFileInfo> $files
     * @return array<string, IntegrityViolation>
     */
    private function changed(array $listed, array $files): array
    {
        $present = array_intersect_key($files, $listed);
        $bytes = array_sum(array_map(static fn(SplFileInfo $entry): int => (int) $entry->getSize(), $present));
        if ($bytes > PluginFileHashes::MAX_BYTES) {
            return ['' => IntegrityViolation::tampered(sprintf(
                'The files of the plugin hold more than %d bytes together.',
                PluginFileHashes::MAX_BYTES,
            ))];
        }

        $violations = [];
        $left = PluginFileHashes::MAX_BYTES;
        foreach ($present as $relativePath => $entry) {
            $violation = $this->hashViolation($relativePath, $entry->getPathname(), $listed[$relativePath], $left);
            if ($violation instanceof IntegrityViolation) {
                $violations[$relativePath] = $violation;
            }

            $left -= (int) $entry->getSize();
        }

        return $violations;
    }

    private function hashViolation(
        string $relativePath,
        string $file,
        string $expectedHash,
        int $left,
    ): ?IntegrityViolation {
        $actualHash = PluginFileHashes::ofPlainFile($file, max(0, $left));
        if ($actualHash instanceof ExcludedFile) {
            $description = sprintf('The file "%s" %s.', $relativePath, $actualHash->reason);

            return $actualHash->kind === IntegrityViolationKind::Tampered
                ? IntegrityViolation::tampered($description)
                : IntegrityViolation::unavailable($description);
        }

        return hash_equals($expectedHash, $actualHash)
            ? null
            : IntegrityViolation::tampered(sprintf('The file "%s" does not match its hash.', $relativePath));
    }
}
