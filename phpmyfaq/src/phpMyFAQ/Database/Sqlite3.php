<?php

/**
 * The phpMyFAQ\Database\Sqlite3 class provides methods and functions for a SQLite v3 database.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2012-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2012-03-02
 */

declare(strict_types=1);

namespace phpMyFAQ\Database;

use phpMyFAQ\Core\Exception;
use SensitiveParameter;

/**
 * Class Sqlite3
 *
 * @package phpMyFAQ\Database
 * @deprecated Use PDO instead. Will be removed in the v5.0 release.
 */
class Sqlite3 implements DatabaseDriver
{
    use QueryLogTrait;

    /**
     * @var string[] Tables.
     */
    public array $tableNames = [];

    /**
     * The connection object.
     */
    private ?\SQLite3 $conn = null;

    /**
     * Returns the active connection or fails loudly when connect() has not
     * been called yet or the connection was already closed.
     */
    private function connection(): \SQLite3
    {
        return $this->conn ?? throw new \RuntimeException('There is no open database connection.');
    }

    private const string ERROR_MESSAGE =
        "Do not call numRows() after you've fetched one or more result records, because " . (
            Sqlite3::class . '::numRows() has to reset the results at its end.'
        );

    /**
     * Connects to the database.
     */
    public function connect(
        string $host,
        string $user,
        #[SensitiveParameter]
        string $password,
        string $database = '',
        ?int $port = null,
    ): ?bool {
        $connection = new \SQLite3($host);
        $connection->enableExceptions(true);
        $this->conn = $connection;

        return true;
    }

    /**
     * Escapes a string for use in a query.
     */
    public function escape(string $string): string
    {
        return \SQLite3::escapeString($string);
    }

    /**
     * Fetch a result row as an object.
     *
     * @return \stdClass|null NULL if there are no more results
     */
    public function fetchObject(mixed $result): ?object
    {
        if (!$result instanceof \SQLite3Result) {
            return null;
        }

        $return = $result->fetchArray(SQLITE3_ASSOC);

        return is_array($return) ? (object) $return : null;
    }

    /**
     * Fetch a result row as an array.
     */
    public function fetchArray(mixed $result): ?array
    {
        if (!$result instanceof \SQLite3Result) {
            return [];
        }

        $fetchedData = $result->fetchArray(SQLITE3_ASSOC);

        return is_array($fetchedData) ? $fetchedData : [];
    }

    /**
     * Fetch a result row.
     */
    public function fetchRow(mixed $result): mixed
    {
        return $result instanceof \SQLite3Result ? $result->fetchArray(SQLITE3_ASSOC) : false;
    }

    /**
     * Fetches a complete result as an object.
     *
     * @param mixed $result Resultset
     * @return list<\stdClass>|null
     * @throws Exception
     */
    public function fetchAll(mixed $result): ?array
    {
        $ret = [];
        if (!$result instanceof \SQLite3Result) {
            throw new Exception('Error while fetching result: ' . $this->error());
        }

        while (true) {
            $row = $result->fetchArray(SQLITE3_ASSOC);
            if (!is_array($row)) {
                break;
            }

            $ret[] = (object) $row;
        }

        return $ret;
    }

    /**
     * Returns the error string.
     */
    public function error(): string
    {
        if (!$this->conn instanceof \SQLite3 || 0 === $this->conn->lastErrorCode()) {
            return '';
        }

        return $this->conn->lastErrorMsg();
    }

    /**
     * Logs the queries.
     */
    public function log(): string
    {
        return $this->sqlLog;
    }

    /**
     * This function returns the table status.
     *
     * @param string $prefix Table prefix
     * @throws Exception
     */
    public function getTableStatus(string $prefix = ''): array
    {
        $arr = [];

        // Use sqlite_schema (preferred) instead of sqlite_master to avoid linter complaints and for newer SQLite
        $result = $this->query("SELECT name FROM sqlite_schema WHERE type='table' ORDER BY name");
        while (true) {
            $row = $this->fetchAssoc($result);
            if ($row === []) {
                break;
            }

            $tableName = (string) $row['name'];
            $numResult = $this->query(sprintf('SELECT * FROM %s', $tableName));
            $arr[$tableName] = $this->numRows($numResult);
        }

        return $arr;
    }

    /**
     * This function sends a query to the database.
     *
     * @return \SQLite3Result|bool $result
     */
    public function query(string $query, int $offset = 0, int $rowcount = 0): \SQLite3Result|bool
    {
        $this->appendToLog($query);

        if (0 < $rowcount) {
            $query .= sprintf(' LIMIT %d,%d', $offset, $rowcount);
        }

        try {
            $result = $this->connection()->query($query);
        } catch (\SQLite3Exception) {
            $result = false;
        }

        if (!$result) {
            $this->appendToLog($this->error());
        }

        return $result;
    }

    /**
     * Sends a parameterized query; `?` placeholders are bound by SQLite3.
     *
     * @param array<int, string|int|float|null> $params
     */
    public function queryPrepared(string $query, array $params): \SQLite3Result|bool
    {
        $this->appendToLog($query);

        if (!$this->conn instanceof \SQLite3) {
            return false;
        }

        try {
            $statement = $this->conn->prepare($query);
        } catch (\SQLite3Exception) {
            $statement = false;
        }

        if (!$statement instanceof \SQLite3Stmt) {
            $this->appendToLog($this->error());

            return false;
        }

        $position = 1;
        foreach ($params as $param) {
            $statement->bindValue($position, $param);
            ++$position;
        }

        try {
            $result = $statement->execute();
        } catch (\SQLite3Exception) {
            $result = false;
        }

        if ($result === false) {
            $this->appendToLog($this->error());
        }

        return $result;
    }

