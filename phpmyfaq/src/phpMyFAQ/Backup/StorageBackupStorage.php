<?php

/**
 * Backup set storage on top of the storage backend.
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

use phpMyFAQ\Storage\StorageInterface;

final readonly class StorageBackupStorage implements BackupStorage
{
    private const string MANIFEST = 'manifest.json';

    public function __construct(
        private StorageInterface $storage,
    ) {
    }

    public function writePart(BackupId $id, string $name, string $localFile): void
    {
        $stream = fopen($localFile, mode: 'rb');
        if ($stream === false) {
            throw BackupException::temporaryFileFailed($localFile . ' cannot be read.');
        }

        try {
            $this->storage->putStream($id->value . '/' . $name, $stream);
        } finally {
            // A storage backend may already have closed the stream it consumed.
            /* @mago-expect analysis:redundant-type-comparison,redundant-condition */
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function readPart(BackupId $id, string $name): mixed
    {
        $path = $id->value . '/' . $name;
        if (!$this->storage->exists($path)) {
            throw BackupException::partMissing($id->value, $name);
        }

        return $this->storage->readStream($path);
    }

    public function writeManifest(BackupId $id, string $json): void
    {
        $this->storage->put($id->value . '/' . self::MANIFEST, $json);
    }

    public function readManifest(BackupId $id): string
    {
        $path = $id->value . '/' . self::MANIFEST;
        if (!$this->storage->exists($path)) {
            throw BackupException::manifestMissing($id->value);
        }

        return $this->storage->get($path);
    }

    public function completeIds(): array
    {
        return $this->ids(complete: true);
    }

    public function incompleteIds(): array
    {
        return $this->ids(complete: false);
    }

    public function delete(BackupId $id): void
    {
        // The manifest goes first: a set that is only half deleted must not look complete.
        $paths = $this->storage->list($id->value);
        usort(
            $paths,
            static fn(string $left, string $right): int => (
                str_ends_with($right, '/' . self::MANIFEST) <=> str_ends_with($left, '/' . self::MANIFEST)
            ),
        );

        foreach ($paths as $path) {
            $this->storage->delete($path);
        }
    }

    /**
     * @return list<BackupId> newest first
     */
    private function ids(bool $complete): array
    {
        /** @var array<array-key, bool> $hasManifest set folder => whether it has a manifest */
        $hasManifest = [];
        foreach ($this->storage->list() as $path) {
            $segments = explode('/', $path);
            if (count($segments) !== 2) {
                continue;
            }

            $hasManifest[$segments[0]] = ($hasManifest[$segments[0]] ?? false) || $segments[1] === self::MANIFEST;
        }

        $ids = [];
        foreach ($hasManifest as $folder => $withManifest) {
            if ($withManifest !== $complete) {
                continue;
            }

            try {
                $ids[] = BackupId::fromString((string) $folder);

                /* @mago-expect lint:no-empty-catch-clause */
            } catch (BackupException) {
                // Not a backup set; someone else's folder is left alone.
            }
        }

        usort($ids, static fn(BackupId $left, BackupId $right): int => $right->value <=> $left->value);

        return $ids;
    }
}
