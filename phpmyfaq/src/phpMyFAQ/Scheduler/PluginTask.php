<?php

/**
 * A scheduled task of a plugin, read once and guarded.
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

namespace phpMyFAQ\Scheduler;

use phpMyFAQ\Plugin\PluginOutput;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What the scheduler and the jobs page hold of a plugin's task. Name and interval are read once,
 * so a task that changes them later cannot take another name or run more often than it was
 * checked for; run() turns anything the plugin throws or prints into a failed result.
 */
final readonly class PluginTask implements ScheduledTaskInterface
{
    private function __construct(
        private ScheduledTaskInterface $task,
        private string $plugin,
        private string $name,
        private int $intervalSeconds,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws Throwable when the plugin's task cannot be read
     */
    public static function of(ScheduledTaskInterface $task, string $plugin, LoggerInterface $logger): self
    {
        return PluginOutput::discard(
            $plugin,
            $logger,
            static fn(): self => new self($task, $plugin, $task->getName(), $task->getIntervalSeconds(), $logger),
        );
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getIntervalSeconds(): int
    {
        return $this->intervalSeconds;
    }

    public function run(): TaskResult
    {
        try {
            return PluginOutput::discard($this->plugin, $this->logger, fn(): TaskResult => $this->task->run());
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf(
                    'Scheduled task "%s" of plugin "%s" failed: %s',
                    $this->name,
                    $this->plugin,
                    $throwable->getMessage(),
                ),
                ['exception' => $throwable],
            );

            return TaskResult::failed($throwable->getMessage());
        }
    }
}
