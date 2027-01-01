<?php

/**
 * Raised when a backup cannot be created, verified or restored.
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

use RuntimeException;

final class BackupException extends RuntimeException
{
    public static function invalidId(string $value): self
    {
        return new self(sprintf('Invalid backup id "%s". Run phpmyfaq:backup:list to see the available ids.', $value));
    }

    public static function invalidPart(string $reason): self
    {
        return new self('Invalid backup part: ' . $reason);
    }

    public static function invalidManifest(string $reason): self
    {
        return new self('The backup manifest is invalid: ' . $reason);
    }

    public static function manifestMissing(string $id): self
    {
        return new self(sprintf(
            'Backup "%s" does not exist or is incomplete: it has no manifest. Run phpmyfaq:backup:list.',
            $id,
        ));
    }

    public static function partMissing(string $id, string $part): self
    {
        return new self(sprintf('Backup "%s" is damaged: the part "%s" is missing.', $id, $part));
    }

    public static function checksumMismatch(string $part): self
    {
        return new self(sprintf(
            'The part "%s" is corrupted: its size or checksum differs from the manifest. Use another backup.',
            $part,
        ));
    }

    public static function signatureMismatch(string $id): self
    {
        return new self(sprintf(
            'The signature of backup "%s" does not match the signing key of this installation. '
            . 'The backup was modified or was created with another key. Nothing was restored.',
            $id,
        ));
    }

    public static function signingKeyMissing(string $file): self
    {
        return new self(sprintf(
            'The signing key %s does not exist, so the backup cannot be verified. Copy the key file of the '
            . 'installation that created the backup to that path, or pass --skip-signature to restore '
            . 'with checksum verification only.',
            $file,
        ));
    }

    public static function signingKeyUnusable(string $file): self
    {
        return new self(sprintf(
            'The signing key %s cannot be read or written, or does not hold 64 hexadecimal characters.',
            $file,
        ));
    }

    public static function schemaVersionMismatch(string $backup, string $installed): self
    {
        return new self(sprintf(
            'The backup was created with schema version %s, this installation has %s. Restore into a matching '
            . 'phpMyFAQ version, or pass --force-version to restore anyway.',
            $backup,
            $installed,
        ));
    }

    public static function databaseTypeMismatch(string $backup, string $installed): self
    {
        return new self(sprintf(
            'The backup was created on a %s database, this installation uses %s. Backups cannot be restored '
            . 'across database types.',
            $backup,
            $installed,
        ));
    }

    /**
     * @param list<string> $tables
     */
    public static function foreignTables(array $tables): self
    {
        return new self(sprintf('The backup lists tables that this installation does not back up: %s. Nothing was restored.', implode(
            ', ',
            $tables,
        )));
    }

    public static function unsupportedDatabase(string $driverType): self
    {
        return new self(sprintf('Backups do not support the database driver "%s".', $driverType));
    }

    public static function tableUnreadable(string $table, string $reason): self
    {
        return new self(sprintf('The table %s cannot be read: %s', $table, $reason));
    }

    /**
     * @param list<string> $tables
     */
    public static function nonTransactionalTables(array $tables): self
    {
        return new self(sprintf(
            'Nothing was restored: the tables %s do not use the InnoDB engine, so a failed restore could not be '
            . 'rolled back. Convert them first: %s',
            implode(', ', $tables),
            implode(' ', array_map(static fn(string $table): string => sprintf(
                'ALTER TABLE %s ENGINE=InnoDB;',
                $table,
            ), $tables)),
        ));
    }

    public static function engineCheckFailed(string $reason): self
    {
        return new self(sprintf('Nothing was restored: the storage engines of the tables cannot be read: %s', $reason));
    }

    public static function sessionNotPrepared(string $statement, string $reason): self
    {
        return new self(sprintf(
            'The database session cannot be prepared for the dump: %s. Statement: %s',
            $reason,
            $statement,
        ));
    }

    public static function statementFailed(string $statement, string $reason): self
    {
        return new self(sprintf(
            'The restore was rolled back because a statement failed: %s. Statement: %s',
            $reason,
            mb_strimwidth($statement, start: 0, width: 200, trim_marker: '...'),
        ));
    }

    public static function unexpectedStatement(string $statement): self
    {
        return new self(sprintf('The restore was rolled back: the dump contains a statement that is not an INSERT into a table '
        . 'of the backup: %s', mb_strimwidth($statement, start: 0, width: 200, trim_marker: '...')));
    }

    public static function incompleteDump(int $expected, int $found): self
    {
        return new self(sprintf(
            'The restore was rolled back: the manifest lists %d statements, the database dump holds %d. '
            . 'The dump is incomplete; use another backup.',
            $expected,
            $found,
        ));
    }

    public static function temporaryFileFailed(string $reason): self
    {
        return new self('A temporary file could not be written: ' . $reason);
    }

    public static function unsafeArchiveEntry(string $entry): self
    {
        return new self(sprintf('The files archive contains an entry that must not be extracted: %s', $entry));
    }

    public static function filesNotRestored(string $reason): self
    {
        return new self(sprintf(
            'The database was restored, the files were not: %s. Fix the cause and run the restore again; '
            . 'it replaces the database once more and then writes the files.',
            $reason,
        ));
    }

    public static function archiveFailed(string $reason): self
    {
        return new self('The files archive failed: ' . $reason);
    }
}
