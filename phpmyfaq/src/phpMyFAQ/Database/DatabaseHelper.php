<?php

/**
 * Helper class for database drivers.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Matteo Scaramuccia <matteo@phpmyfaq.de>
 * @copyright 2012-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2012-04-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Database;

use DateTimeInterface;
use phpMyFAQ\Configuration;
use phpMyFAQ\Strings;

/**
 * Class Helper
 *
 * @package phpMyFAQ\Database
 */
readonly class DatabaseHelper
{
    /**
     * Constructor.
     */
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * Align the prefix of the table name used in the PMF backup file,
     * from the (old) value of the system upon which the backup was performed
     * to the (new) prefix of the system upon which the backup will be restored
     * This alignment will be performed upon all the SQL query "patterns"
     * provided within the PMF backup file.
     */
    public static function alignTablePrefix(string $query, string $oldValue, string $newValue): string
    {
        // Align DELETE FROM <prefix.tablename>
        $query = self::alignTablePrefixByPattern($query, 'DELETE FROM', $oldValue, $newValue);
        // Align INSERT INTO <prefix.tablename>
        return self::alignTablePrefixByPattern($query, 'INSERT INTO', $oldValue, $newValue);
    }

    /**
     * Align the prefix of the table name used in the PMF backup file,
     * from the (old) value of the system upon which the backup was performed
     * to the (new) prefix of the system upon which the backup will be restored.
     * This alignment will be performed ONLY upon those given SQL queries starting
     * with the given pattern.
     */
    private static function alignTablePrefixByPattern(
        string $query,
        string $startPattern,
        string $oldValue,
        string $newValue,
    ): string {
        $return = $query;
        $matches = [];

        Strings::preg_match_all('/^' . $startPattern . "\s+(\w+)(\s+|$)/i", $query, $matches);

        if (($matches[1][0] ?? null) !== null) {
            $oldTableFullName = (string) $matches[1][0];
            $newTableFullName = $newValue . Strings::substr($oldTableFullName, Strings::strlen($oldValue));
            $return = str_replace($oldTableFullName, $newTableFullName, $query);
        }

        return $return;
    }

    /**
     * This function builds the queries for the backup.
     *
     * @return string[]
     */
    public function buildInsertQueries(string $query, string $table): array
    {
        $result = $this->configuration->getDb()->query($query);
        if (!$result) {
            return [];
        }

        $queries = [];

        $queries[] = "\r\n-- Table: " . $table;

        while (true) {
            $row = $this->configuration->getDb()->fetchArray($result);
            if ($row === false || $row === null || $row === []) {
                break;
            }

            $queries[] = $this->buildInsertQuery($row, $table);
        }

        return $queries;
    }

    /**
     * Builds the INSERT statement that writes one row back.
     *
     * @param array<array-key, mixed> $row
     */
    public function buildInsertQuery(array $row, string $table): string
    {
        $columns = [];
        $values = [];
        foreach ($row as $key => $val) {
            if (is_int($key)) {
                continue; // Fix for SQLite3
            }

            $columns[] = $key;
            $values[] = $this->sqlLiteral($key, $val);
        }

        return sprintf('INSERT INTO %s (%s) VALUES (%s);', $table, implode(',', $columns), implode(',', $values));
    }

    private function sqlLiteral(string $column, mixed $value): string
    {
        $bareNumber = 'rights' === $column ? null : self::bareNumber($value);
        if ($bareNumber !== null) {
            return $bareNumber;
        }

        if (is_null($value)) {
            return 'NULL';
        }

        return $this->stringLiteral($value);
    }

    /**
     * Returns the value as a quoted and escaped SQL string, the way a dump writes every value
     * that is not a bare number.
     */
    public function stringLiteral(mixed $value): string
    {
        // The sqlsrv driver returns DATETIME columns as DateTime objects.
        if ($value instanceof DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s.v');
        }

        return sprintf("'%s'", $this->configuration->getDb()->escape((string) $value));
    }

    /**
     * Returns the value as a bare SQL number, or null when it has to be written as a quoted
     * string. Only a value that reads back exactly as it was written qualifies: digits stored
     * in a text column - a login "00123", a long numeric token, "1e5" - would come back as
     * 123, a rounded float or 100000.
     */
    private static function bareNumber(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return is_string($value) && (string) (int) $value === $value ? $value : null;
    }
}
