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
     * Replaces the rows of the given tables with the rows of the dump, in one transaction.
     *
     * @param resource $dump an uncompressed SQL stream
     * @param list<string> $tables table names as the backup knows them, with the source prefix
     * @return int number of rows inserted
     */
    public function restore(mixed $dump, array $tables, string $sourcePrefix): int
    {
        // Source table name => table name in this installation
        $targets = [];
        foreach ($tables as $table) {
            $targets[$table] = $this->targetTable($table, $sourcePrefix);
        }

        $reader = new SqlStatementReader($this->family->usesBackslashEscapes());
        $this->execute($this->family->beginTransaction());

        try {
            foreach ($targets as $target) {
                $this->execute('DELETE FROM ' . $target);
            }

            $inserted = 0;
            $identityTable = null;
            foreach ($reader->statements($dump) as $statement) {
                $target = $this->targetOf($statement, $targets, $reader);
                $identityTable = $this->switchIdentityInsert($identityTable, $target);
                $source = (string) array_search($target, $targets, strict: true);
                $this->execute(self::INSERT . $target . substr($statement, strlen(self::INSERT . $source)));
                ++$inserted;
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
     * Only "INSERT INTO <table of the backup> ..." is allowed, as one single statement.
     *
     * @param array<string, string> $targets
     */
    private function targetOf(string $statement, array $targets, SqlStatementReader $reader): string
    {
        $matches = [];
        if (
            preg_match('/^INSERT INTO (\w+) \(/', $statement, $matches) !== 1
            || !array_key_exists($matches[1], $targets)
        ) {
            throw BackupException::unexpectedStatement($statement);
        }

        // A semicolon outside a string literal would start a second statement.
        $inString = false;
        foreach (explode(';', $statement, -1) as $piece) {
            $inString = $reader->endsInsideStringLiteral($piece, $inString);
            if (!$inString) {
                throw BackupException::unexpectedStatement($statement);
            }
        }

        return $targets[$matches[1]];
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
