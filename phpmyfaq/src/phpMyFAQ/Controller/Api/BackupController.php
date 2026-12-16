<?php

/**
 * The Backup Controller for the REST API
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-03-24
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use Exception;
use OpenApi\Spec as OA;
use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Controller\Exception\ForbiddenException;
use phpMyFAQ\Database\DatabaseHelper;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\System;
use SodiumException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class BackupController extends AbstractController
{
    public function __construct()
    {
        parent::__construct();

        if (!$this->isApiEnabled()) {
            throw new UnauthorizedHttpException(challenge: 'API is not enabled');
        }
    }

    /**
     * @throws Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/backup/{type}',
        operationId: 'createBackup',
        tags: ['Endpoints with Authentication'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the login.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter\Header(
        name: 'x-pmf-token',
        description: 'phpMyFAQ client API Token, generated in admin backend',
        required: true,
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'type',
        description: 'The backup type. Can be "data", "logs" or "content".',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Response(
        response: 200,
        description: 'The current backup as a file or a ZipArchive in case of "content"-type.',
        content: new OA\MediaType(
            mediaType: 'application/octet-stream or application/zip',
            schema: new OA\Schema(type: 'string'),
        ),
    )]
    #[OA\Response(
        response: 400,
        description: 'If the backup type is wrong or an internal error occurred',
        content: new OA\MediaType(mediaType: 'application/octet-stream', schema: new OA\Schema(type: 'string')),
    )]
    #[OA\Response(
        response: 401,
        description: 'If the user is not authenticated and/or does not have sufficient permissions.',
    )]
    #[OA\Response(
        response: 403,
        description: 'If the "content"-type is requested on a client instance of a multisite installation.',
    )]
    #[Route(path: 'v4.0/backup/{type}', name: 'api.backup', methods: ['GET'])]
    public function download(Request $request): Response
    {
        $this->hasValidToken();
        $this->userHasPermission(PermissionType::BACKUP);

        $type = Filter::filterVar($request->attributes->get(key: 'type'), FILTER_SANITIZE_SPECIAL_CHARS);

        switch ($type) {
            case 'data':
                $backupType = BackupType::BACKUP_TYPE_DATA;
                break;
            case 'logs':
                $backupType = BackupType::BACKUP_TYPE_LOGS;
                break;
            case 'content':
                $backupType = BackupType::BACKUP_TYPE_CONTENT;
                break;
            default:
                return new Response(content: 'Invalid backup type.', status: Response::HTTP_BAD_REQUEST);
        }

        $databaseHelper = new DatabaseHelper($this->configuration);
        $backup = new Backup($this->configuration, $databaseHelper);

        // Create ZipArchive of the content-folder
        if ($backupType === BackupType::BACKUP_TYPE_CONTENT) {
            $this->ensureMasterInstance();

            // The archive lives outside the document root and is removed once it has been streamed
            $backupFile = $backup->createContentFolderBackup();

            try {
                $backupFileName = sprintf('content_%s.zip', date('dmY_H-i'));

                $response = new BinaryFileResponse($backupFile);
                $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $backupFileName);
                $response->headers->set(key: 'Content-Type', values: 'application/zip');
                $response->deleteFileAfterSend();
                $response->setStatusCode(Response::HTTP_OK);
            } catch (\Throwable $throwable) {
                unlink($backupFile);
                throw $throwable;
            }

            return $response;
        }

        $tableNames = $backup->getBackupTableNames($backupType);
        $backupQueries = $backup->generateBackupQueries($tableNames);

        try {
            $backupFileName = $backup->createBackup($backupType->value, $backupQueries);

            $response = new Response($backupQueries);

            $disposition = HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                urlencode($backupFileName),
            );

            $response->headers->set(key: 'Content-Type', values: 'application/octet-stream');
            $response->headers->set(key: 'Content-Disposition', values: $disposition);
            $response->setStatusCode(Response::HTTP_OK);
            return $response;
        } catch (SodiumException) {
            return new Response(
                content: 'An error occurred while creating the backup.',
                status: Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }
    }

    /**
     * The content folder is shared by every instance of a multisite installation: it holds the
     * master's configuration files with the database credentials and the attachments of all
     * tenants. A tenant administrator must never download it.
     *
     * @throws ForbiddenException
     */
    private function ensureMasterInstance(): void
    {
        $system = $this->container->get(id: 'phpmyfaq.system');
        if (!$system instanceof System || !$system->isMasterInstance()) {
            throw new ForbiddenException(message: 'The content backup is only available on the master instance.');
        }
    }
}
