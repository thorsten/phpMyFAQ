<?php

/**
 * Scheduled task: delete old sessions.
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

use phpMyFAQ\Administration\Session as AdminSession;
use phpMyFAQ\Configuration;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;
use Throwable;

final class SessionCleanupTask implements ScheduledTaskInterface
{
    private const int DEFAULT_SESSION_RETENTION_SECONDS = 86_400;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly AdminSession $adminSession,
    ) {
    }

    public function getName(): string
    {
        return 'session_cleanup';
    }

    public function getIntervalSeconds(): int
    {
        return 3600;
    }

    public function run(): TaskResult
    {
        $configuredRetention = (int) ($this->configuration->get('session.scheduler.retentionSeconds') ?? 0);
        $retentionSeconds = $configuredRetention > 0 ? $configuredRetention : self::DEFAULT_SESSION_RETENTION_SECONDS;
        $cutoffTimestamp = time() - $retentionSeconds;

        try {
            $success = $this->adminSession->deleteSessions(0, $cutoffTimestamp);
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled session cleanup threw an exception.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
                'cutoffTimestamp' => $cutoffTimestamp,
                'retentionSeconds' => $retentionSeconds,
            ]);
            $success = false;
        }

        if (!$success) {
            $this->configuration->getLogger()->warning('Scheduled session cleanup failed.', [
                'cutoffTimestamp' => $cutoffTimestamp,
                'retentionSeconds' => $retentionSeconds,
            ]);
        }

        return new TaskResult($success, [
            'cutoffTimestamp' => $cutoffTimestamp,
            'retentionSeconds' => $retentionSeconds,
        ]);
    }
}
