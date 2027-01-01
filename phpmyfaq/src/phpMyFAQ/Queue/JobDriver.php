<?php

/**
 * Advances a queue job from the administration in short chunks.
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
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\ReservedJob;
use Throwable;

/**
 * Lets an administrator's browser push one job forward in short chunks while a progress bar
 * is shown. A worker may pick up the same job at any time; the reservation decides who runs it.
 */
class JobDriver
{
    public const float CHUNK_SECONDS = 5.0;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param (Closure(): float)|null $now seconds as a float; injected by tests
     */
    public function __construct(
        private readonly DatabaseTransport $databaseTransport,
        private readonly Worker $worker,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn(): float => microtime(true);
    }

    /**
     * @return array{status: string, done: int, total: int}
     */
    public function advance(int $jobId): array
    {
        $this->releaseStaleReservations();

        $job = $this->databaseTransport->reserveById($jobId);
        if ($job === null) {
            return $this->progress($jobId);
        }

        return $this->worker->process($job, ($this->now)() + self::CHUNK_SECONDS)->toArray();
    }

    /**
     * A chunk that died (fatal error, memory or time limit) leaves its job reserved. Without a
     * runner nothing else would release it, and the browser would wait for it forever.
     */
    private function releaseStaleReservations(): void
    {
        try {
            $this->worker->releaseStaleReservations();
        } catch (Throwable $throwable) {
            error_log('Queue job driver could not release stale reservations: ' . $throwable->getMessage());
        }
    }

    /**
     * @return array{status: string, done: int, total: int}
     */
    public function progress(int $jobId): array
    {
        $job = $this->databaseTransport->find($jobId);
        if ($job === null) {
            // Finished jobs are deleted.
            return ['status' => 'finished', 'done' => 0, 'total' => 0];
        }

        return [
            'status' => $job->failed ? 'failed' : 'continue',
            'done' => $this->counter($job, 'done'),
            'total' => $this->counter($job, 'total'),
        ];
    }

    private function counter(ReservedJob $job, string $key): int
    {
        $value = $job->headers[$key] ?? 0;

        return is_int($value) ? max(0, $value) : 0;
    }
}
