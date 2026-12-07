<?php

/**
 * Scheduled task: delete old content gap data.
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Scheduler\Task;

use DateTimeImmutable;
use phpMyFAQ\Configuration;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;
use Throwable;

/**
 * Deletes searches without results and rating feedback once they are older than
 * main.contentGapRetentionDays. A value of 0 (or no usable value) keeps the data forever.
 */
final class ContentGapCleanupTask implements ScheduledTaskInterface
{
    public function __construct(
        private readonly Configuration $configuration,
        private readonly ContentGapService $contentGapService,
    ) {
    }

    public function getName(): string
    {
        return 'content_gap_cleanup';
    }

    public function getIntervalSeconds(): int
    {
        return 86_400;
    }

    public function run(): TaskResult
    {
        $days = (int) ($this->configuration->get('main.contentGapRetentionDays') ?? 0);
        if ($days <= 0) {
            return new TaskResult(true, ['deleted' => 0, 'retentionDays' => 0]);
        }

        try {
            $deleted = $this->contentGapService->purgeOlderThan(new DateTimeImmutable(sprintf('-%d days', $days)));
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Scheduled content gap cleanup threw an exception.', [
                'message' => $throwable->getMessage(),
                'retentionDays' => $days,
            ]);

            return new TaskResult(false, ['deleted' => 0, 'retentionDays' => $days]);
        }

        return new TaskResult(true, ['deleted' => $deleted, 'retentionDays' => $days]);
    }
}
