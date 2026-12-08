<?php

/**
 * Writes the database part of a backup set as a gzip-compressed stream of INSERT statements.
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
use phpMyFAQ\Database\DatabaseHelper;
use Throwable;

final readonly class DatabaseDumper
{
    public const string PART_NAME = 'database.sql.gz';

    /** Tables whose rows only describe work in progress; the same list the admin backup leaves out. */
    private const array TRANSIENT_TABLES = [
        'faqjobs',
        'faqscheduler_tasks',
        'faqoauth_access_tokens',
        'faqoauth_auth_codes',
        'faqoauth_refresh_tokens',
    ];

    public function __construct(
        private Configuration $configuration,
        private DatabaseHelper $databaseHelper,
        private TableKeys $tableKeys,
        private DatabaseFamily $family,
        private int $pageSize = 1000,
    ) {
    }

    /**
     * @return list<string> the tables of this installation, with the table prefix
     */
    public function tables(): array
    {
        $prefix = Database::getTablePrefix();
        $tables = [];
        foreach ($this->configuration->getDb()->getTableNames($prefix) as $table) {
            $table = trim($table);
            if (preg_match('/^\w+\z/', $table) !== 1) {
                continue;
            }

            if (in_array($this->withoutPrefix($table), self::TRANSIENT_TABLES, strict: true)) {
                continue;
            }

            $tables[] = $table;
        }

        return $tables;
    }

    /**
     * Writes the rows of the tables as gzip-compressed INSERT statements. Memory use is bounded
     * by one page of rows for a table with a primary key.
     *
     * @param list<string> $tables
     */
    public function dump(array $tables, string $targetFile): DatabaseDump
    {
        $backslashEscapes = $this->prepareSession();
        $writer = GzipWriter::open($targetFile);

        try {
            $statements = 0;
            foreach ($tables as $table) {
                $statements += $this->dumpTable($table, $writer);
            }

            $writer->finish();
        } finally {
            $writer->close();
        }

        return new DatabaseDump(BackupPart::fromFile(self::PART_NAME, $targetFile), $statements, $backslashEscapes);
    }

    /**
     * Fixes or reads how the session escapes string literals, which the manifest records for the restore.
     *
     * @return bool whether a backslash in a string literal of the dump is an escape character
     */
    private function prepareSession(): bool
    {
        return match ($this->family) {
            DatabaseFamily::Pgsql => $this->pinStandardConformingStrings(),
            DatabaseFamily::Mysql => $this->sessionUsesBackslashEscapes(),
            DatabaseFamily::Sqlite, DatabaseFamily::Sqlsrv => false,
        };
    }

    /**
     * pg_escape_string() doubles backslashes on a session without standard_conforming_strings.
     */
    private function pinStandardConformingStrings(): false
    {
        $this->sessionQuery('SET standard_conforming_strings = on');

        return false;
    }

    private function sessionUsesBackslashEscapes(): bool
    {
        $database = $this->configuration->getDb();
        $query = 'SELECT @@SESSION.sql_mode';

        /** @var mixed $sqlMode */
        $sqlMode = $database->fetchRow($this->sessionQuery($query));
        if (!is_string($sqlMode)) {
            throw BackupException::sessionNotPrepared($query, 'the SQL mode of the session cannot be read');
        }

        return !str_contains(strtoupper($sqlMode), 'NO_BACKSLASH_ESCAPES');
    }

    private function sessionQuery(string $query): mixed
    {
        $database = $this->configuration->getDb();
        try {
            $result = $database->query($query);
        } catch (Throwable $throwable) {
            throw BackupException::sessionNotPrepared($query, $throwable->getMessage());
        }

        if ($result === false || $result === null) {
            throw BackupException::sessionNotPrepared($query, $database->error());
        }

        return $result;
    }

    /**
     * @return int number of rows written
     */
    private function dumpTable(string $table, GzipWriter $writer): int
    {
        $writer->write('-- Table: ' . $table . "\n");

        $primaryKey = $this->tableKeys->primaryKey($this->withoutPrefix($table));
        if ($primaryKey === []) {
            // Without a key there is no stable order to page by.
            return $this->writeRows($table, 'SELECT * FROM ' . $table, 0, 0, $writer);
        }

        $query = sprintf('SELECT * FROM %s ORDER BY %s', $table, implode(', ', $primaryKey));
        $offset = 0;
        do {
            $written = $this->writeRows($table, $query, $offset, $this->pageSize, $writer);
            $offset += $written;
        } while ($written === $this->pageSize);

        return $offset;
    }

    /**
     * @return int number of rows written
     */
    private function writeRows(string $table, string $query, int $offset, int $rowCount, GzipWriter $writer): int
    {
        $database = $this->configuration->getDb();
        try {
            $result = $database->query($query, $offset, $rowCount);
        } catch (Throwable $throwable) {
            throw BackupException::tableUnreadable($table, $throwable->getMessage());
        }

        if ($result === false || $result === null) {
            throw BackupException::tableUnreadable($table, $database->error());
        }

        $written = 0;
        while (true) {
            $row = $database->fetchArray($result);
            if ($row === false || $row === null || $row === []) {
                break;
            }

            $writer->write($this->databaseHelper->buildInsertQuery($row, $table) . "\n");
            ++$written;
        }

        return $written;
    }

    private function withoutPrefix(string $table): string
    {
        $prefix = Database::getTablePrefix();

        return $prefix !== '' && str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;
    }
}
