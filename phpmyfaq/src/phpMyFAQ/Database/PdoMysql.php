<?php

/**
 * The phpMyFAQ\Database\PdoMysql class provides methods and functions for MySQL and
 * MariaDB databases with PDO.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-02-09
 */

declare(strict_types=1);

namespace phpMyFAQ\Database;

use PDO;
use PDOException;
use PDOStatement;
use phpMyFAQ\Core\Exception;
use SensitiveParameter;

/**
 * Class PdoDatabase
 *
 * @package phpMyFAQ\Database
 */
class PdoMysql implements DatabaseDriver
{
    use QueryLogTrait;

    /**
     * @var string[] Tables.
     */
    public array $tableNames = [];

    /**
     * The connection object.
     */
    private ?PDO $pdo = null;

    /**
     * Returns the active connection or fails loudly when connect() has not
     * been called yet or the connection was already closed.
     *
     * @throws Exception
     */
    private function pdo(): PDO
    {
        return $this->pdo ?? throw new Exception(message: 'There is no open database connection.');
    }

    /**
     * The last query result for tracking affected rows.
     */
    private ?PDOStatement $lastStatement = null;

    /**
     * Connects to the database.
     *
     * @param string $host Hostname or path to socket
     * @param string $user Username
     * @param string $password Password
     * @param string $database Database name
     * @return null|bool true, if connected, otherwise false
     * @throws Exception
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
        $dsn = sprintf('mysql:host=%s;dbname=%s;port=%s;charset=utf8mb4', $host, $database, $port);
        try {
            $this->pdo = new PDO($dsn, $user, $password);
            $this->pdo()->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (PDOException $pdoException) {
            throw new Exception($pdoException->getMessage());
        }

        return true;
    }

    /**
     * Returns the error string.
     */
    public function error(): string
    {
        return $this->pdo?->errorInfo()[2] ?? '';
    }

    /**
     * Escapes a string for use in a query.
     *
     * Note: Unlike PDO::quote(), this method intentionally does NOT add surrounding quotes.
     * It only escapes special characters so callers can uniformly wrap values in SQL strings.
     */
    public function escape(string $string): string
    {
        // Use the driver's SQL-mode-aware quoting so escaping stays correct even under
        // NO_BACKSLASH_ESCAPES, where backslash escaping (\') would let a single quote
        // break out of the string literal. PDO::quote() adds surrounding quotes, which
        // callers add themselves, so strip them off again.
        if ($this->pdo instanceof PDO) {
            $quoted = $this->pdo->quote($string);
            if (false !== $quoted) {
                return substr($quoted, offset: 1, length: -1);
            }
        }

        // Fallback before a connection exists: double single quotes (SQL standard) and
        // backslashes so the value is safe regardless of the server's SQL mode.
        return str_replace(["\\", "'"], ["\\\\", "''"], $string);
    }

    /**
     * Fetch a result row as an associative array.
     */
    public function fetchArray(mixed $result): array|false|null
    {
        if (!$result instanceof PDOStatement) {
            return null;
        }

        /* @mago-expect lint:inline-variable-return - the variable carries the @var type for mago analyze */
        /** @var array<string, mixed>|false $row */
        $row = $result->fetch(PDO::FETCH_ASSOC);

        return $row;
    }

    /**
     * Fetch a result row.
     */
    public function fetchRow(mixed $result): mixed
    {
        if (!$result instanceof PDOStatement) {
            return false;
        }

        $row = $result->fetch(PDO::FETCH_NUM);

        return is_array($row) ? $row[0] ?? false : false;
    }

    /**
     * Fetches a complete result as an object.
     *
     * @param mixed $result Result set
     * @throws Exception
     * @return list<\stdClass>|null
     */
    public function fetchAll(mixed $result): ?array
    {
        if (!$result instanceof PDOStatement) {
            throw new Exception('Error while fetching result: ' . $this->error());
        }

        /* @mago-expect lint:inline-variable-return - the variable carries the @var type for mago analyze */
        /** @var list<\stdClass> $rows */
        $rows = $result->fetchAll(PDO::FETCH_OBJ);

        return $rows;
    }

    /**
     * Fetch a result row as an object.
     * This function fetches a result row as an object.
     *
     * @return \stdClass|false|null
     *
     * @throws Exception
     */
    public function fetchObject(mixed $result): mixed
    {
        if (!$result instanceof PDOStatement) {
            return false;
        }

        /* @mago-expect lint:inline-variable-return - the variable carries the @var type for mago analyze */
        /** @var \stdClass|false|null $row */
        $row = $result->fetch(PDO::FETCH_OBJ);

        return $row;
    }

