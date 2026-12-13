<?php

/**
 * The phpMyFAQ\Database\Sqlsrv class provides methods and functions for SQL Server Driver
 * for PHP from Microsoft for Microsoft SQL Server 2012 or later.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2009-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2009-02-18
 */

declare(strict_types=1);

namespace phpMyFAQ\Database;

use Exception;
use phpMyFAQ\Database;
use SensitiveParameter;

/**
 * Class Sqlsrv
 *
 * @package phpMyFAQ\Database
 * @deprecated Use PDO instead. Will be removed in the v5.0 release.
 */
class Sqlsrv implements DatabaseDriver
{
    use QueryLogTrait;

    /** @var string[] Tables */
    public array $tableNames = [];

    /** @var resource|bool */
    private $conn = false;

    /** @var resource|false|null The last query result for tracking affected rows. */
    private mixed $lastResult = null;

    /**
     * Connection options array.
     *
     * @var array<string, mixed>
     */
    private array $connectionOptions = [];

    /**
     * Connects to the database.
     * This function connects to a MySQL database
     *
     * @param string $host A string specifying the name of the server to which a connection is being established
     * @param string $user Specifies the User ID to be used when connecting with SQL Server Authentication
     * @param string $password Specifies the password associated with the User ID to be used when connecting with
     *                         SQL Server Authentication
     * @param string $database Specifies the name of the database in use for the connection being established
     * @return bool|null true, if connected, otherwise false
     */
    public function connect(
        string $host,
        #[SensitiveParameter]
        string $user,
        #[SensitiveParameter]
        string $password,
        string $database = '',
        ?int $port = null,
    ): ?bool {
        $this->setConnectionOptions($user, $password, $database);

        $this->conn = sqlsrv_connect($host . ', ' . (string) $port, $this->connectionOptions);
        if (!$this->conn) {
            Database::errorPage($this->formatErrors(sqlsrv_errors() ?? []));
            die();
        }

        // A DATETIME literal like '2026-11-22 10:00:00' is read as year-day-month under a
        // login language with the dmy date format; ymd makes it language-independent
        $sessionDateFormat = 'SET DATEFORMAT ymd';
        sqlsrv_query($this->conn, $sessionDateFormat);

        return true;
    }

    /**
     * Escapes a string for use in a query.
     *
     * @param string $string String
     */
    public function escape(string $string): string
    {
        return str_replace(search: "'", replace: "''", subject: $string);
    }

    /**
     * Fetch a result row as an assoc array.
     *
     * @param mixed $result Resultset
     */
    public function fetchArray(mixed $result): ?array
    {
        if (!is_resource($result)) {
            return [];
        }

        $fetchedData = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);

