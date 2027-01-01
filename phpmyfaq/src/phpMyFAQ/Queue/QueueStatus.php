<?php

/**
 * Queue status for the admin, the dashboard and the health endpoint.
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

namespace phpMyFAQ\Queue;

use Closure;
use DateTimeImmutable;
use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\Runner\PostResponseCapability;
use phpMyFAQ\Queue\Runner\RunnerMode;
use phpMyFAQ\Queue\Runner\RunState;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\QueueStatistics;

/**
 * What the admin, the dashboard and the health endpoint show about the queue.
 */
class QueueStatus
{
    private const int DEFAULT_STALL_SECONDS = 3600;

    private const int MIN_STALL_SECONDS = 60;

    /** @var Closure(): int */
    private readonly Closure $now;

    /** @var list<QueueStatistics>|null */
    private ?array $statistics = null;

    /**
     * @param (Closure(): int)|null $now unix time; injected by tests
     */
    public function __construct(
        private readonly Configuration $configuration,
        private readonly DatabaseTransport $databaseTransport,
        private readonly RunState $state,
        private readonly PostResponseCapability $capability,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? time(...);
    }

    public function mode(): RunnerMode
    {
        return RunnerMode::fromConfiguration($this->configuration->get('queue.runner'));
    }

    /**
     * @return list<QueueStatistics>
     */
    public function statistics(): array
    {
        return $this->statistics ??= $this->databaseTransport->statistics();
    }

    public function pending(): int
    {
        return array_sum(array_map(static fn(QueueStatistics $queue): int => $queue->pending, $this->statistics()));
    }

    public function failed(): int
    {
        return array_sum(array_map(static fn(QueueStatistics $queue): int => $queue->failed, $this->statistics()));
    }

    public function stallWarningSeconds(): int
    {
        $configured = (int) ($this->configuration->get('queue.stallWarningSeconds') ?? 0);

        return $configured >= self::MIN_STALL_SECONDS ? $configured : self::DEFAULT_STALL_SECONDS;
    }

    public function hasActiveRunner(): bool
    {
        $seconds = $this->state->secondsSinceLastRun();

        return $seconds !== null && $seconds <= $this->stallWarningSeconds();
    }

    public function isStalled(): bool
    {
        if ($this->hasActiveRunner()) {
            return false;
        }

        return $this->longestWaitSeconds() > $this->stallWarningSeconds();
    }

    public function inRequestUnavailable(): bool
    {
        return $this->mode() === RunnerMode::InRequest && !$this->capability->isAvailable();
    }

    private function longestWaitSeconds(): int
    {
        $longest = 0;
        foreach ($this->statistics() as $queue) {
            if ($queue->pending === 0 || $queue->oldestPending === null) {
                continue;
            }

            // available_at is written by PHP in the default time zone, see DatabaseTransport.
            $dueAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr(
                $queue->oldestPending,
                offset: 0,
                length: 19,
            ));
            if ($dueAt === false) {
                continue;
            }

            $longest = max($longest, ($this->now)() - $dueAt->getTimestamp());
        }

        return $longest;
    }
}
