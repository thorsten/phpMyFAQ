<?php

/**
 * Result of running one chunk of a job.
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

final readonly class JobOutcome
{
    private function __construct(
        public string $status,
        public ?string $cursor = null,
        public int $done = 0,
        public int $total = 0,
    ) {
    }

    public static function finished(): self
    {
        return new self('finished');
    }

    public static function continue(string $cursor, int $done, int $total): self
    {
        if ($done < 0 || $total < 0 || $done > $total) {
            throw new InvalidArgumentException(sprintf(
                'Job progress must satisfy 0 <= done <= total, got done %d of total %d.',
                $done,
                $total,
            ));
        }

        return new self('continue', $cursor, $done, $total);
    }

    public static function retry(): self
    {
        return new self('retry');
    }

    public static function failed(): self
    {
        return new self('failed');
    }

    public function isFinished(): bool
    {
        return $this->status === 'finished';
    }

    /**
     * @return array{status: string, done: int, total: int}
     */
    public function toArray(): array
    {
        return ['status' => $this->status, 'done' => $this->done, 'total' => $this->total];
    }
}
