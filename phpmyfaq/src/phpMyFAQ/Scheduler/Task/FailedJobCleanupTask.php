<?php

/**
 * Scheduled task: delete old failed jobs.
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

use DateTimeImmutable;
use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;

final class FailedJobCleanupTask implements ScheduledTaskInterface
{
    private const int DEFAULT_RETENTION_DAYS = 30;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly DatabaseTransport $databaseTransport,
    ) {
    }

    public function getName(): string
    {
        return 'failed_job_cleanup';
    }

    public function getIntervalSeconds(): int
    {
        return 86_400;
    }

    public function run(): TaskResult
    {
        $configured = (int) ($this->configuration->get('queue.failedRetentionDays') ?? 0);
        $days = $configured > 0 ? $configured : self::DEFAULT_RETENTION_DAYS;

        $deleted = $this->databaseTransport->deleteFailedBefore(new DateTimeImmutable(sprintf('-%d days', $days)));

        return new TaskResult(true, ['deleted' => $deleted, 'retentionDays' => $days]);
    }
}
