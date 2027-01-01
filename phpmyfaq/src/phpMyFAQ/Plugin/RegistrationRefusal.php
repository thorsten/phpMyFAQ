<?php

/**
 * The exception a refused registration throws.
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
 * Builds the refusal of a registration. Everything a plugin passes in is untrusted, so a value is
 * quoted only in a printable form: no control character reaches a log or a console.
 */
final readonly class RegistrationRefusal
{
    private const int MAX_VALUE_LENGTH = 100;

    public static function of(
        string $pluginName,
        string $method,
        string $what,
        ?\Throwable $previous = null,
    ): PluginException {
        return new PluginException(
            sprintf('Plugin "%s" was refused at %s(): %s.', self::printable($pluginName), $method, $what),
            0,
            $previous,
        );
    }

    /**
     * The value as a quoted string of printable ASCII, shortened.
     */
    public static function printable(string $value): string
    {
        $printable = (string) preg_replace('/[^\x20-\x7e]/', replacement: '?', subject: $value);
        if (strlen($printable) > self::MAX_VALUE_LENGTH) {
            return substr($printable, offset: 0, length: self::MAX_VALUE_LENGTH) . '...';
        }

        return $printable;
    }
}
