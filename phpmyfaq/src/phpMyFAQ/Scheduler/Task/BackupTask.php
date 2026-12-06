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

use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;

final class BackupTask implements ScheduledTaskInterface
{
    public function __construct(
        private readonly DatabaseMessageBus $messageBus,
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
     * Queues a data backup; the queue worker exports it in chunks.
     */
    public function run(): TaskResult
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        $jobId = $this->messageBus->dispatch($message, BackupMessage::QUEUE);

        return new TaskResult(true, ['jobId' => $jobId, 'token' => $message->token]);
    }
}
