<?php

/**
 * Applies a database dump to the database in one transaction.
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

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use Throwable;

final readonly class DatabaseRestorer
{
    private const string INSERT = 'INSERT INTO ';

    public function __construct(
        private Configuration $configuration,
        private DatabaseFamily $family,
        private TableKeys $tableKeys,
    ) {
    }

    /**
     * Replaces the rows of the tables of the manifest with the rows of the dump, in one transaction.
     *
     * @param resource $dump an uncompressed SQL stream
     * @return int number of rows inserted
     */
    public function restore(mixed $dump, BackupManifest $manifest): int
    {
        $targets = $this->targets($manifest);

        $this->assertTransactional(array_values($targets));
        $reader = new SqlStatementReader($manifest->backslashEscapes);
        $this->execute($this->family->beginTransaction());

        try {
            $this->matchSession($manifest->backslashEscapes);
            foreach ($targets as $target) {
                $this->execute('DELETE FROM ' . $target);
            }

            $inserted = 0;
            $identityTable = null;
            foreach ($reader->statements($dump) as $statement) {
                $insert = InsertStatement::parse($statement, $manifest->backslashEscapes);
                if (!array_key_exists($insert->table, $targets)) {
                    throw BackupException::unexpectedStatement($statement);
                }

                $target = $targets[$insert->table];
                $identityTable = $this->switchIdentityInsert($identityTable, $target);
                $this->execute(self::INSERT . $target . $insert->afterTable);
                ++$inserted;
            }

            if ($inserted !== $manifest->statements) {
                throw BackupException::incompleteDump($manifest->statements, $inserted);
            }

            $this->switchIdentityInsert($identityTable, null);
            $this->resetSequences(array_values($targets));
            $this->execute('COMMIT');
        } catch (Throwable $throwable) {
            $this->rollBack();
            throw $throwable instanceof BackupException
                ? $throwable
                : BackupException::statementFailed('', $throwable->getMessage());
        }

        return $inserted;
    }

    /**
     * @return array<string, string> table name in the backup => table name in this installation
     */
    public function targets(BackupManifest $manifest): array
    {
        $targets = [];
        foreach ($manifest->tables as $table) {
            $targets[$table] = $this->targetTable($table, $manifest->tablePrefix);
        }

        return $targets;
    }

    private function targetTable(string $table, string $sourcePrefix): string
    {
        if (preg_match('/^\w+\z/', $table) !== 1 || !str_starts_with($table, $sourcePrefix)) {
            throw BackupException::invalidManifest(sprintf(
                'the table "%s" does not carry the table prefix "%s".',
                $table,
                $sourcePrefix,
            ));
        }

        return Database::getTablePrefix() . substr($table, strlen($sourcePrefix));
    }

    /**
     * MySQL and MariaDB commit a DELETE on a MyISAM or Aria table at once, so a failed restore
     * would leave such a table empty although the transaction is rolled back.
     *
     * @param list<string> $tables
     */
    private function assertTransactional(array $tables): void
    {
        if ($this->family !== DatabaseFamily::Mysql || $tables === []) {
            return;
        }

        $query = sprintf('SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES '
        . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s)', implode(', ', array_map(
            static fn(string $table): string => "'" . $table . "'",
            $tables,
        )));
        $database = $this->configuration->getDb();
        try {
            $result = $database->query($query);
        } catch (Throwable $throwable) {
            throw BackupException::engineCheckFailed($throwable->getMessage());
        }

        if ($result === false || $result === null) {
            throw BackupException::engineCheckFailed($database->error());
        }

        $nonTransactional = [];
        while (is_array($row = $database->fetchArray($result)) && $row !== []) {
            /** @var mixed $engine */
            $engine = $row['engine'] ?? null;
            if (is_string($engine) && strtolower($engine) !== 'innodb') {
                $nonTransactional[] = (string) ($row['table_name'] ?? '');
            }
        }

        if ($nonTransactional !== []) {
            throw BackupException::nonTransactionalTables($nonTransactional);
        }
    }

    /**
     * Makes the session read string literals the way the dump was written. The manifest
     * guarantees that only a MySQL dump uses backslash escapes.
     */
    private function matchSession(bool $backslashEscapes): void
    {
        if ($this->family === DatabaseFamily::Pgsql) {
            // SET LOCAL: with a connection pooler, only the transaction is sure to stay on one connection.
            $this->execute('SET LOCAL standard_conforming_strings = on');
            return;
        }

        if ($this->family !== DatabaseFamily::Mysql) {
            return;
        }

        $sqlMode = $this->sessionSqlMode();
        $modes = array_values(array_filter(
            explode(',', $sqlMode),
            static fn(string $mode): bool => $mode !== '' && $mode !== 'NO_BACKSLASH_ESCAPES',
        ));
        if (!$backslashEscapes) {
            $modes[] = 'NO_BACKSLASH_ESCAPES';
        }

        $wanted = implode(',', $modes);
        if ($wanted !== $sqlMode) {
            $this->execute(sprintf("SET SESSION sql_mode = '%s'", $wanted));
        }
    }

    private function sessionSqlMode(): string
    {
        $database = $this->configuration->getDb();
        $query = 'SELECT @@SESSION.sql_mode';
        try {
            /** @var mixed $sqlMode */
            $sqlMode = $database->fetchRow($database->query($query));
        } catch (Throwable $throwable) {
            throw BackupException::statementFailed($query, $throwable->getMessage());
        }

        // Mode names are upper-case words, some with digits (MYSQL40); anything else must not reach the SET statement.
        if (!is_string($sqlMode) || preg_match('/^[A-Z0-9_,]*\z/', strtoupper($sqlMode)) !== 1) {
            throw BackupException::statementFailed($query, 'the SQL mode of the session cannot be read');
        }

        return strtoupper($sqlMode);
    }

    /**
     * SQL Server only accepts explicit values for an identity column while IDENTITY_INSERT is
     * on, and only for one table at a time.
     */
    private function switchIdentityInsert(?string $current, ?string $next): ?string
    {
        if ($this->family !== DatabaseFamily::Sqlsrv) {
            return null;
        }

        $nextIdentityTable = $next !== null && $this->autoIncrementColumn($next) !== null ? $next : null;
        if ($current === $nextIdentityTable) {
            return $current;
        }

        if ($current !== null) {
            $this->execute(sprintf('SET IDENTITY_INSERT %s OFF', $current));
        }

        if ($nextIdentityTable !== null) {
            $this->execute(sprintf('SET IDENTITY_INSERT %s ON', $nextIdentityTable));
        }

        return $nextIdentityTable;
    }

    /**
     * PostgreSQL sequences do not follow explicitly inserted values; without this the next
     * insert of the application would reuse an id. setval() is not undone by a rollback, so a
     * sequence is only ever raised: after a failed restore it still covers the rows that stay.
     *
     * @param list<string> $tables
     */
    private function resetSequences(array $tables): void
    {
        if ($this->family !== DatabaseFamily::Pgsql) {
            return;
        }

        foreach ($tables as $table) {
            $column = $this->autoIncrementColumn($table);
            if ($column === null) {
                continue;
            }

            $sequence = sprintf("pg_get_serial_sequence('%s', '%s')", $table, $column);
            // GREATEST skips NULL, the last value of a sequence that was never used.
            $this->execute(sprintf(
                'SELECT setval(%s, GREATEST(COALESCE((SELECT MAX(%s) FROM %s), 1), pg_sequence_last_value(%s::regclass)))',
                $sequence,
                $column,
                $table,
                $sequence,
            ));
        }
    }

    private function autoIncrementColumn(string $table): ?string
    {
        return $this->tableKeys->autoIncrementColumn(substr($table, strlen(Database::getTablePrefix())));
    }

    private function execute(string $query): void
    {
        $database = $this->configuration->getDb();
        try {
            $result = $database->query($query);
        } catch (Throwable $throwable) {
            throw BackupException::statementFailed($query, $throwable->getMessage());
        }

        if ($result === false || $result === null) {
            throw BackupException::statementFailed($query, $database->error());
        }
    }

    private function rollBack(): void
    {
        try {
            $this->configuration->getDb()->query('ROLLBACK');
        } catch (Throwable) {
            // The original failure is the one to report.
            return;
        }
    }
}
