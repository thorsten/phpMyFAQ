<?php

/**
 * Where backup sets are kept.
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

/**
 * Where backup sets are kept. Owned by the backup code so the storage backend can be swapped or faked.
 */
interface BackupStorage
{
    public function writePart(BackupId $id, string $name, string $localFile): void;

    /** @return resource */
    public function readPart(BackupId $id, string $name): mixed;

    public function writeManifest(BackupId $id, string $json): void;

    public function readManifest(BackupId $id): string;

    /** @return list<BackupId> sets with a manifest, newest first */
    public function completeIds(): array;

    /** @return list<BackupId> sets without a manifest */
    public function incompleteIds(): array;

    public function delete(BackupId $id): void;
}
