<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use phpMyFAQ\Storage\StorageException;
use Throwable;

/**
 * A backup storage that fails to read the manifest of one set, like a storage backend that is
 * unreachable for a moment.
 */
final readonly class UnreadableManifestStorage implements BackupStorage
{
    public function __construct(
        private BackupStorage $inner,
        private BackupId $unreadable,
        private Throwable $failure = new StorageException('connection timed out'),
    ) {
    }

    public function writePart(BackupId $id, string $name, string $localFile): void
    {
        $this->inner->writePart($id, $name, $localFile);
    }

    public function readPart(BackupId $id, string $name): mixed
    {
        return $this->inner->readPart($id, $name);
    }

    public function writeManifest(BackupId $id, string $json): void
    {
        $this->inner->writeManifest($id, $json);
    }

    public function readManifest(BackupId $id): string
    {
        if ($id->value === $this->unreadable->value) {
            throw $this->failure;
        }

        return $this->inner->readManifest($id);
    }

    public function completeIds(): array
    {
        return $this->inner->completeIds();
    }

    public function incompleteIds(): array
    {
        return $this->inner->incompleteIds();
    }

    public function delete(BackupId $id): void
    {
        $this->inner->delete($id);
    }
}
