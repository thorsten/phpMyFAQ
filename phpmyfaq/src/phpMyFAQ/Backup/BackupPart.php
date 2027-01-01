<?php

/**
 * A single file of a backup set with its size and checksum.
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

final readonly class BackupPart
{
    public function __construct(
        public string $name,
        public int $size,
        public string $sha256,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9.-]{0,63}\z/', $name) !== 1) {
            throw BackupException::invalidPart(sprintf('"%s" is not a part name.', $name));
        }

        if ($size < 0) {
            throw BackupException::invalidPart(sprintf('The size of "%s" is negative.', $name));
        }

        if (preg_match('/^[a-f0-9]{64}\z/', $sha256) !== 1) {
            throw BackupException::invalidPart(sprintf('The checksum of "%s" is not a SHA-256 hash.', $name));
        }
    }

    public static function fromFile(string $name, string $file): self
    {
        $size = filesize($file);
        $hash = hash_file('sha256', $file);
        if ($size === false || $hash === false) {
            throw BackupException::temporaryFileFailed($file . ' cannot be read.');
        }

        return new self($name, $size, $hash);
    }

    public function matches(string $file): bool
    {
        clearstatcache(true, $file);
        $hash = is_file($file) ? hash_file('sha256', $file) : false;

        return $hash !== false && filesize($file) === $this->size && hash_equals($this->sha256, $hash);
    }
}
