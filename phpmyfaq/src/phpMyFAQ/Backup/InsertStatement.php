<?php

/**
 * A single INSERT statement as the database dumper writes it, validated against that exact grammar.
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

/**
 * Accepts only: INSERT INTO <table> (<column>{,<column>}) VALUES (<literal>{,<literal>})
 * where a literal is NULL, a number or a single-quoted string, and nothing follows the closing
 * parenthesis. Everything else is refused, so a crafted dump cannot smuggle SQL past the restore.
 */
final readonly class InsertStatement
{
    private const string WORD_CHARACTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_';

    private const string NUMBER = '/\G-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/';

    private function __construct(
        public string $table,
        public string $afterTable,
    ) {
    }

    /**
     * @param bool $backslashEscapes whether the database treats a backslash in a string as an escape
     * @throws BackupException when the statement is anything but the dumper's INSERT
     */
    public static function parse(string $statement, bool $backslashEscapes): self
    {
        if (!str_starts_with($statement, 'INSERT INTO ')) {
            throw BackupException::unexpectedStatement($statement);
        }

        $position = strlen('INSERT INTO ');
        $table = self::word($statement, $position);
        $afterTableStart = $position;

        self::expect($statement, $position, ' (');
        $columns = 1;
        self::word($statement, $position);
        while (self::accept($statement, $position, ',')) {
            self::word($statement, $position);
            ++$columns;
        }

        self::expect($statement, $position, ') VALUES (');
        $values = 1;
        self::literal($statement, $position, $backslashEscapes);
        while (self::accept($statement, $position, ',')) {
            self::literal($statement, $position, $backslashEscapes);
            ++$values;
        }

        self::expect($statement, $position, ')');
        if ($position !== strlen($statement) || $columns !== $values) {
            throw BackupException::unexpectedStatement($statement);
        }

        return new self($table, substr($statement, $afterTableStart));
    }

    private static function word(string $statement, int &$position): string
    {
        $length = strspn($statement, self::WORD_CHARACTERS, $position);
        if ($length === 0) {
            throw BackupException::unexpectedStatement($statement);
        }

        $word = substr($statement, $position, $length);
        $position += $length;

        return $word;
    }

    private static function accept(string $statement, int &$position, string $text): bool
    {
        if (substr_compare($statement, $text, $position, strlen($text)) !== 0) {
            return false;
        }

        $position += strlen($text);

        return true;
    }

    private static function expect(string $statement, int &$position, string $text): void
    {
        if (!self::accept($statement, $position, $text)) {
            throw BackupException::unexpectedStatement($statement);
        }
    }

    private static function literal(string $statement, int &$position, bool $backslashEscapes): void
    {
        if (self::accept($statement, $position, 'NULL')) {
            return;
        }

        if (self::accept($statement, $position, "'")) {
            self::stringBody($statement, $position, $backslashEscapes);

            return;
        }

        $matches = [];
        if (preg_match(self::NUMBER, $statement, $matches, offset: $position) !== 1) {
            throw BackupException::unexpectedStatement($statement);
        }

        $position += strlen($matches[0]);
    }

    /**
     * Moves behind the closing quote of a string whose opening quote was consumed.
     */
    private static function stringBody(string $statement, int &$position, bool $backslashEscapes): void
    {
        $stops = $backslashEscapes ? "'\\" : "'";
        $length = strlen($statement);

        while (true) {
            $position += strcspn($statement, $stops, $position);
            if ($position >= $length) {
                throw BackupException::unexpectedStatement($statement);
            }

            if ($statement[$position] === '\\') {
                // The escaped character is data, whatever it is.
                $position += 2;
                continue;
            }

            if (($position + 1) < $length && $statement[$position + 1] === "'") {
                $position += 2;
                continue;
            }

            ++$position;

            return;
        }
    }
}
