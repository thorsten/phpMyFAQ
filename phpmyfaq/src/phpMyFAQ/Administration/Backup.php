<?php

/**
 * Provides methods for phpMyFAQ backups
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2022-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2022-10-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Administration;

use DateTimeImmutable;
use phpMyFAQ\Administration\Backup\BackupExecuteResult;
use phpMyFAQ\Administration\Backup\BackupExportResult;
use phpMyFAQ\Administration\Backup\BackupParseResult;
use phpMyFAQ\Administration\Backup\BackupRepository;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Database;
use phpMyFAQ\Database\DatabaseHelper;
use phpMyFAQ\Database\Mysqli;
use phpMyFAQ\Database\PdoMysql;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Strings;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SodiumException;
use ZipArchive;

/**
 * Class Backup
 *
 * @package phpMyFAQ
 */
readonly class Backup
{
    /**
     * Tables left out of the data backup: queued jobs would run a second time after a restore,
     * and restored OAuth tokens and authorization codes would revive revoked or expired access.
     */
    private const array TRANSIENT_TABLES = [
        'faqjobs',
        'faqscheduler_tasks',
        'faqoauth_access_tokens',
        'faqoauth_auth_codes',
        'faqoauth_refresh_tokens',
    ];

    private BackupRepository $backupRepository;

    /**
     * Constructor.
     */
    public function __construct(
        private Configuration $configuration,
        private DatabaseHelper $databaseHelper,
    ) {
        $this->backupRepository = new BackupRepository($this->configuration);
    }

    /**
     * Returns last backup date (formatted) and whether it's older than 30 days.
     *
     * @return array{lastBackupDate: ?string, isBackupOlderThan30Days: bool}
     */
    public function getLastBackupInfo(): array
    {
        $lastBackupDateFormatted = null;
        try {
            $backups = $this->getRepository()->getAll();
            $lastBackup = $backups[0] ?? null;

            if ($lastBackup === null || !property_exists($lastBackup, 'created') || $lastBackup->created === null) {
                $isBackupOlderThan30Days = true;
                return [
                    'lastBackupDate' => $lastBackupDateFormatted,
                    'isBackupOlderThan30Days' => $isBackupOlderThan30Days,
                ];
            }

            $createdRaw = (string) $lastBackup->created;
            $createdDate = DateTimeImmutable::createFromFormat(format: 'Y-m-d H:i:s', datetime: $createdRaw);
            $createdDate = $createdDate === false ? null : $createdDate;
            if ($createdDate === null) {
                $isBackupOlderThan30Days = true;
                return [
                    'lastBackupDate' => $lastBackupDateFormatted,
                    'isBackupOlderThan30Days' => $isBackupOlderThan30Days,
                ];
            }

            $lastBackupDateFormatted = $createdDate->format(format: 'Y-m-d H:i:s');
            $threshold = new DateTimeImmutable(datetime: '-30 days');
            $isBackupOlderThan30Days = $createdDate < $threshold;
        } catch (\Throwable) {
            $isBackupOlderThan30Days = true;
        }

        return [
            'lastBackupDate' => $lastBackupDateFormatted,
            'isBackupOlderThan30Days' => $isBackupOlderThan30Days,
        ];
    }

    /**
     * @throws SodiumException
     */
    public function createBackup(string $backupType, string $backupFile): string
    {
        $backupDate = date(format: 'Y-m-d-H-i-s');

        $fileNamePrefix = Database::getTablePrefix() !== '' ? Database::getTablePrefix() . '.phpmyfaq' : 'phpmyfaq';
        $fileName = sprintf('%s-%s.%s.sql', $fileNamePrefix, $backupType, $backupDate);

        $authKey = sodium_crypto_auth_keygen();
        $authCode = sodium_crypto_auth($backupFile, $authKey);

        // persist backup metadata via repository
        $this->getRepository()->add($fileName, sodium_bin2hex($authKey), sodium_bin2hex($authCode), $backupDate);

        return $fileName;
    }

    /**
     * Removes the stored metadata of a backup file that was deleted.
     */
    public function deleteBackupRecord(string $fileName): bool
    {
        return $this->getRepository()->deleteByFilename($fileName);
    }

    /**
     * @throws SodiumException
     */
    public function verifyBackup(string $backup, string $backupFileName): bool
    {
        $row = $this->getRepository()->findByFilename($backupFileName);
        if ($row !== null) {
            return sodium_crypto_auth_verify(
                sodium_hex2bin((string) $row->authcode),
                $backup,
                sodium_hex2bin((string) $row->authkey),
            );
        }

        return false;
    }

    public function backupHeader(string $tableNames): string
    {
        return implode(separator: "\r\n", array: $this->getBackupHeader($tableNames));
    }

    public function tableBackupQueries(string $tableName): string
    {
        return implode(separator: "\r\n", array: $this->databaseHelper->buildInsertQueries(
            'SELECT * FROM ' . $tableName,
            $tableName,
        ));
    }

    public function generateBackupQueries(string $tableNames): string
    {
        $backup = $this->backupHeader($tableNames);

        foreach (explode(separator: ' ', string: $tableNames) as $tableName) {
            if ('' === $tableName) {
                continue;
            }

            $backup .= $this->tableBackupQueries($tableName);
        }

        return $backup;
    }

    private function holdsTransientData(string $table): bool
    {
        return in_array(
            $table,
            array_map(static fn(string $name): string => Database::getTablePrefix() . $name, self::TRANSIENT_TABLES),
            strict: true,
        );
    }

    /**
     * @throws \Exception
     */
    public function getBackupTableNames(BackupType $backupType): string
    {
        $tables = $this->configuration->getDb()->getTableNames(Database::getTablePrefix());
        $tableNames = '';

        switch ($backupType) {
            case BackupType::BACKUP_TYPE_DATA:
                foreach ($tables as $table) {
                    if (Database::getTablePrefix() . 'faqadminlog' === trim($table)) {
                        continue;
                    }

                    if (Database::getTablePrefix() . 'faqsessions' === trim($table)) {
                        continue;
                    }

                    if ($this->holdsTransientData(trim($table))) {
                        continue;
                    }

                    $tableNames .= $table . ' ';
                }

                break;
            case BackupType::BACKUP_TYPE_LOGS:
                foreach ($tables as $table) {
                    if (
                        Database::getTablePrefix() . 'faqadminlog' !== trim($table)
                        && Database::getTablePrefix() . 'faqsessions' !== trim($table)
                    ) {
                        continue;
                    }

                    $tableNames .= $table . ' ';
                }

                break;
            case BackupType::BACKUP_TYPE_CONTENT:
                throw new \Exception(message: 'To be implemented');
        }

        return $tableNames;
    }

    /**
     * Returns the backup file header
     * @return string[]
     */
    private function getBackupHeader(string $tableNames): array
    {
        return [
            sprintf(
                '-- pmf%s: %s',
                substr(string: $this->configuration->getVersion(), offset: 0, length: 3),
                $tableNames,
            ),
            '-- DO NOT REMOVE THE FIRST LINE!',
            '-- pmftableprefix: ' . Database::getTablePrefix(),
            '-- DO NOT REMOVE THE LINES ABOVE!',
            '-- Otherwise this backup will be broken.',
        ];
    }

    /**
     * Creates a ZipArchive of the content-folder in a temporary, non-web-accessible location.
     * The caller is responsible for removing the returned file.
     *
     * @throws \Exception
     */
    public function createContentFolderBackup(): string
    {
        $zipFile = tempnam(directory: sys_get_temp_dir(), prefix: 'pmf_content_backup_');
        if ($zipFile === false) {
            throw new Exception(message: 'Error while creating temporary file for ZipArchive');
        }

        $zipArchive = new ZipArchive();
        if (true !== $zipArchive->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            unlink($zipFile);
            throw new Exception(message: 'Error while creating ZipArchive');
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(PMF_CONTENT_DIR),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->isDir()) {
                continue;
            }

            $filePath = $file->getRealPath();
            if ($filePath === false) {
                continue;
            }

            $relativePath = substr($filePath, strlen(PMF_CONTENT_DIR) + 1);
            $zipArchive->addFile($filePath, $relativePath);
        }

        $zipArchive->close();

        return $zipFile;
    }

    /**
     * Creates a backup for the given type and returns filename + content.
     *
     * @throws SodiumException
     * @throws \Exception
     *
     */
    public function export(BackupType $backupType): BackupExportResult
    {
        $tableNames = $this->getBackupTableNames($backupType);

        $backupContent = $this->generateBackupQueries($tableNames);

        $fileName = $this->createBackup($backupType->value, $backupContent);

        return new BackupExportResult($fileName, $backupContent);
    }

    /**
     * Parses a backup file, checks the version and creates SQL queries + table prefix.
     *
     * @throws Exception
     */
    public function parseBackupFile(string $filePath, string $currentVersion): BackupParseResult
    {
        $handle = fopen($filePath, mode: 'r');
        if (false === $handle) {
            throw new Exception(message: sprintf('Cannot open backup file "%s".', $filePath));
        }

        $firstLine = fgets($handle, length: 65_536);
        if (false === $firstLine) {
            fclose($handle);
            throw new Exception(message: 'Empty backup file.');
        }

        $versionFound = Strings::substr(string: $firstLine, start: 0, length: 9);

        $versionExpected = '-- pmf' . substr(string: $currentVersion, offset: 0, length: 3);

        // Tabellen aus der ersten Zeile extrahieren
        $tablesLine = trim(Strings::substr(string: $firstLine, start: 11));
        $tables = explode(separator: ' ', string: $tablesLine);

        $queries = [];
        foreach ($tables as $table) {
            if ('' === $table) {
                continue;
            }

            $queries[] = sprintf('DELETE FROM %s', $table);
        }

        $tablePrefix = '';
        $currentQuery = '';
        $inString = false;
        $backslashEscapes = $this->usesBackslashEscapes();
        $backupPrefixPattern = '-- pmftableprefix:';

        while (true) {
            // Whole lines: a chunk border could split a '' or \' pair
            $line = fgets($handle);
            if ($line === false) {
                break;
            }

            // Comments and blank lines are only what they look like outside a string literal:
            // a stored text may well contain an empty line or one starting with "--" or "#".
            if (!$inString) {
                $trimmedLine = trim($line);

                if (str_starts_with($trimmedLine, $backupPrefixPattern)) {
                    $tablePrefix = trim(substr($trimmedLine, strlen($backupPrefixPattern)));

                    continue;
                }

                // Skip comment lines (-- or # at start of line) and empty lines
                if ($trimmedLine === '' || str_starts_with($trimmedLine, '--') || str_starts_with($trimmedLine, '#')) {
                    continue;
                }
            }

            // Accumulate lines to handle multi-line SQL statements
            $currentQuery .= $line;
            $inString = $this->endsInsideStringLiteral($line, $inString, $backslashEscapes);

            // The statement is complete when it ends with ; outside a string literal
            if (!$inString && str_ends_with(rtrim($currentQuery), ';')) {
                $queries[] = trim(rtrim(trim($currentQuery), characters: ';'));
                $currentQuery = '';
            }
        }

        // Handle any remaining incomplete query
        $remainingQuery = trim($currentQuery);
        if ($remainingQuery !== '' && $remainingQuery !== ';') {
            $queries[] = rtrim($remainingQuery, characters: ';');
        }

        fclose($handle);

        $versionMatches = $versionFound === $versionExpected;

        return new BackupParseResult(
            versionMatches: $versionMatches,
            versionFound: $versionFound,
            versionExpected: $versionExpected,
            queries: $queries,
            tablePrefix: $tablePrefix,
        );
    }

    /**
     * Executes the given backup queries with the correct table prefix.
     */
    public function executeBackupQueries(array $queries, string $tablePrefix): BackupExecuteResult
    {
        $databaseDriver = $this->configuration->getDb();

        $ok = 0;
        $failed = 0;
        $lastErrorQuery = null;
        $lastErrorReason = null;

        foreach ($queries as $query) {
            $alignedQuery = $this->databaseHelper::alignTablePrefix(
                (string) $query,
                $tablePrefix,
                Database::getTablePrefix(),
            );

            $result = $databaseDriver->query($alignedQuery);
            if (!$result) {
                ++$failed;
                $lastErrorQuery = $alignedQuery;
                $lastErrorReason = $databaseDriver->error();

                continue;
            }

            ++$ok;
        }

        return new BackupExecuteResult(
            queriesOk: $ok,
            queriesFailed: $failed,
            lastErrorQuery: $lastErrorQuery,
            lastErrorReason: $lastErrorReason,
        );
    }

    private function getRepository(): BackupRepository
    {
        return $this->backupRepository;
    }

    /**
     * Only MySQL and MariaDB escape with backslashes (see the escape() methods of the drivers that
     * DatabaseHelper::buildInsertQueries() uses). Everywhere else a backslash is plain data, so a
     * value ending in one is followed by the quote that closes the string literal.
     */
    private function usesBackslashEscapes(): bool
    {
        $databaseDriver = $this->configuration->getDb();

        return $databaseDriver instanceof Mysqli || $databaseDriver instanceof PdoMysql;
    }

    /**
     * Follows the string literals of one line of SQL and tells whether the line ends inside one.
     *
     * @param bool $inString Whether the line starts inside a string literal
     */
    private function endsInsideStringLiteral(string $line, bool $inString, bool $backslashEscapes): bool
    {
        $length = strlen($line);

        for ($i = 0; $i < $length; ++$i) {
            $char = $line[$i];

            // A backslash escapes the next character, whatever it is: two backslashes are one
            // backslash and leave a following quote alone, backslash-quote does not end the string.
            if ($inString && $backslashEscapes && $char === '\\') {
                ++$i;
                continue;
            }

            if ($char !== "'") {
                continue;
            }

            if (!$inString) {
                $inString = true;
                continue;
            }

            // Double single quote escape ('')
            if (($i + 1) < $length && $line[$i + 1] === "'") {
                ++$i;
                continue;
            }

            $inString = false;
        }

        return $inString;
    }
}
