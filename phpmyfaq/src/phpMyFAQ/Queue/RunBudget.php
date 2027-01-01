<?php

/**
 * Limits of one worker run: job count, seconds and queue list.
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

use InvalidArgumentException;

final readonly class RunBudget
{
    /**
     * @param int $maxJobs 0 processes every due job
     * @param int $maxSeconds 0 sets no time limit
     * @param list<string> $queues an empty list means every queue
     */
    public function __construct(
        public int $maxJobs = 0,
        public int $maxSeconds = 0,
        public array $queues = [],
    ) {
        if ($maxJobs < 0 || $maxSeconds < 0) {
            throw new InvalidArgumentException(sprintf(
                'A run budget needs non-negative limits, got %d job(s) and %d second(s).',
                $maxJobs,
                $maxSeconds,
            ));
        }

        foreach ($queues as $queue) {
            if ($queue === '') {
                throw new InvalidArgumentException('A run budget must not name an empty queue.');
            }
        }
    }

    public static function unlimited(): self
    {
        return new self();
    }
}
