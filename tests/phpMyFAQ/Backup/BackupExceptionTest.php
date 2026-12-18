<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(BackupException::class)]
final class BackupExceptionTest extends TestCase
{
    /** @return iterable<string, array{Closure(): BackupException, string}> */
    public static function messages(): iterable
    {
        yield 'invalidId' => [
            static fn(): BackupException => BackupException::invalidId('nope'),
            'Invalid backup id "nope". Run phpmyfaq:backup:list to see the available ids.',
        ];
        yield 'invalidPart' => [static fn(): BackupException => BackupException::invalidPart('bad name'), 'Invalid backup part: bad name'];
        yield 'invalidManifest' => [
            static fn(): BackupException => BackupException::invalidManifest('no tables'),
            'The backup manifest is invalid: no tables',
        ];
        yield 'manifestMissing' => [
            static fn(): BackupException => BackupException::manifestMissing('20261208-133005-0a1b2c3d'),
            'Backup "20261208-133005-0a1b2c3d" does not exist or is incomplete: it has no manifest. '
            . 'Run phpmyfaq:backup:list.',
        ];
        yield 'partMissing' => [
            static fn(): BackupException => BackupException::partMissing('20261208-133005-0a1b2c3d', 'files.zip'),
            'Backup "20261208-133005-0a1b2c3d" is damaged: the part "files.zip" is missing.',
        ];
        yield 'checksumMismatch' => [
            static fn(): BackupException => BackupException::checksumMismatch('database.sql.gz'),
            'The part "database.sql.gz" is corrupted: its size or checksum differs from the manifest. '
            . 'Use another backup.',
        ];
        yield 'signatureMismatch' => [
            static fn(): BackupException => BackupException::signatureMismatch('20261208-133005-0a1b2c3d'),
            'The signature of backup "20261208-133005-0a1b2c3d" does not match the signing key of this '
            . 'installation. The backup was modified or was created with another key. Nothing was restored.',
        ];
        yield 'signingKeyMissing' => [
            static fn(): BackupException => BackupException::signingKeyMissing('/keys/backup.key'),
            'The signing key /keys/backup.key does not exist, so the backup cannot be verified. Copy the key file '
            . 'of the installation that created the backup to that path, or pass --skip-signature to restore '
            . 'with checksum verification only.',
        ];
        yield 'signingKeyUnusable' => [
            static fn(): BackupException => BackupException::signingKeyUnusable('/keys/backup.key'),
            'The signing key /keys/backup.key cannot be read or written, or does not hold 64 hexadecimal characters.',
        ];
        yield 'schemaVersionMismatch' => [
            static fn(): BackupException => BackupException::schemaVersionMismatch('4.2.0', '4.3.0'),
            'The backup was created with schema version 4.2.0, this installation has 4.3.0. Restore into a '
            . 'matching phpMyFAQ version, or pass --force-version to restore anyway.',
        ];
        yield 'databaseTypeMismatch' => [
            static fn(): BackupException => BackupException::databaseTypeMismatch('mysql', 'pgsql'),
            'The backup was created on a mysql database, this installation uses pgsql. Backups cannot be '
            . 'restored across database types.',
        ];
        yield 'foreignTables' => [
            static fn(): BackupException => BackupException::foreignTables(['faqa', 'faqb']),
            'The backup lists tables that this installation does not back up: faqa, faqb. Nothing was restored.',
        ];
        yield 'unsupportedDatabase' => [
            static fn(): BackupException => BackupException::unsupportedDatabase('oci8'),
            'Backups do not support the database driver "oci8".',
        ];
        yield 'tableUnreadable' => [
            static fn(): BackupException => BackupException::tableUnreadable('faqdata', 'no such table'),
            'The table faqdata cannot be read: no such table',
        ];
        yield 'nonTransactionalTables' => [
            static fn(): BackupException => BackupException::nonTransactionalTables(['faqa', 'faqb']),
            'Nothing was restored: the tables faqa, faqb do not use the InnoDB engine, so a failed restore could '
            . 'not be rolled back. Convert them first: ALTER TABLE faqa ENGINE=InnoDB; '
            . 'ALTER TABLE faqb ENGINE=InnoDB;',
        ];
        yield 'engineCheckFailed' => [
            static fn(): BackupException => BackupException::engineCheckFailed('timeout'),
            'Nothing was restored: the storage engines of the tables cannot be read: timeout',
        ];
        yield 'sessionNotPrepared' => [
            static fn(): BackupException => BackupException::sessionNotPrepared('SET x = 1', 'denied'),
            'The database session cannot be prepared for the dump: denied. Statement: SET x = 1',
        ];
        yield 'statementFailed' => [
            static fn(): BackupException => BackupException::statementFailed('DELETE FROM faqa', 'locked'),
            'The restore was rolled back because a statement failed: locked. Statement: DELETE FROM faqa',
        ];
        yield 'unexpectedStatement' => [
            static fn(): BackupException => BackupException::unexpectedStatement('DROP TABLE faqa'),
            'The restore was rolled back: the dump contains a statement that is not an INSERT into a table of '
            . 'the backup: DROP TABLE faqa',
        ];
        yield 'incompleteDump' => [
            static fn(): BackupException => BackupException::incompleteDump(5, 3),
            'The restore was rolled back: the manifest lists 5 statements, the database dump holds 3. '
            . 'The dump is incomplete; use another backup.',
        ];
        yield 'temporaryFileFailed' => [
            static fn(): BackupException => BackupException::temporaryFileFailed('/tmp/x is full'),
            'A temporary file could not be written: /tmp/x is full',
        ];
        yield 'unsafeArchiveEntry' => [
            static fn(): BackupException => BackupException::unsafeArchiveEntry('../x'),
            'The files archive contains an entry that must not be extracted: ../x',
        ];
        yield 'filesNotRestored' => [
            static fn(): BackupException => BackupException::filesNotRestored('disk full'),
            'The database was restored, the files were not: disk full. Fix the cause and run the restore again; '
            . 'it replaces the database once more and then writes the files.',
        ];
        yield 'archiveFailed' => [
            static fn(): BackupException => BackupException::archiveFailed('no space'),
            'The files archive failed: no space',
        ];
    }

    #[DataProvider('messages')]
    public function testEachNamedConstructorStatesWhatWentWrongAndWhatToDo(
        Closure $create,
        string $expectedMessage,
    ): void {
        $exception = $create();
        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame($expectedMessage, $exception->getMessage());
    }

    public function testALongStatementIsCutInTheMessage(): void
    {
        $statement = 'INSERT INTO faqa VALUES (' . str_repeat('1', 500) . ')';
        $exceptions = [BackupException::statementFailed($statement, 'x'), BackupException::unexpectedStatement($statement)];

        foreach ($exceptions as $exception) {
            $this->assertStringContainsString(mb_strimwidth($statement, 0, 200, '...'), $exception->getMessage());
            $this->assertStringNotContainsString($statement, $exception->getMessage());
        }
    }
}
