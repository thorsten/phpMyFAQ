<?php

/**
 * Remembers when and by whom the queue last ran.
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

namespace phpMyFAQ\Queue\Runner;

use Closure;
use phpMyFAQ\Configuration;

class RunState
{
    private const int RECENT_SECONDS = 600;

    /** @var Closure(): int */
    private readonly Closure $now;

    /**
     * @param (Closure(): int)|null $now unix time; injected by tests
     */
    public function __construct(
        private readonly Configuration $configuration,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? time(...);
    }

    public function record(RunnerType $type): void
    {
        // A failed write is acceptable: the next run records again.
        $this->configuration->set('queue.lastRunAt', (string) ($this->now)());
        $this->configuration->set('queue.lastRunBy', $type->value);
    }

    public function lastRunAt(): ?int
    {
        $value = (int) ($this->configuration->get('queue.lastRunAt') ?? 0);

        return $value > 0 ? $value : null;
    }

    public function lastRunBy(): ?RunnerType
    {
        $value = $this->configuration->get('queue.lastRunBy');

        return is_string($value) ? RunnerType::tryFrom($value) : null;
    }

    public function secondsSinceLastRun(): ?int
    {
        $lastRunAt = $this->lastRunAt();

        return $lastRunAt === null ? null : max(0, ($this->now)() - $lastRunAt);
    }

    public function hasRecentRunBy(RunnerType ...$types): bool
    {
        $seconds = $this->secondsSinceLastRun();

        return $seconds !== null
        && $seconds <= self::RECENT_SECONDS
        && in_array($this->lastRunBy(), $types, strict: true);
    }
}
