<?php

/**
 * Creates, lists, restores and prunes backup sets.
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

use Closure;
use DateTimeImmutable;
use ErrorException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Storage\StorageException;
use phpMyFAQ\System;
use Throwable;

final readonly class BackupService
{
    /** An incomplete set younger than this may belong to a backup that is still running. */
    private const string INCOMPLETE_SET_GRACE = '-24 hours';

    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param Closure(): FilesArchiver $archiver resolved only when files are archived or restored, so that
     *                                           an attachment storage that cannot be built does not stop
     *                                           listing, pruning or a backup of the database alone
     * @param (Closure(): DateTimeImmutable)|null $now injected by tests
     */
    /* @mago-expect lint:excessive-parameter-list - the service dependencies are injected explicitly */
    public function __construct(
        private BackupStorage $storage,
        private ManifestSigner $signer,
        private DatabaseDumper $dumper,
        private DatabaseRestorer $restorer,
        private Closure $archiver,
        private Configuration $configuration,
        private DatabaseFamily $family,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    public function create(bool $withFiles): CreatedBackup
    {
        $now = ($this->now)();
        $id = BackupId::generate($now);
        $tables = $this->dumper->tables();
        $temporaryFiles = [];
        $skippedFiles = [];

        try {
            $dumpFile = $this->temporaryFile();
            $temporaryFiles[] = $dumpFile;
            $dump = $this->dumper->dump($tables, $dumpFile);
            $parts = [$dump->part];
            $this->storage->writePart($id, DatabaseDumper::PART_NAME, $dumpFile);

            if ($withFiles) {
                $archiveFile = $this->temporaryFile();
                $temporaryFiles[] = $archiveFile;
                $files = ($this->archiver)()->create($archiveFile);
                $parts[] = $files->part;
                $skippedFiles = $files->skipped;
                $this->storage->writePart($id, FilesArchiver::PART_NAME, $archiveFile);
            }

            $manifest = $this->signer->sign(
                new BackupManifest(
                    $id,
                    $now,
                    System::getVersion(),
                    $this->schemaVersion(),
                    $this->family,
                    Database::getTablePrefix(),
                    $tables,
                    $dump->statements,
                    $dump->backslashEscapes,
                    $parts,
                ),
            );

            // Written last: a set without a manifest is incomplete and is never listed or restored.
            $this->storage->writeManifest($id, $manifest->toJson());

            return new CreatedBackup($manifest, $skippedFiles);
        } catch (Throwable $throwable) {
            $this->removeQuietly($id);
            throw $throwable;
        } finally {
            $this->removeTemporaryFiles($temporaryFiles);
        }
    }

    /**
     * A set whose manifest cannot be read, because it is damaged or because the storage fails, is
     * reported as skipped and does not stop the listing. A storage that cannot list its sets does.
     */
    public function list(): BackupListing
    {
        $manifests = [];
        $skipped = [];
        foreach ($this->storage->completeIds() as $id) {
            try {
                $manifests[] = $this->readManifest($id);
            } catch (BackupException|StorageException|ErrorException $exception) {
                // An ErrorException is a warning of a filesystem read, such as a manifest without read permission.
                $skipped[$id->value] = $exception->getMessage();
            }
        }

        return new BackupListing($manifests, $skipped);
    }

    /**
     * Checks the manifest, its signature, the database type and the schema version, then
     * downloads and verifies every part. Only then are the database and the files replaced.
     */
    public function restore(BackupId $id, RestoreOptions $options): RestoreResult
    {
        $manifest = $this->readManifest($id);
        $signatureVerified = $this->verifySignature($manifest, $options);
        $this->assertCompatible($manifest, $options);
        $this->assertOwnTables($manifest);

        $dumpPart = $manifest->part(DatabaseDumper::PART_NAME) ?? throw BackupException::partMissing(
            $id->value,
            DatabaseDumper::PART_NAME,
        );
        $filesPart = $options->skipFiles ? null : $manifest->part(FilesArchiver::PART_NAME);

        $temporaryFiles = [];
        try {
            $dumpFile = $this->download($id, $dumpPart);
            $temporaryFiles[] = $dumpFile;
            $archiveFile = null;
            if ($filesPart !== null) {
                $archiveFile = $this->download($id, $filesPart);
                $temporaryFiles[] = $archiveFile;
                ($this->archiver)()->assertExtractable($archiveFile);
            }

            $rows = $this->restoreDatabase($manifest, $dumpFile);
            // Before the files: the caches must not keep the old configuration when extracting fails.
            $this->configuration->refreshStorageCaches();
            $files = $archiveFile === null ? 0 : $this->extractFiles($archiveFile);

            return new RestoreResult($rows, $files, $signatureVerified);
        } finally {
            $this->removeTemporaryFiles($temporaryFiles);
        }
    }

    /**
     * Skipping only covers a server without the key; a key that says "no" is never overridden.
     */
    public function willVerifySignature(RestoreOptions $options): bool
    {
        return $this->signer->hasKey() || !$options->skipSignature;
    }

    /**
     * @return list<BackupId> the deleted sets; with $dryRun the sets that would be deleted
     */
    public function prune(RetentionPolicy $policy, bool $dryRun): array
    {
        $now = ($this->now)();
        // Only sets that can be listed count towards the limits. A set whose manifest cannot be
        // read is treated like one without a manifest: it may still be being written. A storage
        // that fails to read a manifest is not caught here: it says nothing about the set.
        $readable = [];
        $unreadable = [];
        foreach ($this->storage->completeIds() as $id) {
            try {
                $this->readManifest($id);
                $readable[] = $id;
            } catch (BackupException) {
                $unreadable[] = $id;
            }
        }

        $expired = $policy->expired($readable, $now);
        $staleLimit = $now->modify(self::INCOMPLETE_SET_GRACE);
        $stale = array_filter(
            [...$this->storage->incompleteIds(), ...$unreadable],
            static fn(BackupId $id): bool => $id->createdAt() < $staleLimit,
        );
        $expired = [...$expired, ...$stale];

        if (!$dryRun) {
            foreach ($expired as $id) {
                $this->storage->delete($id);
            }
        }

        return $expired;
    }

    private function readManifest(BackupId $id): BackupManifest
    {
        $manifest = BackupManifest::fromJson($this->storage->readManifest($id));
        if ($manifest->id->value !== $id->value) {
            throw BackupException::invalidManifest('it belongs to another backup set.');
        }

        return $manifest;
    }

    /**
     * @return bool whether the signature was verified
     */
    private function verifySignature(BackupManifest $manifest, RestoreOptions $options): bool
    {
        if (!$this->willVerifySignature($options)) {
            return false;
        }

        if (!$this->signer->verify($manifest)) {
            throw BackupException::signatureMismatch($manifest->id->value);
        }

        return true;
    }

    private function assertCompatible(BackupManifest $manifest, RestoreOptions $options): void
    {
        if ($manifest->databaseFamily !== $this->family) {
            throw BackupException::databaseTypeMismatch($manifest->databaseFamily->value, $this->family->value);
        }

        if (!$options->forceVersion && $manifest->schemaVersion !== $this->schemaVersion()) {
            throw BackupException::schemaVersionMismatch($manifest->schemaVersion, $this->schemaVersion());
        }
    }

    /**
     * Without a verified signature the manifest is untrusted input: it must not name a table
     * this installation does not back up, such as a table of another application.
     */
    private function assertOwnTables(BackupManifest $manifest): void
    {
        $foreign = array_diff($this->restorer->targets($manifest), $this->dumper->tables());
        if ($foreign !== []) {
            throw BackupException::foreignTables(array_values($foreign));
        }
    }

    private function restoreDatabase(BackupManifest $manifest, string $dumpFile): int
    {
        $dump = fopen('compress.zlib://' . $dumpFile, mode: 'rb');
        if ($dump === false) {
            throw BackupException::temporaryFileFailed($dumpFile . ' cannot be read.');
        }

        try {
            return $this->restorer->restore($dump, $manifest);
        } finally {
            fclose($dump);
        }
    }

    /**
     * The archive was checked before the database was replaced; a failure now (a full disk, a
     * folder without write permission) leaves a restored database and files that are not.
     */
    private function extractFiles(string $archiveFile): int
    {
        try {
            return ($this->archiver)()->extract($archiveFile);
        } catch (Throwable $throwable) {
            throw BackupException::filesNotRestored($throwable->getMessage());
        }
    }

    /**
     * Copies a part into a temporary file and checks its size and checksum against the manifest.
     */
    private function download(BackupId $id, BackupPart $part): string
    {
        $file = $this->temporaryFile();

        try {
            $this->copyPart($id, $part, $file);
            if (!$part->matches($file)) {
                throw BackupException::checksumMismatch($part->name);
            }
        } catch (Throwable $throwable) {
            $this->removeTemporaryFiles([$file]);
            throw $throwable;
        }

        return $file;
    }

    private function copyPart(BackupId $id, BackupPart $part, string $file): void
    {
        $source = $this->storage->readPart($id, $part->name);
        $target = fopen($file, mode: 'wb');

        try {
            // One byte more than the manifest says is enough to see that the part is too long.
            $length = min($part->size, PHP_INT_MAX - 1) + 1;
            if ($target === false || stream_copy_to_stream($source, $target, $length) === false) {
                throw BackupException::temporaryFileFailed($file . ' cannot be written.');
            }
        } finally {
            fclose($source);
            if ($target !== false) {
                fclose($target);
            }
        }
    }

    private function schemaVersion(): string
    {
        return (string) $this->configuration->get('main.currentVersion');
    }

    private function temporaryFile(): string
    {
        // tempnam() creates the file with mode 0600.
        $file = tempnam(sys_get_temp_dir(), sprintf('pmf-backup-%d-', getmypid()));
        if ($file === false) {
            throw BackupException::temporaryFileFailed(sys_get_temp_dir() . ' is not writable.');
        }

        return $file;
    }

    /**
     * @param list<string> $files
     */
    private function removeTemporaryFiles(array $files): void
    {
        foreach (array_filter($files, is_file(...)) as $file) {
            unlink($file);
        }
    }

    private function removeQuietly(BackupId $id): void
    {
        try {
            $this->storage->delete($id);
        } catch (Throwable) {
            // The incomplete set stays for phpmyfaq:backup:prune; the original failure is reported.
            return;
        }
    }
}
