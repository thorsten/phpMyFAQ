<?php

/**
 * Installation-wide key that signs backup manifests.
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
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Backup;

final readonly class SigningKey
{
    public function __construct(
        public string $file,
    ) {
    }

    public function exists(): bool
    {
        return is_file($this->file);
    }

    public function load(): string
    {
        if (!$this->exists()) {
            throw BackupException::signingKeyMissing($this->file);
        }

        $content = file_get_contents($this->file);
        $hex = $content === false ? '' : trim($content);
        if (preg_match('/^[a-f0-9]{64}\z/', $hex) !== 1) {
            throw BackupException::signingKeyUnusable($this->file);
        }

        return (string) hex2bin($hex);
    }

    public function loadOrCreate(): string
    {
        if ($this->exists()) {
            return $this->load();
        }

        $directory = dirname($this->file);
        if (!is_dir($directory) && !mkdir($directory, permissions: 0o700, recursive: true) && !is_dir($directory)) {
            throw BackupException::signingKeyUnusable($this->file);
        }

        // The key is written to a file of its own and published under its name only when it is complete.
        $temporaryFile = sprintf('%s.%s.tmp', $this->file, bin2hex(random_bytes(4)));
        $key = bin2hex(random_bytes(32));
        // The umask makes the file owner-only from the moment it exists, so the key is never world-readable.
        $previousUmask = umask(0o077);
        try {
            /* @mago-expect lint:no-error-control-operator - a directory that is not writable is reported below */
            if (@file_put_contents($temporaryFile, $key) !== strlen($key)) {
                throw BackupException::signingKeyUnusable($this->file);
            }

            $this->publish($temporaryFile);
        } finally {
            umask($previousUmask);
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }

        return $this->load();
    }

    /**
     * A hard link fails when another process published a key in the meantime; that key wins.
     * Only a filesystem without hard links falls back to renaming the file.
     */
    private function publish(string $temporaryFile): void
    {
        /* @mago-expect lint:no-error-control-operator - link() fails when the key exists or links are unsupported */
        if (@link($temporaryFile, $this->file) || $this->exists()) {
            return;
        }

        if (!rename($temporaryFile, $this->file)) {
            throw BackupException::signingKeyUnusable($this->file);
        }
    }
}
