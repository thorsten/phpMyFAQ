<?php

/**
 * The phpMyFAQ\Database\Pgsql class provides methods and functions for a PostgreSQL
 * database.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @author    Tom Rochester <tom.rochester@gmail.com>
 * @copyright 2005-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2005-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Database;

use Exception;
use PgSql\Connection;
use PgSql\Result;
use phpMyFAQ\Database;
use SensitiveParameter;

/**
 * Class Pgsql
 *
 * @package phpMyFAQ\Database
 * @deprecated Use PDO instead. Will be removed in the v5.0 release.
 */
class Pgsql implements DatabaseDriver
{
    use QueryLogTrait;

    /**
     * Tables.
     *
     * @var string[]
     */
    public array $tableNames = [];

    /**
     * The connection resource.
     */
    private Connection|bool $conn = false;

    /**
     * The last query result for tracking affected rows.
     */
    private Result|bool|null $lastResult = null;

    /**
     * Connects to the database.
     *
     * @param string $host Database hostname
     * @param string $user Database username
     * @param string $password Password
     * @param string $database Database name
     * @return null|bool true, if connected, otherwise false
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
        $connectionString = sprintf(
            'host=%s port=%d dbname=%s user=%s password=%s',
            $host,
            $port,
            $database,
            $user,
            $password,
        );

        try {
            $this->conn = pg_connect($connectionString);

            if ($this->conn === false) {
                throw new Exception('No PostgreSQL connection opened yet');
            }

            if ($database === '') {
                throw new Exception('Database name is empty');
            }
        } catch (Exception $exception) {
            Database::errorPage($exception->getMessage());
            die();
        }

        return true;
    }

    /**
     * This function sends a query to the database.
     *
     * @return bool|Result $result
     */
    public function query(string $query, int $offset = 0, int $rowcount = 0): bool|Result
    {
        $this->appendToLog($query);

        if (0 < $rowcount) {
            $query .= sprintf(' LIMIT %d OFFSET %d', $rowcount, $offset);
        }

        /* @mago-expect analysis:possibly-invalid-argument - the pg_* functions are shadowed in tests; the stubbed connection must pass through */
        $result = pg_query($this->conn, $query);

        if (!$result) {
            $this->appendToLog($this->error());
            return false;
        }

        $this->lastResult = $result;

        if (pg_result_status($result) === PGSQL_COMMAND_OK) {
            return true;
        }

        return $result;
    }

    /**
     * Sends a parameterized query; `?` placeholders are converted to the
     * PostgreSQL `$n` form and bound via pg_query_params().
     *
     * @param array<int, string|int|float|null> $params
     */
    public function queryPrepared(string $query, array $params): bool|Result
    {
        $this->appendToLog($query);

        if (!$this->conn instanceof Connection) {
            return false;
        }

        $result = pg_query_params($this->conn, self::numberPlaceholders($query), $params);

        if (!$result) {
            $this->appendToLog($this->error());
            return false;
        }

        $this->lastResult = $result;

        return $result;
    }

    /**
     * Rewrites positional `?` placeholders to PostgreSQL's `$1..$n`,
     * leaving question marks inside single-quoted literals untouched.
     */
    public static function numberPlaceholders(string $query): string
    {
        $converted = '';
        $position = 0;
        $inLiteral = false;

        foreach (str_split($query) as $character) {
            if ($character === "'") {
                $inLiteral = !$inLiteral;
            }

            if ($character === '?' && !$inLiteral) {
                ++$position;
                $converted .= '$' . $position;
                continue;
            }

            $converted .= $character;
        }

        return $converted;
    }

    /**
     * Returns the number of rows affected by the last INSERT, UPDATE, or DELETE query.
     */
    public function affectedRows(): int
    {
        if ($this->lastResult instanceof Result) {
            return pg_affected_rows($this->lastResult);
        }

        return 0;
    }

    /**
     * Returns the error string.
     */
    public function error(): string
    {
        /* @mago-expect analysis:possibly-invalid-argument - the pg_* functions are shadowed in tests; the stubbed connection must pass through */
        return pg_last_error($this->conn);
    }