    /**
     * Fetch a result row as an associate array.
     */
    public function fetchAssoc(mixed $result): array
    {
        if (!$result instanceof \SQLite3Result) {
            return [];
        }

        $fetchedData = $result->fetchArray(SQLITE3_ASSOC);

        return is_array($fetchedData) ? $fetchedData : [];
    }

    /**
     * Number of rows in a result.
     * @throws Exception
     */
    public function numRows(mixed $result): int
    {
        if (!$result instanceof \SQLite3Result) {
            return 0;
        }

        if (property_exists($result, 'fetchedByPMF') && (bool) $result->fetchedByPMF) {
            throw new Exception(self::ERROR_MESSAGE);
        }

        $numberOfRows = 0;
        while ($result->fetchArray(SQLITE3_NUM)) {
            ++$numberOfRows;
        }

        $result->reset();

        return $numberOfRows;
    }

    /**
     * Returns an array with all table names.
     *
     * @todo Have to be refactored because of https://github.com/thorsten/phpMyFAQ/issues/965
     *
     * @param string $prefix Table prefix
     *
     * @return string[]
     */
    public function getTableNames(string $prefix = ''): array
    {
        return $this->tableNames = [
            $prefix . 'faqadmindashboard',
            $prefix . 'faqadminlog',
            $prefix . 'faqapi_keys',
            $prefix . 'faqattachment',
            $prefix . 'faqattachment_file',
            $prefix . 'faqbackup',
            $prefix . 'faqbookmarks',
            $prefix . 'faqcaptcha',
            $prefix . 'faqcategories',
            $prefix . 'faqcategoryrelations',
            $prefix . 'faqcategory_group',
            $prefix . 'faqcategory_news',
            $prefix . 'faqcategory_order',
            $prefix . 'faqcategory_user',
            $prefix . 'faqchanges',
            $prefix . 'faqchat_messages',
            $prefix . 'faqcomments',
            $prefix . 'faqconfig',
            $prefix . 'faqcustompages',
            $prefix . 'faqdata',
            $prefix . 'faqdata_group',
            $prefix . 'faqdata_revisions',
            $prefix . 'faqdata_tags',
            $prefix . 'faqdata_user',
            $prefix . 'faqforms',
            $prefix . 'faqglossary',
            $prefix . 'faqgroup',
            $prefix . 'faqgroup_right',
            $prefix . 'faqgroup_right_category',
            $prefix . 'faqgroup_right_language',
            $prefix . 'faqinstances',
            $prefix . 'faqinstances_config',
            $prefix . 'faqjobs',
            $prefix . 'faqplugins',
            $prefix . 'faqscheduler_tasks',
            $prefix . 'faqnews',
            $prefix . 'faqoauth_access_tokens',
            $prefix . 'faqoauth_auth_codes',
            $prefix . 'faqoauth_clients',
            $prefix . 'faqoauth_refresh_tokens',
            $prefix . 'faqoauth_scopes',
            $prefix . 'faqpush_subscriptions',
            $prefix . 'faqquestions',
            $prefix . 'faqquestion_history',
            $prefix . 'faqrating_feedback',
            $prefix . 'faqright',
            $prefix . 'faqsearches',
            $prefix . 'faqseo',
            $prefix . 'faqstopwords',
            $prefix . 'faqtags',
            $prefix . 'faqtemplates',
            $prefix . 'faquser',
            $prefix . 'faquserdata',
            $prefix . 'faquserlogin',
            $prefix . 'faquser_group',
            $prefix . 'faquser_right',
            $prefix . 'faquser_right_language',
            $prefix . 'faqvisits',
            $prefix . 'faqvisitsdaily',
            $prefix . 'faqvoting',
        ];
    }

    /**
     * Returns the next ID of a table.
     *
     * @param string $table the name of the table
     * @param string $column the name of the ID column
     */
    public function nextId(string $table, string $column): int
    {
        $result = (int) $this->connection()->querySingle(sprintf(
            'SELECT max(%s) AS current_id FROM %s',
            $column,
            $table,
        ));

        return $result + 1;
    }

    /**
     * Returns the number of rows affected by the last INSERT, UPDATE, or DELETE query.
     */
    public function affectedRows(): int
    {
        return $this->connection()->changes();
    }

    /**
     * Returns the library version string.
     */
    public function serverVersion(): string
    {
        return $this->clientVersion();
    }

    /**
     * Returns the library version string.
     */
    public function clientVersion(): string
    {
        return (string) \SQLite3::version()['versionString'];
    }

    /**
     * Closes the connection to the database.
     */
    public function close(): bool
    {
        if (!$this->conn instanceof \SQLite3) {
            return true;
        }

        $closed = $this->conn->close();
        $this->conn = null;

        return $closed;
    }

    /**
     * Returns the ID of the last inserted row.
     */
    public function lastInsertId(): int|string
    {
        return $this->connection()->lastInsertRowID();
    }

    public function now(): string
    {
        return "DATETIME('now', 'localtime')";
    }
}
