<?php

/**
 * Shortens text of a plugin to a byte limit without leaving invalid UTF-8 behind.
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
 * @since     2026-12-14
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

/**
 * Text that comes from plugin files (a file name, a line of code) can hold any bytes. MySQL in strict mode
 * and PostgreSQL reject invalid UTF-8, and json_encode() fails on it. Every invalid byte becomes U+FFFD, as
 * the escaping of the templates shows it; the cut never splits a character.
 */
final class Utf8Text
{
    private const int REPLACEMENT_CHARACTER = 0xFFFD;

    public static function cut(string $text, int $maxBytes): string
    {
        $previous = mb_substitute_character();
        mb_substitute_character(self::REPLACEMENT_CHARACTER);

        try {
            $scrubbed = mb_scrub($text, encoding: 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }

        return mb_strcut($scrubbed, start: 0, length: $maxBytes, encoding: 'UTF-8');
    }
}