    /**
     * Escapes a string for use in a query.
     */
    public function escape(string $string): string
    {
        /* @mago-expect analysis:possibly-invalid-argument - the pg_* functions are shadowed in tests; the stubbed connection must pass through */
        return pg_escape_string($this->conn, $string);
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
            if (!is_object($row)) {
                break;
            }

            $ret[] = $row;
        }

        return $ret;
    }

    /**
     * Fetch a result row as an object.
     *
     * @return \stdClass|false|null
     */
    public function fetchObject(mixed $result): mixed
    {
        /* @mago-expect lint:inline-variable-return - the variable carries the @var type for mago analyze */
        /* @mago-expect analysis:mixed-argument - the pg_* functions are shadowed in tests; the stubbed result must pass through */
        /** @var \stdClass|false|null $row */
        $row = pg_fetch_object($result);

        return $row;
    }

    /**
     * Fetch a result row.
     */
    public function fetchRow(mixed $result): array|false
    {
        /* @mago-expect analysis:mixed-argument - the pg_* functions are shadowed in tests; the stubbed result must pass through */
        return pg_fetch_row($result);
    }

    /**
     * Number of rows in a result.
     */
    public function numRows(mixed $result): int
    {
        /* @mago-expect analysis:mixed-argument - the pg_* functions are shadowed in tests; the stubbed result must pass through */
        return pg_num_rows($result);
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
        $select = 'SELECT relname FROM pg_stat_user_tables ORDER BY relname;';
        $arr = [];
        $result = $this->query($select);
        while (true) {
            $row = $this->fetchArray($result);
            if (!is_array($row) || !array_key_exists('relname', $row)) {
                break;
            }

            $tableName = (string) $row['relname'];
            $arr[$tableName] = $this->getOne('SELECT count(1) FROM ' . $tableName . ';');
        }

        return $arr;
    }

    /**
     * Fetch a result row as an object.
     */
    public function fetchArray(mixed $result): ?array
    {
        /* @mago-expect analysis:mixed-argument - the pg_* functions are shadowed in tests; the stubbed result must pass through */
        $row = pg_fetch_array($result, row: null, mode: PGSQL_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * Returns just one row.
     */
    private function getOne(string $query): string
    {
        /* @mago-expect analysis:possibly-invalid-argument - the pg_* functions are shadowed in tests; the stubbed result must pass through */
        $row = pg_fetch_row($this->query($query));

        return is_array($row) ? $row[0] ?? '' : '';
    }

    /**
     * Returns the next ID of a table.
     *
     * The ID columns are plain integers without a sequence since phpMyFAQ 4.2, so the next ID is
     * derived from the highest existing one, as in the PDO driver.
     *
     * @param string $table the name of the table
     * @param string $column    the name of the ID column
     */
    public function nextId(string $table, string $column): int
    {
        return (int) $this->getOne(sprintf('SELECT MAX(%s) AS current_id FROM %s', $column, $table)) + 1;
    }

    /**
     * This function returns the client version string.
     */
    public function clientVersion(): string
    {
        /* @mago-expect analysis:possibly-invalid-argument - the pg_* functions are shadowed in tests; the stubbed connection must pass through */
        $pgVersion = pg_version($this->conn);

        return (string) ($pgVersion['client'] ?? 'n/a');
    }

    /**
     * Returns the server version string.
     */
    public function serverVersion(): string
    {
        /* @mago-expect analysis:possibly-invalid-argument - the pg_* functions are shadowed in tests; the stubbed connection must pass through */
        $pgVersion = pg_version($this->conn);

        return (string) ($pgVersion['server'] ?? 'n/a');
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
     * Closes the connection to the database.
     */
    public function close(): bool
    {
        /* @mago-expect analysis:possibly-invalid-argument - the pg_* functions are shadowed in tests; the stubbed connection must pass through */
        return pg_close($this->conn);
    }

    /**
     * Returns the ID of the last inserted row.
     */
    public function lastInsertId(): int|string
    {
        /* @mago-expect analysis:possibly-invalid-argument - the pg_* functions are shadowed in tests; the stubbed connection must pass through */
        $result = pg_query($this->conn, query: 'SELECT lastval()');
        if ($result === false) {
            return 0;
        }

        $row = pg_fetch_row($result);
        if ($row === false) {
            return 0;
        }

        return (int) $row[0];
    }

    public function now(): string
    {
        return 'CURRENT_TIMESTAMP';
    }
}
