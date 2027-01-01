<?php

/**
 * Contract for a task the scheduler runs on an interval.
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

/**
 * A task must be quick. Work that takes long must enqueue a job and return, not run inline.
 */
interface ScheduledTaskInterface
{
    /**
     * Unique name, 1 to 100 characters of a-z, 0-9, "_", "." and "-".
     */
    public function getName(): string;

    /**
     * Minimum seconds between two runs; at least 60.
     */
    public function getIntervalSeconds(): int;

    public function run(): TaskResult;
}
