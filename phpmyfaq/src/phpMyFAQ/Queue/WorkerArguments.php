<?php

/**
 * Turns the worker command line into a run budget.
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

final class WorkerArguments
{
    public const string USAGE = 'Usage: php bin/worker.php [--queues=a,b] [--max-jobs=N] [--time-limit=SECONDS]';

    /**
     * @param list<string> $arguments the command line without the script name
     */
    public static function toBudget(array $arguments): RunBudget
    {
        $maxJobs = 0;
        $maxSeconds = 0;
        $queues = [];
        $positional = [];

        foreach ($arguments as $argument) {
            if (!str_starts_with($argument, '--')) {
                $positional[] = $argument;
                continue;
            }

            [$name, $value] = array_pad(explode('=', $argument, 2), 2, null);
            if ($value === null) {
                throw new InvalidArgumentException(sprintf('Option %s needs a value. %s', $name, self::USAGE));
            }

            match ($name) {
                '--queues' => $queues = self::queueList($value),
                '--max-jobs' => $maxJobs = self::count($name, $value),
                '--time-limit' => $maxSeconds = self::count($name, $value),
                default => throw new InvalidArgumentException(sprintf('Unknown option %s. %s', $name, self::USAGE)),
            };
        }

        // 4.2 form: php bin/worker.php [maxJobs] [queue]
        if (isset($positional[0])) {
            $maxJobs = max(0, (int) $positional[0]);
        }

        if (isset($positional[1]) && $positional[1] !== '') {
            $queues = [$positional[1]];
        }

        return new RunBudget($maxJobs, $maxSeconds, $queues);
    }

    /**
     * @return list<string>
     */
    private static function queueList(string $value): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode(',', $value)),
            static fn(string $queue): bool => $queue !== '',
        ));
    }

    private static function count(string $name, string $value): int
    {
        if (!ctype_digit($value)) {
            throw new InvalidArgumentException(sprintf(
                'Option %s needs a whole number of 0 or more, got "%s". %s',
                $name,
                $value,
                self::USAGE,
            ));
        }

        return (int) $value;
    }
}
