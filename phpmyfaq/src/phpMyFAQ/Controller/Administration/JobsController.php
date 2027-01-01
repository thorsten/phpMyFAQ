<?php

/**
 * The Administration Background Jobs Controller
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

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Core\Exception;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Queue\QueueStatus;
use phpMyFAQ\Queue\Runner\RunLock;
use phpMyFAQ\Queue\Runner\RunnerMode;
use phpMyFAQ\Queue\Runner\RunState;
use phpMyFAQ\Queue\Runner\WebCronToken;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\FailedJob;
use phpMyFAQ\Scheduler\TaskRegistry;
use phpMyFAQ\Scheduler\TaskRunRepository;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

final class JobsController extends AbstractAdministrationController
{
    /** Failed jobs keep up to 2000 characters of error text; the table shows the start of it. */
    private const int ERROR_PREVIEW_LENGTH = 300;

    /** Where services.php puts the run lock, relative to the installation; never show the server path. */
    private const string LOCK_DIRECTORY = 'content/core/locks';

    public function __construct(
        private readonly QueueStatus $queueStatus,
        private readonly RunState $runState,
        private readonly DatabaseTransport $databaseTransport,
        private readonly WebCronToken $webCron,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskRunRepository $taskRuns,
        private readonly RunLock $runLock,
    ) {
        parent::__construct();
    }

    /**
     * The page carries the web cron token, which is a secret: render() marks every admin page non-cacheable.
     *
     * @throws Exception
     * @throws \Exception
     */
    #[Route(path: '/jobs', name: 'admin.jobs', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function index(Request $request): Response
    {
        $queues = [];
        $failedJobs = [];
        $queueAvailable = true;
        try {
            $queues = $this->queueStatus->statistics();
            $failedJobs = $this->databaseTransport->findFailed();
        } catch (Throwable $throwable) {
            $queueAvailable = false;
            $this->logUnavailable('The job queue cannot be read for the background jobs page.', $throwable);
        }

        return $this->render(file: '@admin/configuration/jobs.twig', context: [
            ...$this->getHeader($request),
            ...$this->getFooter(),
            'queueAvailable' => $queueAvailable,
            'modeLabel' => Translation::getString(key: match ($this->queueStatus->mode()) {
                RunnerMode::InRequest => 'msgJobsModeInRequest',
                RunnerMode::WebCron => 'msgJobsModeWebCron',
                RunnerMode::Worker => 'msgJobsModeWorker',
            }),
            'lastRun' => $this->lastRun(),
            'inRequestUnavailable' => $this->queueStatus->inRequestUnavailable(),
            'lockUnusable' => $this->runLock->isUsable()
                ? null
                : sprintf(Translation::getString(key: 'msgJobsLockDirectoryUnusable'), self::LOCK_DIRECTORY),
            'queues' => $queues,
            'failedJobs' => array_map($this->failedJob(...), $failedJobs),
            'tasks' => $this->tasks(),
            'webCronUrl' => $this->webCronUrl($this->webCron->current()),
            'webCronUrlPrefix' => $this->webCronUrl(''),
            'csrfToken' => Token::getInstance($this->session)->getTokenString(page: 'jobs'),
            'confirmDiscard' => Translation::getString(key: 'msgJobsConfirmDiscard'),
            'confirmRotate' => Translation::getString(key: 'msgJobsConfirmRotateToken'),
            'retried' => Translation::getString(key: 'msgJobsRetried'),
            'discarded' => Translation::getString(key: 'msgJobsDiscarded'),
            'tokenRotated' => Translation::getString(key: 'msgJobsTokenRotated'),
        ]);
    }

    private function lastRun(): ?string
    {
        $lastRunAt = $this->runState->lastRunAt();
        $lastRunBy = $this->runState->lastRunBy();
        if ($lastRunAt === null || $lastRunBy === null) {
            return null;
        }

        return sprintf(
            Translation::getString(key: 'msgJobsLastRunBy'),
            date('Y-m-d H:i:s', $lastRunAt),
            $lastRunBy->value,
        );
    }

    /**
     * @return array{id: int, queue: string, shortName: string, attempts: int, failedAt: string, error: string}
     */
    private function failedJob(FailedJob $job): array
    {
        $segments = explode('\\', $job->messageClass);

        return [
            'id' => $job->id,
            'queue' => $job->queue,
            'shortName' => end($segments),
            'attempts' => $job->attempts,
            'failedAt' => $job->failedAt,
            'error' => mb_strimwidth($job->lastError, start: 0, width: self::ERROR_PREVIEW_LENGTH, trim_marker: '...'),
        ];
    }

    /**
     * @return list<array{name: string, intervalSeconds: int, lastRunAt: ?string, lastStatus: string}>
     */
    private function tasks(): array
    {
        $runs = [];
        try {
            $runs = $this->taskRuns->all();
        } catch (Throwable $throwable) {
            $this->logUnavailable('The scheduler task runs cannot be read for the background jobs page.', $throwable);
        }

        $tasks = [];
        foreach ($this->taskRegistry->all() as $name => $task) {
            $lastRunAt = $runs[$name]['lastRunAt'] ?? null;
            $tasks[] = [
                'name' => $name,
                'intervalSeconds' => $task->getIntervalSeconds(),
                'lastRunAt' => $lastRunAt === null ? null : date('Y-m-d H:i:s', $lastRunAt),
                'lastStatus' => $this->taskStatusLabel($runs[$name]['lastStatus'] ?? null),
            ];
        }

        return $tasks;
    }

    private function taskStatusLabel(?string $status): string
    {
        return Translation::getString(key: match ($status) {
            null => 'msgJobsTaskNeverRun',
            'running' => 'msgJobsTaskStatusRunning',
            'ok' => 'msgJobsTaskStatusOk',
            'failed' => 'msgJobsTaskStatusFailed',
            'skipped' => 'msgJobsTaskStatusSkipped',
            default => 'msgJobsTaskStatusUnknown',
        });
    }

    private function webCronUrl(#[\SensitiveParameter] string $token): string
    {
        return rtrim($this->configuration->getDefaultUrl(), characters: '/') . '/api/cron/run?token=' . $token;
    }

    private function logUnavailable(string $message, Throwable $throwable): void
    {
        $this->configuration->getLogger()->error($message, ['message' => $throwable->getMessage()]);
    }
}
