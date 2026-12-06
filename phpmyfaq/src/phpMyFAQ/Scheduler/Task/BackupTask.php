<?php

/**
 * Scheduled task: queue a data backup.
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

use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\QueueStatistics;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;

final class BackupTask implements ScheduledTaskInterface
{
    public function __construct(
        private readonly DatabaseMessageBus $messageBus,
        private readonly DatabaseTransport $databaseTransport,
        private readonly Configuration $configuration,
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
     * Queues a data backup; the queue worker exports it in chunks. Keeping 0 backups switches the
     * scheduled backup off, and a backup that is still waiting or running is not queued twice.
     */
    public function run(): TaskResult
    {
        if ($this->isSwitchedOff()) {
            return new TaskResult(true, ['reason' => 'queue.scheduledBackupsToKeep is 0'], skipped: true);
        }

        if ($this->hasUnfinishedBackup()) {
            return new TaskResult(true, ['reason' => 'a backup job is still pending'], skipped: true);
        }

        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        $jobId = $this->messageBus->dispatch($message, BackupMessage::QUEUE);

        return new TaskResult(true, ['jobId' => $jobId, 'token' => $message->token]);
    }

    private function isSwitchedOff(): bool
    {
        $configured = $this->configuration->get('queue.scheduledBackupsToKeep');

        // A missing key (an installation that has not run the update yet) keeps the default of 7.
        return is_numeric($configured) && (int) $configured === 0;
    }

    private function hasUnfinishedBackup(): bool
    {
        // Pending counts every job that has not failed: waiting and reserved ones.
        $backupQueues = array_filter(
            $this->databaseTransport->statistics(),
            static fn(QueueStatistics $queue): bool => $queue->queue === BackupMessage::QUEUE && $queue->pending > 0,
        );

        return $backupQueues !== [];
    }
}
