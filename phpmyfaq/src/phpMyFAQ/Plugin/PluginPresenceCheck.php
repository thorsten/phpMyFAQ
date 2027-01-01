<?php

/**
 * The integrity check a request makes before it loads an active plugin.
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

/**
 * Asks that the plugin directory, plugin.json and the entry file exist as a directory and regular
 * files inside it, with no symbolic link among them. It hashes nothing and does not walk the
 * directory, so it is cheap enough for every request: the stored manifest hash already covers
 * plugin.json and the entry file, and PluginLoader hashes every file against the "files" block of
 * plugin.json right before it includes it (IncludablePluginFile). The full walk, which also finds
 * files that plugin.json does not list, is PluginIntegrity and runs in lifecycle operations.
 *
 * A missing plugin directory, a missing file, or something else than a file where a file is
 * expected is only unavailable: a deploy in progress or a network file system can cause it. A
 * symbolic link and a file outside the plugin directory are tampering.
 *
 * Core\Error turns every PHP warning into an ErrorException, so the checks run under an error
 * handler that swallows warnings: a broken or hostile directory yields a violation.
 */
final readonly class PluginPresenceCheck implements PluginIntegrityCheck
{
    public function verify(PluginManifest $manifest): IntegrityResult
    {
        set_error_handler(static fn(): bool => true);

        try {
            $violations = $this->violations($manifest);
        } finally {
            restore_error_handler();
        }

        return IntegrityResult::of(...$violations);
    }

    /**
     * @return list<IntegrityViolation>
     */
    private function violations(PluginManifest $manifest): array
    {
        $directory = $manifest->directory;
        if (is_link($directory)) {
            return [IntegrityViolation::tampered('the plugin directory is a symbolic link')];
        }

        $realDirectory = is_dir($directory) ? realpath($directory) : false;
        if ($realDirectory === false) {
            return [IntegrityViolation::unavailable('the plugin directory is missing')];
        }

        $violations = [];
        foreach ([PluginManifest::FILE_NAME, basename($manifest->entryFile())] as $relativePath) {
            $violation = $this->fileViolation($realDirectory, $directory . '/' . $relativePath, $relativePath);
            if ($violation !== null) {
                $violations[] = $violation;
            }
        }

        return $violations;
    }

    private function fileViolation(string $realDirectory, string $file, string $relativePath): ?IntegrityViolation
    {
        if (is_link($file)) {
            return IntegrityViolation::tampered($relativePath . ' is a symbolic link');
        }

        if (!file_exists($file)) {
            return IntegrityViolation::unavailable($relativePath . ' is missing');
        }

        if (!is_file($file)) {
            return IntegrityViolation::unavailable($relativePath . ' is not a regular file');
        }

        $realFile = realpath($file);
        if ($realFile === false || !str_starts_with($realFile, $realDirectory . DIRECTORY_SEPARATOR)) {
            return IntegrityViolation::tampered($relativePath . ' lies outside the plugin directory');
        }

        return null;
    }
}
