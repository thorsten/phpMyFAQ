<?php

/**
 * Retry policy for queue messages: attempt limit and backoff.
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
use phpMyFAQ\Queue\Message\HasRetryPolicy;
use phpMyFAQ\Queue\Message\QueueMessageInterface;

final readonly class RetryPolicy
{
    private const int MAX_DELAY_SECONDS = 86_400;

    public function __construct(
        public int $maxAttempts,
        private int $backoffSeconds,
        private float $multiplier = 1.0,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException(sprintf(
                'A retry policy needs at least 1 attempt, got %d.',
                $maxAttempts,
            ));
        }

        if ($backoffSeconds < 0) {
            throw new InvalidArgumentException(sprintf(
                'The retry backoff must not be negative, got %d seconds.',
                $backoffSeconds,
            ));
        }

        if ($multiplier < 1.0) {
            throw new InvalidArgumentException(sprintf(
                'The retry backoff multiplier must be 1.0 or larger, got %s.',
                $multiplier,
            ));
        }
    }

    public static function default(): self
    {
        return new self(maxAttempts: 3, backoffSeconds: 60);
    }

    public static function for(QueueMessageInterface $message): self
    {
        return $message instanceof HasRetryPolicy ? $message->retryPolicy() : self::default();
    }

    public function isExhausted(int $attempts): bool
    {
        return $attempts >= $this->maxAttempts;
    }

    public function delayAfter(int $attempts): int
    {
        $delay = $this->backoffSeconds * ($this->multiplier ** max(0, $attempts - 1));

        return (int) min(self::MAX_DELAY_SECONDS, $delay);
    }
}
