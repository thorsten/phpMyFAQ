<?php

/**
 * Why the plugin loader refuses to include a file.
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
 * A file that is not there and not listed is no violation: the autoloader is asked for classes
 * that do not exist. A file whose path differs only in case from a listed one is no violation
 * either, but worth logging: a misspelled name on a case-insensitive file system. Everything else
 * is unavailable (missing, unreadable, not a regular file) or tampered with (not listed, a symbolic
 * link, outside the plugin directory, another hash, replaced while it was hashed).
 *
 * @internal used by the plugin file checks only
 */
final readonly class ExcludedFile
{
    private function __construct(
        public string $reason,
        public ?IntegrityViolationKind $kind,
        private bool $noteworthy = true,
    ) {
    }

    public static function absent(): self
    {
        return new self(
            'does not exist and is not listed in the "files" of plugin.json',
            kind: null,
            noteworthy: false,
        );
    }

    public static function misspelled(string $reason): self
    {
        return new self($reason, kind: null);
    }

    public static function unavailable(string $reason): self
    {
        return new self($reason, IntegrityViolationKind::Unavailable);
    }

    public static function tampered(string $reason): self
    {
        return new self($reason, IntegrityViolationKind::Tampered);
    }

    public function isViolation(): bool
    {
        return $this->kind !== null;
    }

    /**
     * Whether a declined file is worth a log entry: every one but a class nobody wrote.
     */
    public function isNoteworthy(): bool
    {
        return $this->noteworthy;
    }
}
