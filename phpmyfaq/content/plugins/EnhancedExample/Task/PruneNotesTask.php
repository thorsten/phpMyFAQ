<?php

/**
 * Deletes the notes that are older than the retention setting, once a day.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin\EnhancedExample\Task;

use phpMyFAQ\Plugin\EnhancedExample\NoteRepository;
use phpMyFAQ\Plugin\PluginContext;
use phpMyFAQ\Scheduler\ScheduledTaskInterface;
use phpMyFAQ\Scheduler\TaskResult;

/**
 * The name of a scheduled task of a plugin starts with "plugin.<slug>.".
 */
final readonly class PruneNotesTask implements ScheduledTaskInterface
{
    public const int DEFAULT_RETENTION_DAYS = 30;

    /** A hundred years: a longer retention would overflow the timestamp it is subtracted from. */
    public const int MAX_RETENTION_DAYS = 36_500;

    private const int SECONDS_PER_DAY = 86_400;

    public function __construct(
        private NoteRepository $noteRepository,
        private PluginContext $context,
    ) {
    }

    public function getName(): string
    {
        return 'plugin.enhanced-example.prune_notes';
    }

    public function getIntervalSeconds(): int
    {
        return self::SECONDS_PER_DAY;
    }

    public function run(): TaskResult
    {
        $days = $this->retentionDays();

        if (!$this->noteRepository->deleteOlderThan(time() - ($days * self::SECONDS_PER_DAY))) {
            return TaskResult::failed('The notes could not be deleted.');
        }

        return new TaskResult(true, ['retentionDays' => $days]);
    }

    /**
     * A setting that is missing, not a number or below one would delete every note: use the default.
     * A larger setting than MAX_RETENTION_DAYS keeps the notes for MAX_RETENTION_DAYS.
     */
    private function retentionDays(): int
    {
        $configured = (int) ($this->context->setting('retentionDays') ?? '');

        return $configured > 0 ? min($configured, self::MAX_RETENTION_DAYS) : self::DEFAULT_RETENTION_DAYS;
    }
}
