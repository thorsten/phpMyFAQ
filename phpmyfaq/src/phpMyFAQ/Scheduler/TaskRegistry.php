<?php

/**
 * Registry of scheduled tasks, core and plugin.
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

namespace phpMyFAQ\Scheduler;

use InvalidArgumentException;
use phpMyFAQ\Configuration;
use Throwable;

final class TaskRegistry
{
    public const string REGISTER_EVENT = 'scheduler.register_tasks';

    private const int MIN_INTERVAL_SECONDS = 60;

    /** @var array<string, ScheduledTaskInterface> */
    private array $tasks = [];

    public function __construct(
        private readonly Configuration $configuration,
    ) {
    }

    public function register(ScheduledTaskInterface $task): void
    {
        $this->tasks = $this->withTask($this->tasks, $task);
    }

    /**
     * @return array<string, ScheduledTaskInterface>
     */
    public function all(): array
    {
        $event = new RegisterTasksEvent();
        try {
            $this->configuration->getPluginManager()->triggerEvent(self::REGISTER_EVENT, $event);
        } catch (Throwable $throwable) {
            // A throwing plugin listener must not abort the run; keep the tasks known so far.
            $this->configuration->getLogger()->error('A plugin failed while registering scheduler tasks.', [
                'message' => $throwable->getMessage(),
            ]);
        }

        $tasks = $this->tasks;
        foreach ($event->tasks() as $pluginTask) {
            try {
                $tasks = $this->withTask($tasks, $pluginTask);
            } catch (InvalidArgumentException $exception) {
                // A broken plugin must not take the core tasks down with it.
                $this->configuration->getLogger()->error('A plugin registered an invalid scheduler task.', [
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return $tasks;
    }

    /**
     * @param array<string, ScheduledTaskInterface> $tasks
     * @return array<string, ScheduledTaskInterface>
     */
    private function withTask(array $tasks, ScheduledTaskInterface $task): array
    {
        $name = $task->getName();

        if (preg_match('/^[a-z0-9_.-]{1,100}$/', $name) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Scheduler task name "%s" is invalid; use 1 to 100 characters of a-z, 0-9, "_", "." and "-".',
                $name,
            ));
        }

        if (array_key_exists($name, $tasks)) {
            throw new InvalidArgumentException(sprintf('A scheduler task named "%s" is already registered.', $name));
        }

        if ($task->getIntervalSeconds() < self::MIN_INTERVAL_SECONDS) {
            throw new InvalidArgumentException(sprintf(
                'Scheduler task "%s" asks for an interval of %d seconds; the minimum is %d.',
                $name,
                $task->getIntervalSeconds(),
                self::MIN_INTERVAL_SECONDS,
            ));
        }

        $tasks[$name] = $task;

        return $tasks;
    }
}
