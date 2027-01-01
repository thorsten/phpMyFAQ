<?php

/**
 * Validation of the queue settings submitted through the configuration page.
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

use phpMyFAQ\Queue\Runner\RunnerMode;

final class QueueSettings
{
    private const array NUMBER_KEYS = [
        'queue.stallWarningSeconds',
        'queue.failedRetentionDays',
        'queue.webCronMaxJobs',
        'queue.webCronMaxSeconds',
        'queue.reservationTimeout',
        'queue.scheduledBackupsToKeep',
    ];

    /**
     * Lower and upper limits beyond "non-negative". The reservation timeout must stay well above the
     * longest chunk (20 s); a web cron run is a web request and stays short.
     */
    private const array MINIMUM = ['queue.reservationTimeout' => 60];

    private const array MAXIMUM = ['queue.webCronMaxSeconds' => 300];

    /**
     * The runner must be one of the known modes, the numeric settings non-negative whole numbers
     * within their limits. Only keys that are part of the submitted data are checked.
     *
     * @param array<array-key, mixed> $submitted
     * @return string|null the first invalid key, or null when everything submitted is valid
     */
    public static function findInvalidKey(array $submitted): ?string
    {
        if (
            array_key_exists('queue.runner', $submitted)
            && RunnerMode::tryFrom(is_scalar($submitted['queue.runner']) ? (string) $submitted['queue.runner'] : '')
                === null
        ) {
            return 'queue.runner';
        }

        foreach (self::NUMBER_KEYS as $key) {
            if (!array_key_exists($key, $submitted)) {
                continue;
            }

            $value = $submitted[$key];
            if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                return $key;
            }

            if (!self::isWithinLimits($key, (int) $value)) {
                return $key;
            }
        }

        return null;
    }

    private static function isWithinLimits(string $key, int $value): bool
    {
        return $value >= (self::MINIMUM[$key] ?? 0) && $value <= (self::MAXIMUM[$key] ?? PHP_INT_MAX);
    }
}
