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
 * @copyright 2026 phpMyFAQ Team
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
        // Source table name => table name in this installation
        $targets = [];
        foreach ($manifest->tables as $table) {
            $targets[$table] = $this->targetTable($table, $manifest->tablePrefix);
        }

        $backslashEscapes = $this->prepareSession();
        $reader = new SqlStatementReader($backslashEscapes);
        $this->execute($this->family->beginTransaction());

        try {
            foreach ($targets as $target) {
                $this->execute('DELETE FROM ' . $target);
            }

            $inserted = 0;
            $identityTable = null;
            foreach ($reader->statements($dump) as $statement) {
                $insert = InsertStatement::parse($statement, $backslashEscapes);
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
     * Makes the server read string literals the way InsertStatement does, and tells how that is.
     *
     * @return bool whether a backslash in a string literal is an escape character
     */
    private function prepareSession(): bool
    {
        if ($this->family === DatabaseFamily::Pgsql) {
            $this->execute('SET standard_conforming_strings = on');

            return false;
        }

        if ($this->family !== DatabaseFamily::Mysql) {
            return false;
        }

        $database = $this->configuration->getDb();
        $query = 'SELECT @@SESSION.sql_mode';
        try {
            /** @var mixed $sqlMode */
            $sqlMode = $database->fetchRow($database->query($query));
        } catch (Throwable $throwable) {
            throw BackupException::statementFailed($query, $throwable->getMessage());
        }

        if (!is_string($sqlMode)) {
            throw BackupException::statementFailed($query, 'the SQL mode of the session cannot be read');
        }

        return !str_contains(strtoupper($sqlMode), 'NO_BACKSLASH_ESCAPES');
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
     * insert of the application would reuse an id.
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

            $this->execute(sprintf(
                "SELECT setval(pg_get_serial_sequence('%s', '%s'), COALESCE((SELECT MAX(%s) FROM %s), 1))",
                $table,
                $column,
                $column,
                $table,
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
