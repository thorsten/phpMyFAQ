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
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Scheduler;

use InvalidArgumentException;
use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\NonThrowingLogger;
use phpMyFAQ\Plugin\PluginNames;
use phpMyFAQ\Plugin\PluginRegistrations;
use phpMyFAQ\Plugin\PluginRoutes;
use Psr\Log\LoggerInterface;
use Throwable;

final class TaskRegistry
{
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
     * The core tasks followed by the scheduled tasks of the active plugins. A plugin task that is
     * invalid or cannot be read is skipped and logged; a plugin never takes a core task down and
     * this method never throws because of one.
     *
     * @return array<string, ScheduledTaskInterface>
     */
    public function all(): array
    {
        $tasks = $this->tasks;

        try {
            $logger = new NonThrowingLogger($this->configuration->getLogger());
            $registrations = $this->pluginRegistrations();
        } catch (Throwable $throwable) {
            error_log('phpMyFAQ: the scheduled tasks of the plugins could not be read: ' . $throwable->getMessage());

            return $tasks;
        }

        foreach ($registrations as $registration) {
            try {
                foreach ($registration->scheduledTasks as $pluginTask) {
                    $tasks = $this->withPluginTask($tasks, $registration, $pluginTask, $logger);
                }
            } catch (Throwable $throwable) {
                $logger->error(sprintf('The scheduled tasks of a plugin were not read: %s', $throwable->getMessage()), [
                    'exception' => $throwable,
                ]);
            }
        }

        return $tasks;
    }

    /**
     * Nothing is loaded while the plugins load: what is known then is not complete.
     *
     * @return array<string, PluginRegistrations>
     */
    private function pluginRegistrations(): array
    {
        if ($this->configuration->getPluginManager()->isLoading()) {
            return [];
        }

        return PluginRoutes::registrationsOf($this->configuration);
    }

    /**
     * @param array<string, ScheduledTaskInterface> $tasks
     * @return array<string, ScheduledTaskInterface>
     */
    private function withPluginTask(
        array $tasks,
        PluginRegistrations $registration,
        ScheduledTaskInterface $pluginTask,
        LoggerInterface $logger,
    ): array {
        $plugin = $registration->manifest->name;

        try {
            $task = PluginTask::of($pluginTask, $plugin, $logger);

            if (!PluginNames::isOwnName($registration->manifest->slug(), $task->getName())) {
                throw new InvalidArgumentException(sprintf(
                    'the name "%s" is not inside "%s"',
                    $task->getName(),
                    PluginNames::prefix($registration->manifest->slug()),
                ));
            }

            return $this->withTask($tasks, $task);
        } catch (Throwable $throwable) {
            $logger->error(
                sprintf(
                    'Plugin "%s" registered a scheduler task that was skipped: %s',
                    $plugin,
                    $throwable->getMessage(),
                ),
                ['plugin' => $registration->manifest->slug(), 'exception' => $throwable],
            );

            return $tasks;
        }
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
