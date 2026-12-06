<?php

/**
 * Event that lets plugins add scheduler tasks.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Scheduler;

final class RegisterTasksEvent
{
    /** @var list<ScheduledTaskInterface> */
    private array $tasks = [];

    public function add(ScheduledTaskInterface $task): void
    {
        $this->tasks[] = $task;
    }

    /**
     * @return list<ScheduledTaskInterface>
     */
    public function tasks(): array
    {
        return $this->tasks;
    }
}
