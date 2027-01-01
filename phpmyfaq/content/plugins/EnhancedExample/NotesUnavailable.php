<?php

/**
 * Thrown when the notes of the Enhanced Example plugin cannot be read.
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

namespace phpMyFAQ\Plugin\EnhancedExample;

use RuntimeException;

/**
 * A failed read must not look like an empty table: the default SQLite3 driver returns false where
 * the other drivers throw, so the repository turns false into this exception.
 */
final class NotesUnavailable extends RuntimeException
{
    public static function table(string $table): self
    {
        return new self(sprintf('Enhanced Example: the notes table "%s" could not be read.', $table));
    }
}
