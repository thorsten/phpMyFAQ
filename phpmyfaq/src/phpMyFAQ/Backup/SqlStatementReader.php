<?php

/**
 * Reads an SQL dump statement by statement, aware of string literals.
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

use Generator;

final readonly class SqlStatementReader
{
    public function __construct(
        private bool $backslashEscapes,
    ) {
    }

    /**
     * Yields the statements of an SQL dump one at a time, without the terminating semicolon.
     *
     * @param resource $stream
     * @return Generator<int, string>
     */
    public function statements(mixed $stream): Generator
    {
        $currentQuery = '';
        $inString = false;

        while (true) {
            // Whole lines: a chunk border could split a '' or \' pair
            $line = fgets($stream);
            if ($line === false) {
                break;
            }

            // Comments and blank lines are only what they look like outside a string literal:
            // a stored text may well contain an empty line or one starting with "--" or "#".
            if (!$inString && $currentQuery === '') {
                $trimmedLine = trim($line);
                if ($trimmedLine === '' || str_starts_with($trimmedLine, '--') || str_starts_with($trimmedLine, '#')) {
                    continue;
                }
            }

            $currentQuery .= $line;
            $inString = $this->endsInsideStringLiteral($line, $inString);

            // The statement is complete when it ends with ; outside a string literal
            if (!$inString && str_ends_with(rtrim($currentQuery), ';')) {
                yield trim(rtrim(trim($currentQuery), characters: ';'));
                $currentQuery = '';
            }
        }

        $remainingQuery = trim($currentQuery);
        if ($remainingQuery !== '' && $remainingQuery !== ';') {
            yield rtrim($remainingQuery, characters: ';');
        }
    }

    /**
     * Follows the string literals of one line of SQL and tells whether the line ends inside one.
     *
     * @param bool $inString Whether the line starts inside a string literal
     */
    public function endsInsideStringLiteral(string $line, bool $inString): bool
    {
        $length = strlen($line);

        for ($i = 0; $i < $length; ++$i) {
            $char = $line[$i];

            // A backslash escapes the next character, whatever it is: two backslashes are one
            // backslash and leave a following quote alone, backslash-quote does not end the string.
            if ($inString && $this->backslashEscapes && $char === '\\') {
                ++$i;
                continue;
            }

            if ($char !== "'") {
                continue;
            }

            if (!$inString) {
                $inString = true;
                continue;
            }

            // Double single quote escape ('')
            if (($i + 1) < $length && $line[$i + 1] === "'") {
                ++$i;
                continue;
            }

            $inString = false;
        }

        return $inString;
    }
}
