<?php

/**
 * Runs due scheduler tasks and queued jobs under one lock.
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

use phpMyFAQ\Queue\RunBudget;
use phpMyFAQ\Queue\Worker;
use phpMyFAQ\Scheduler\TaskScheduler;

class QueueRunner
{
    public function __construct(
        private readonly Worker $worker,
        private readonly TaskScheduler $scheduler,
        private readonly RunLock $lock,
        private readonly RunState $state,
    ) {
    }

    public function run(RunnerType $type, RunBudget $budget): RunResult
    {
        // The command line worker relies on the row reservation alone, and cron setups run
        // bin/scheduler.php for the tasks.
        if ($type === RunnerType::Worker) {
            $jobs = $this->worker->run($budget);
            $this->state->record($type);

            return RunResult::completed($jobs, 0);
        }

        if (!$this->lock->acquire()) {
            return $this->lock->isUsable() ? RunResult::locked() : RunResult::unavailable();
        }

        try {
            $tasks = count($this->scheduler->runDue());
            $jobs = $this->worker->run($budget);
            $this->state->record($type);

            return RunResult::completed($jobs, $tasks);
        } finally {
            $this->lock->release();
        }
    }
}
