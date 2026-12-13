<?php

/**
 * Integrity check of the manifest, the entry file and the files listed in plugin.json.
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

/**
 * Stands in until the checksum verification of plugin packages replaces it in services.php.
 *
 * It asks that plugin.json and the entry file exist, and compares every file listed in "files"
 * with its SHA-256 hash. The plugin directory, the two required files and every listed file must
 * be real files or directories (no symbolic link) inside the plugin directory. Files that
 * plugin.json does not list are not looked at here; PluginLoader never includes them when the
 * manifest lists files.
 *
 * A missing or unreadable file (and a missing plugin directory, or something else than a file
 * where a file is expected) is only unavailable: a deploy in progress or a network file system
 * can cause it. A file whose bytes differ, a symbolic link and a file outside the plugin directory
 * are tampering.
 *
 * Core\Error turns every PHP warning into an ErrorException, so the checks run under an error
 * handler that swallows warnings: a broken or hostile directory yields a violation.
 */
final readonly class ManifestPresenceCheck implements PluginIntegrityCheck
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
        $required = [PluginManifest::FILE_NAME, basename($manifest->entryFile())];
        foreach ($required as $relativePath) {
            $violation = $this->fileViolation($realDirectory, $directory . '/' . $relativePath, $relativePath);
            if ($violation !== null) {
                $violations[$violation->description] = $violation;
            }
        }

        foreach ($manifest->files as $relativePath => $expectedHash) {
            $file = $directory . '/' . $relativePath;
            $violation = $this->fileViolation($realDirectory, $file, $relativePath) ?? $this->hashViolation(
                $file,
                $relativePath,
                $expectedHash,
            );
            if ($violation !== null) {
                $violations[$violation->description] = $violation;
            }
        }

        return array_values($violations);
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

    private function hashViolation(string $file, string $relativePath, string $expectedHash): ?IntegrityViolation
    {
        $actualHash = is_readable($file) ? hash_file('sha256', $file) : false;
        if ($actualHash === false) {
            return IntegrityViolation::unavailable($relativePath . ' cannot be read');
        }

        return hash_equals($expectedHash, 'sha256:' . $actualHash)
            ? null
            : IntegrityViolation::tampered($relativePath . ' was modified');
    }
}
