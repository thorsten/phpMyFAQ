<?php

/**
 * Scheduled task: create a data backup.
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
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Scheduler\Task;

use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

final class BackupTask implements ScheduledTaskInterface
{
    public function __construct(
        private readonly Configuration $configuration,
        private readonly Backup $backup,
        private readonly ?string $backupDirectory = null,
    ) {
    }

    public function getName(): string
    {
        return 'backup';
    }

    public function getIntervalSeconds(): int
    {
        return 86_400;
    }

    /**
     * Creates a data backup and stores it in the backup directory, so it can be restored later.
     */
    public function run(): TaskResult
    {
        try {
            $backupResult = $this->backup->export(BackupType::BACKUP_TYPE_DATA);
            $filePath = $this->writeBackupFile($backupResult->fileName, $backupResult->content);

            return new TaskResult(true, [
                'success' => true,
                'fileName' => $backupResult->fileName,
                'filePath' => $filePath,
            ]);
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled backup creation failed.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);

            return new TaskResult(false, [
                'success' => false,
                'fileName' => null,
                'filePath' => null,
            ]);
        }
    }

    /**
     * Backups contain password hashes, so the file is only readable by the owner.
     */
    private function writeBackupFile(string $fileName, string $content): string
    {
        $directory = $this->backupDirectory ?? PMF_CONTENT_DIR . '/core/data/backups';
        $filePath = $directory . '/' . basename($fileName);

        $filesystem = new Filesystem();
        $filesystem->mkdir($directory, mode: 0o700);
        $filesystem->dumpFile($filePath, $content);
        $filesystem->chmod($filePath, mode: 0o600);

        return $filePath;
    }
}
