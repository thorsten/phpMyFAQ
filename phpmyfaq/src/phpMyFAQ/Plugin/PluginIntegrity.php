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
 * @copyright 2026 phpMyFAQ Team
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
            [$files, $violations] = $this->scan($root);
        } catch (PluginException $pluginException) {
            return [IntegrityViolation::tampered($pluginException->getMessage())];
        }

        $violations += $this->compare($manifest->files, $files, $violations);
        ksort($violations, SORT_STRING);

        return array_values($violations);
    }

    /**
     * @return array{array<string, SplFileInfo>, array<string, IntegrityViolation>} the regular
     *     files but plugin.json, and the entries that may not be there at all
     * @throws PluginException after PluginFileHashes::MAX_ENTRIES entries
     */
    private function scan(string $root): array
    {
        $files = [];
        $violations = [];
        foreach (PluginFileHashes::entries($root) as $relativePath => $entry) {
            if ($entry->isLink()) {
                $violations[$relativePath] = IntegrityViolation::tampered(sprintf(
                    'The entry "%s" is a symbolic link.',
                    $relativePath,
                ));
                continue;
            }

            if ($entry->isDir() || $relativePath === PluginManifest::FILE_NAME) {
                continue;
            }

            if (!$entry->isFile()) {
                $violations[$relativePath] = IntegrityViolation::tampered(sprintf(
                    'The entry "%s" is not a regular file.',
                    $relativePath,
                ));
                continue;
            }

            $files[$relativePath] = $entry;
        }

        return [$files, $violations];
    }

    /**
     * @param array<string, string> $listed relative path => "sha256:<hex>"
     * @param array<string, SplFileInfo> $files
     * @param array<string, IntegrityViolation> $found the entries refused already
     * @return array<string, IntegrityViolation>
     */
    private function compare(array $listed, array $files, array $found): array
    {
        $violations = [];
        foreach (array_diff_key($files, $listed) as $relativePath => $entry) {
            $violations[$relativePath] = IntegrityViolation::tampered(sprintf(
                'The file "%s" is not listed in plugin.json.',
                $relativePath,
            ));
        }

        $present = array_intersect_key($files, $listed);
        foreach (array_diff_key($listed, $files, $found) as $relativePath => $hash) {
            $violations[$relativePath] = IntegrityViolation::unavailable(sprintf(
                'The file "%s" is listed but missing.',
                $relativePath,
            ));
        }

        $bytes = array_sum(array_map(static fn(SplFileInfo $entry): int => (int) $entry->getSize(), $present));
        if ($bytes > PluginFileHashes::MAX_BYTES) {
            return [
                ...$violations,
                '' => IntegrityViolation::tampered(sprintf(
                    'The files of the plugin hold more than %d bytes together.',
                    PluginFileHashes::MAX_BYTES,
                )),
            ];
        }

        foreach ($present as $relativePath => $entry) {
            $violation = $this->hashViolation($relativePath, $entry, $listed[$relativePath]);
            if ($violation instanceof IntegrityViolation) {
                $violations[$relativePath] = $violation;
            }
        }

        return $violations;
    }

    private function hashViolation(string $relativePath, SplFileInfo $entry, string $expectedHash): ?IntegrityViolation
    {
        $actualHash = PluginFileHashes::of($entry->getPathname());
        if ($actualHash === null) {
            return IntegrityViolation::unavailable(sprintf('The file "%s" cannot be read.', $relativePath));
        }

        return hash_equals($expectedHash, $actualHash)
            ? null
            : IntegrityViolation::tampered(sprintf('The file "%s" does not match its hash.', $relativePath));
    }
}
