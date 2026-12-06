<?php

/**
 * Admin API to drive, retry and discard queue jobs and to rotate the web cron token.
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

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\JobDriver;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Runner\WebCronToken;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class JobsController extends AbstractController
{
    private const string CSRF_PAGE = 'jobs';

    public function __construct(
        private readonly JobDriver $jobDriver,
        private readonly DatabaseTransport $databaseTransport,
        #[SensitiveParameter]
        private readonly WebCronToken $webCronToken,
        private readonly DatabaseMessageBus $messageBus,
    ) {
        parent::__construct();
    }

    /**
     * Open to every logged-in administrator: the pages that start jobs have different permissions
     * and advancing only runs work the worker would run anyway. The response holds counters only.
     *
     * @throws \Exception
     */
    #[Route(
        path: 'jobs/{id}/advance',
        name: 'admin.api.jobs.advance',
        requirements: ['id' => '\d+'],
        methods: ['POST'],
    )]
    public function advance(Request $request, int $id): JsonResponse
    {
        $this->userIsAuthenticated();

        if (!$this->hasValidCsrf($request)) {
            return $this->noPermission();
        }

        // The browser polls this route in a loop and a chunk runs for seconds: do not hold the session lock.
        $this->releaseSession($request);

        return $this->json($this->jobDriver->advance($id), Response::HTTP_OK);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'jobs/{id}', name: 'admin.api.jobs.show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $this->userIsAuthenticated();

        return $this->json($this->jobDriver->progress($id), Response::HTTP_OK);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'jobs/{id}/retry', name: 'admin.api.jobs.retry', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function retry(Request $request, int $id): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        if (!$this->hasValidCsrf($request)) {
            return $this->noPermission();
        }

        return $this->databaseTransport->retryFailed($id) ? $this->json(['success' => true]) : $this->notFailed($id);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'jobs/{id}', name: 'admin.api.jobs.discard', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function discard(Request $request, int $id): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        if (!$this->hasValidCsrf($request)) {
            return $this->noPermission();
        }

        return $this->databaseTransport->discard($id) ? $this->json(['success' => true]) : $this->notFailed($id);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'jobs/web-cron-token', name: 'admin.api.jobs.rotate-token', methods: ['POST'])]
    public function rotateToken(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::CONFIGURATION_EDIT);

        if (!$this->hasValidCsrf($request)) {
            return $this->noPermission();
        }

        return $this->json(['token' => $this->webCronToken->rotate()], Response::HTTP_OK);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'backup/start', name: 'admin.api.backup.start', methods: ['POST'])]
    public function startBackup(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::BACKUP);

        if (!$this->hasValidCsrf($request)) {
            return $this->noPermission();
        }

        $type = match ($this->getJsonObject($request)->type ?? null) {
            'content' => BackupType::BACKUP_TYPE_DATA,
            'logs' => BackupType::BACKUP_TYPE_LOGS,
            default => null,
        };
        if ($type === null) {
            return $this->json(['error' => Translation::get(key: 'msgBackupTypeInvalid')], Response::HTTP_BAD_REQUEST);
        }

        $message = BackupMessage::create($type);
        $jobId = $this->messageBus->dispatch($message, BackupMessage::QUEUE);

        return $this->json(['jobId' => $jobId, 'token' => $message->token], Response::HTTP_OK);
    }

    /**
     * @throws \Exception
     */
    private function hasValidCsrf(Request $request): bool
    {
        $csrf = (string) ($this->getJsonObject($request)->csrf ?? '');

        return Token::getInstance($this->session)->verifyToken(self::CSRF_PAGE, $csrf);
    }

    /**
     * Nothing after this point writes the session. A session is never started here.
     */
    private function releaseSession(Request $request): void
    {
        if ($request->hasSession(skipIfUninitialized: true) && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function noPermission(): JsonResponse
    {
        return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
    }

    private function notFailed(int $id): JsonResponse
    {
        return $this->json(['error' => sprintf(
            Translation::getString(key: 'msgQueueJobNotFailed'),
            $id,
        )], Response::HTTP_NOT_FOUND);
    }
}
