<?php

/**
 * Scheduled background tasks for phpMyFAQ.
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
 * @since     2026-02-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Scheduler;

use Closure;
use phpMyFAQ\Configuration;
use Throwable;

class TaskScheduler
{
    /** Upper bound of the early-start tolerance, so a daily task may start at most five minutes early. */
    private const int MAX_TOLERANCE_SECONDS = 300;

    /** @var Closure(): int */
    private readonly Closure $now;

    /**
     * @param (Closure(): int)|null $now unix time; injected by tests
     */
    public function __construct(
        private readonly TaskRegistry $registry,
        private readonly TaskRunRepository $runs,
        private readonly Configuration $configuration,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? time(...);
    }

    /**
     * Runs every task whose interval has elapsed since its last run.
     *
     * @return array<string, TaskResult>
     */
    public function runDue(): array
    {
        $now = ($this->now)();
        $due = array_filter($this->registry->all(), fn(ScheduledTaskInterface $task): bool => $this->isDue(
            $task,
            $now,
        ));

        return $this->runTasks($due, $now);
    }

    /**
     * Runs every registered task regardless of its schedule.
     *
     * @return array<string, TaskResult>
     */
    public function runAll(): array
    {
        return $this->runTasks($this->registry->all(), ($this->now)());
    }

    private function isDue(ScheduledTaskInterface $task, int $now): bool
    {
        $lastRunAt = $this->runs->lastRunAt($task->getName());
        if ($lastRunAt === null) {
            return true;
        }

        // A last run in the future means the clock was set back; do not wait for it to catch up.
        if ($lastRunAt > $now) {
            return true;
        }

        // A cron entry that fires exactly one interval later starts a second or two early or late;
        // without a tolerance an "early" start would skip the task until the next interval.
        $interval = $task->getIntervalSeconds();
        $tolerance = min(self::MAX_TOLERANCE_SECONDS, intdiv(num1: $interval, num2: 10));

        return ($now - $lastRunAt) >= ($interval - $tolerance);
    }

    /**
     * @param array<string, ScheduledTaskInterface> $tasks
     * @return array<string, TaskResult>
     */
    private function runTasks(array $tasks, int $now): array
    {
        $results = [];
        foreach ($tasks as $name => $task) {
            // Marked first: a task killed by a fatal error or timeout never reaches the final record.
            $this->record($name, $now, 'running');

            try {
                $result = $task->run();
            } catch (Throwable $throwable) {
                $this->configuration->getLogger()->error(sprintf('Scheduled task "%s" threw an exception.', $name), [
                    'message' => $throwable->getMessage(),
                    'trace' => $throwable->getTraceAsString(),
                ]);
                $result = TaskResult::failed($throwable->getMessage());
            }

            $results[$name] = $result;

            $this->record($name, $now, $result->status());
        }

        return $results;
    }

    private function record(string $name, int $now, string $status): void
    {
        try {
            $this->runs->record($name, $now, $status);
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error(sprintf('The run of task "%s" could not be recorded.', $name), [
                'message' => $throwable->getMessage(),
                'status' => $status,
            ]);
        }
    }
}
