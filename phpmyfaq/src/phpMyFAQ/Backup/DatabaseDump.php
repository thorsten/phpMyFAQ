<?php

/**
 * The database part of a backup set and what the manifest has to record about it.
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

final readonly class DatabaseDump
{
    /**
     * @param int $statements number of INSERT statements in the dump
     * @param bool $backslashEscapes whether a backslash in a string literal of the dump is an escape character
     */
    public function __construct(
        public BackupPart $part,
        public int $statements,
        public bool $backslashEscapes,
    ) {
    }
}