        return is_array($fetchedData) ? $fetchedData : [];
    }

    /**
     * Fetch a result row.
     */
    public function fetchRow(mixed $result): mixed
    {
        if (!is_resource($result)) {
            return null;
        }

        // An associative row has no index 0, so the first column needs a numeric fetch
        $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_NUMERIC);

        return is_array($row) ? $row[0] ?? null : null;
    }

    /**
     * Fetches a complete result as an object.
     *
     * @param mixed $result Resultset
     * @throws Exception
     * @return list<\stdClass>|null
     */
    public function fetchAll(mixed $result): ?array
    {
        $ret = [];
        if (false === $result) {
            throw new Exception('Error while fetching result: ' . $this->error());
        }

        while (true) {
            $row = $this->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $ret[] = $row;
        }

        return $ret;
    }

    /**
     * Returns the error string.
     */
    public function error(): string
    {
        $errors = sqlsrv_errors();

        if (null !== $errors) {
            $firstError = $errors[0];
            return (string) ($firstError['SQLSTATE'] ?? '') . ': ' . (string) ($firstError['message'] ?? '');
        }

        return '';
    }

    /**
     * Fetch a result row as an object.
     *
     * @param mixed $result Results
     *
     * @return \stdClass|false|null
     */
    public function fetchObject(mixed $result): mixed
    {
        if (!is_resource($result)) {
            return false;
        }

        /* @mago-expect lint:inline-variable-return - the variable carries the @var type for mago analyze */
        /** @var \stdClass|false|null $row */
        $row = sqlsrv_fetch_object($result);

        return $row;
    }

    /**
     * Number of rows in a result.
     *
     * @param mixed $result Resultset
     */
    public function numRows(mixed $result): int
    {
        if (!is_resource($result)) {
            return 0;
        }

        $numRows = sqlsrv_num_rows($result);

        return is_int($numRows) ? $numRows : 0;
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
     */
    public function getTableStatus(string $prefix = ''): array
    {
        $tables = [];
        $query = "
            SELECT
                obj.name AS table_name,
                idx.rows AS table_rows
            FROM
                sysobjects obj, sysindexes idx
            WHERE
                    idx.id = OBJECT_ID(obj.name)
                AND idx.indid < 2
                AND obj.xtype = 'U'
            ORDER BY obj.name";
        $result = $this->query($query);

        while (true) {
            $row = $this->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $tables[(string) $row->table_name] = $row->table_rows;
        }

        return $tables;
    }

    /**
     * This function sends a query to the database.
     *
     * @return resource|bool
     */
    public function query(string $query, int $offset = 0, int $rowcount = 0): mixed
    {
        $query = SqlServerUnicodeLiterals::apply($query);
        $this->appendToLog($query);

        if (!is_resource($this->conn)) {
            return false;
        }

        if (0 < $rowcount) {
            $query .= sprintf(' OFFSET %d ROWS FETCH NEXT %d ROWS ONLY', $offset, $rowcount);
        }

        $result = sqlsrv_query($this->conn, $query, [], $this->cursorOptions($query));

        if (!$result) {
            $this->appendToLog($this->error());
        }

        $this->lastResult = $result;

        return $result;
    }

    /**
     * Sends a parameterized query; `?` placeholders are bound natively by sqlsrv.
     *
     * @param array<int, string|int|float|null> $params
     */
    public function queryPrepared(string $query, array $params): mixed
    {
        $this->appendToLog($query);

        if (!is_resource($this->conn)) {
            return false;
        }

        $result = sqlsrv_query($this->conn, $query, $params, $this->cursorOptions($query));

        if (!$result) {
            $this->appendToLog($this->error());
        }

        $this->lastResult = $result;

        return $result;
    }

    /**
     * The keyset cursor is what makes numRows() work on a result set. A data-modifying
     * statement has none, and runs with the driver's default cursor so that
     * affectedRows() reports its row count.
     *
     * @return array<string, string>
     */
    private function cursorOptions(string $query): array
    {
        if (preg_match('/^\s*(?:INSERT|UPDATE|DELETE)\b/i', $query) === 1) {
            return [];
        }

        return ['Scrollable' => SQLSRV_CURSOR_KEYSET];
    }

    /**
     * Returns the number of rows affected by the last INSERT, UPDATE, or DELETE query.
     */
    public function affectedRows(): int
    {
        if ($this->lastResult === false || $this->lastResult === null) {
            return 0;
        }

        $rows = sqlsrv_rows_affected($this->lastResult);
        return $rows === false ? 0 : $rows;
    }

    /**
     * Returns the next ID of a table.
     *
     * @param string $table the name of the table
     * @param string $column    the name of the ID column
     */
    public function nextId(string $table, string $column): int
    {
        $select = sprintf('
           SELECT 
               max(%s) as current_id
           FROM 
               %s', $column, $table);

        $result = $this->query($select);
        if (!is_resource($result)) {
            return 1;
        }

        sqlsrv_fetch($result);

        $fieldIndex = 0;
        $currentId = sqlsrv_get_field($result, $fieldIndex);

        return (is_numeric($currentId) ? (int) $currentId : 0) + 1;
    }

    /**
     * Returns the library version string.
     */
    public function clientVersion(): string
    {
        if (!is_resource($this->conn)) {
            return '';
        }

        $clientInfo = sqlsrv_client_info($this->conn);
        if (!is_array($clientInfo)) {
            return '';
        }

        return (string) ($clientInfo['DriverODBCVer'] ?? '') . ' ' . (string) ($clientInfo['DriverVer'] ?? '');
    }

    /**
     * Returns the library version string.
     */
    public function serverVersion(): string
    {
        if (!is_resource($this->conn)) {
            return '';
        }

        $serverInfo = sqlsrv_server_info($this->conn);

        return (string) ($serverInfo['SQLServerVersion'] ?? '');
    }

    /**
     * Returns an array with all table names.
     *
     * @todo Have to be refactored because of https://github.com/thorsten/phpMyFAQ/issues/965
     *
     * @param string $prefix Table prefix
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
     * Closes the connection to the database.
     */
    public function close(): void
    {
        if (is_resource($this->conn)) {
            sqlsrv_close($this->conn);
        }
    }

    /**
     * Returns the ID of the last inserted row.
     */
    public function lastInsertId(): int|string
    {
        if (!is_resource($this->conn)) {
            return 0;
        }

        $query = 'SELECT SCOPE_IDENTITY() AS id';
        $result = sqlsrv_query($this->conn, $query);
        if ($result === false) {
            return 0;
        }

        sqlsrv_fetch($result);

        $fieldIndex = 0;
        return (int) sqlsrv_get_field($result, $fieldIndex);
    }

    public function now(): string
    {
        return 'GETDATE()';
    }

    /**
     * Sets the connection options.
     *
     * @param string $user Specifies the User ID to be used when connecting with SQL Server Authentication
     * @param string $password Specifies the password associated with the User ID to be used when connecting with
     *                         SQL Server Authentication
     * @param string $database Specifies the name of the database in use for the connection being established
     */
    private function setConnectionOptions(string $user, #[SensitiveParameter] string $password, string $database): void
    {
        $this->connectionOptions = [
            'UID' => $user,
            'PWD' => $password,
            'Database' => $database,
            'CharacterSet' => 'UTF-8',
            'TrustServerCertificate' => true, // even trust self-signed certificates
        ];
    }

    /**
     * Formats the error output
     */
    private function formatErrors(array $errors): string
    {
        $error = '<h3>SQL Error:</h3>MS SQL Error information: <br/>';
        foreach ($errors as $entry) {
            $entry = is_array($entry) ? $entry : [];
            $error .= sprintf(
                'SQLSTATE: %s<br/>Code: %s<br/>Message: %s<br/>',
                (string) ($entry['SQLSTATE'] ?? ''),
                (string) ($entry['code'] ?? ''),
                (string) ($entry['message'] ?? ''),
            );
        }

        return $error;
    }
}
