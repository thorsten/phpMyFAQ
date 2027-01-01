<?php

/**
 * Runs a small batch of queued jobs after the response has been sent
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

namespace phpMyFAQ\EventListener;

use Closure;
use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\RunBudget;
use phpMyFAQ\Queue\Runner\PostResponseCapability;
use phpMyFAQ\Queue\Runner\QueueRunner;
use phpMyFAQ\Queue\Runner\RunnerMode;
use phpMyFAQ\Queue\Runner\RunnerType;
use phpMyFAQ\Queue\Runner\RunState;
use phpMyFAQ\Queue\Runner\RunThrottle;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Throwable;

/**
 * Processes a small batch of queued jobs after a public page has been delivered, for
 * installations without cron. It uses no session and no current user: jobs never run with
 * the permissions of the visitor whose request triggered them.
 */
final readonly class InRequestRunnerListener
{
    public const int MAX_JOBS = 5;

    public const int MAX_SECONDS = 5;

    /**
     * @param Closure(): QueueRunner $runner builds the runner only once every check has passed, so a
     *                                       request that does not run jobs never builds the scheduler tasks
     */
    public function __construct(
        private Configuration $configuration,
        private Closure $runner,
        private RunState $state,
        private PostResponseCapability $capability,
        private RunThrottle $throttle,
    ) {
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        try {
            if (!$this->mayRun()) {
                return;
            }

            $this->releaseSession($event);

            ($this->runner)()->run(RunnerType::InRequest, new RunBudget(self::MAX_JOBS, self::MAX_SECONDS));
        } catch (Throwable $throwable) {
            // The response is out; nobody can be told. Log and let a later request try again.
            $this->log($throwable);
        }
    }

    private function mayRun(): bool
    {
        // Cheapest checks first: nothing before the state lookup queries the database.
        if (!$this->capability->isAvailable()) {
            return false;
        }

        if (RunnerMode::fromConfiguration($this->configuration->get('queue.runner')) !== RunnerMode::InRequest) {
            return false;
        }

        if (!$this->throttle->tryPass()) {
            return false;
        }

        // A worker or web cron is doing the job; stay out of its way.
        return !$this->state->hasRecentRunBy(RunnerType::Worker, RunnerType::WebCron);
    }

    /**
     * The session stays locked until it is written; the visitor's next request would wait for the run.
     * A session is never started here.
     */
    private function releaseSession(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        if ($request->hasSession(skipIfUninitialized: true) && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function log(Throwable $throwable): void
    {
        try {
            $this->configuration->getLogger()->error('The in-request queue run failed.', [
                'message' => $throwable->getMessage(),
                'trace' => $throwable->getTraceAsString(),
            ]);
        } catch (Throwable $loggerFailure) {
            // A broken logger must not turn into an error after the response.
            error_log('phpMyFAQ: the in-request queue run could not be logged: ' . $loggerFailure->getMessage());
        }
    }
}