    /**
     * Number of rows in a result.
     */
    public function numRows(mixed $result): int
    {
        return $result instanceof PDOStatement ? $result->rowCount() : 0;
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
     * @return string[]
     */
    public function getTableStatus(string $prefix = ''): array
    {
        $status = [];
        foreach ($this->getTableNames($prefix) as $table) {
            try {
                $status[$table] = $this->getOne('SELECT count(*) FROM ' . $table);
            } catch (PDOException) {
                // A table that a newer release introduced does not exist before the update has run
                continue;
            }
        }

        return $status;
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
     * Returns just one row.
     */
    /**
     * @throws Exception
     */
    private function getOne(string $query): string
    {
        $statement = $this->pdo()->prepare($query);
        if ($statement === false) {
            throw new Exception('Cannot prepare query: ' . $query);
        }

        $statement->execute();

        $row = $statement->fetch(PDO::FETCH_NUM);

        return is_array($row) ? (string) ($row[0] ?? '') : '';
    }

    /**
     * This function is a replacement for MySQL's auto-increment so that
     * we don't need it anymore.
     *
     * @param string $table The name of the table
     * @param string $column The name of the ID column
     * @throws Exception
     */
    public function nextId(string $table, string $column): int
    {
        $query = sprintf('SELECT MAX(%s) AS current_id FROM %s', $column, $table);

        $statement = $this->pdo()->prepare($query);
        if ($statement === false) {
            throw new Exception('Cannot prepare query: ' . $query);
        }

        $statement->execute();

        $current = $statement->fetch(PDO::FETCH_NUM);

        return is_array($current) ? (int) ($current[0] ?? 0) + 1 : 1;
    }

    /**
     * This function sends a query to the database.
     *
     * @return PDOStatement|false $result
     * @throws Exception
     */
    public function query(string $query, int $offset = 0, int $rowcount = 0): mixed
    {
        $this->appendToLog($query);

        if (0 < $rowcount) {
            $query .= sprintf(' LIMIT %d,%d', $offset, $rowcount);
        }

        try {
            $result = $this->pdo()->query($query);
        } catch (PDOException $pdoException) {
            throw new Exception($pdoException->getMessage() . ' in query: ' . $query);
        }

        if (false === $result) {
            $this->appendToLog((string) $this->pdo()->errorCode() . ': ' . $this->error() . ' in query: ' . $query);
        }

        $this->lastStatement = $result instanceof PDOStatement ? $result : null;

        return $result;
    }

    /**
     * Sends a parameterized query; `?` placeholders are bound by PDO.
     *
     * @param array<int, string|int|float|null> $params
     * @throws Exception
     */
    public function queryPrepared(string $query, array $params): PDOStatement
    {
        $this->appendToLog($query);

        if (!$this->pdo instanceof PDO) {
            throw new Exception('No database connection available for query: ' . $query);
        }

        try {
            $statement = $this->pdo()->prepare($query);
            if ($statement === false) {
                throw new Exception('Cannot prepare query: ' . $query);
            }

            $statement->execute($params);
        } catch (PDOException $pdoException) {
            throw new Exception($pdoException->getMessage() . ' in query: ' . $query);
        }

        $this->lastStatement = $statement;

        return $statement;
    }

    /**
     * Returns the number of rows affected by the last INSERT, UPDATE, or DELETE query.
     */
    public function affectedRows(): int
    {
        return $this->lastStatement?->rowCount() ?? 0;
    }

    /**
     * Prepares a statement for execution and returns a statement object.
     *
     * @param string $query The SQL query
     * @param array $options The driver options
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return $this->pdo()->prepare($query, $options);
    }

    /**
     * Executes a prepared statement.
     *
     * @param PDOStatement $pdoStatement The prepared statement
     * @param array        $params The parameters
     */
    public function execute(PDOStatement $pdoStatement, array $params = []): bool
    {
        return $pdoStatement->execute($params);
    }

    /**
     * Returns the client version string.
     */
    public function clientVersion(): string
    {
        return (string) $this->pdo()->getAttribute(PDO::ATTR_CLIENT_VERSION);
    }

    /**
     * Returns the server version string.
     */
    public function serverVersion(): string
    {
        return (string) $this->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
    }

    /**
     * Closes the connection to the database.
     */
    public function close(): void
    {
        $this->pdo = null;
    }

    /**
     * Returns the ID of the last inserted row.
     */
    public function lastInsertId(): int|string
    {
        return (int) $this->pdo()->lastInsertId();
    }

    public function now(): string
    {
        return 'NOW()';
    }
}
