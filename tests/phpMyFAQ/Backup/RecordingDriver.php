<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use ArrayIterator;
use phpMyFAQ\Database\DatabaseDriver;

/**
 * A database driver without a database: it records every query and answers the queries that
 * start with a configured text with configured rows. Every other query succeeds with no rows.
 * Stands in for the MySQL, PostgreSQL and SQL Server servers the tests do not have.
 */
final class RecordingDriver implements DatabaseDriver
{
    /** @var list<string> */
    public array $queries = [];

    /**
     * @param array<string, list<array<string, mixed>>> $answers query prefix => rows
     */
    public function __construct(
        private readonly array $answers = [],
    ) {
    }

    public function connect(
        string $host,
        string $user,
        #[\SensitiveParameter]
        string $password,
        string $database = '',
        ?int $port = null,
    ): ?bool {
        return true;
    }

    public function query(string $query, int $offset = 0, int $rowcount = 0): mixed
    {
        $this->queries[] = $query;
        foreach ($this->answers as $prefix => $rows) {
            if (str_starts_with($query, $prefix)) {
                return new ArrayIterator($rows);
            }
        }

        return new ArrayIterator([]);
    }

    public function queryPrepared(string $query, array $params): mixed
    {
        return $this->query($query);
    }

    public function escape(string $string): string
    {
        return str_replace("'", "''", $string);
    }

    public function fetchObject(mixed $result): mixed
    {
        $row = $this->fetchArray($result);

        return $row === false ? false : (object) $row;
    }

    public function fetchArray(mixed $result): array|false|null
    {
        if (!$result instanceof ArrayIterator || !$result->valid()) {
            return false;
        }

        /** @var array<string, mixed> $row */
        $row = $result->current();
        $result->next();

        return $row;
    }

    public function fetchRow(mixed $result): mixed
    {
        $row = $this->fetchArray($result);

        return $row === false || $row === null ? false : reset($row);
    }

    public function fetchAll(mixed $result): ?array
    {
        $rows = [];
        while (($row = $this->fetchArray($result)) !== false && $row !== null) {
            $rows[] = (object) $row;
        }

        return $rows;
    }

    public function numRows(mixed $result): int
    {
        return $result instanceof ArrayIterator ? $result->count() : 0;
    }

    public function log(): string
    {
        return implode("\n", $this->queries);
    }

    public function getTableStatus(string $prefix = ''): array
    {
        return [];
    }

    public function nextId(string $table, string $column): int
    {
        return 1;
    }

    public function error(): string
    {
        return '';
    }

    public function clientVersion(): string
    {
        return 'recording';
    }

    public function serverVersion(): string
    {
        return 'recording';
    }

    public function getTableNames(string $prefix = ''): array
    {
        return [];
    }

    public function close(): void {}

    public function affectedRows(): int
    {
        return 0;
    }

    public function lastInsertId(): int|string
    {
        return 0;
    }

    public function now(): string
    {
        return 'CURRENT_TIMESTAMP';
    }
}
