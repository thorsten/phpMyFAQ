<?php

/**
 * The Attachment Controller for the REST API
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
 * @since     2023-07-30
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use LogicException;
use OpenApi\Spec as OA;
use phpMyFAQ\Attachment\AttachmentException;
use phpMyFAQ\Attachment\AttachmentFactory;
use phpMyFAQ\Faq;
use phpMyFAQ\Filter;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AttachmentController extends AbstractApiController
{
    #[OA\Operation\Get(
        path: '/api/v4.0/attachments/{faqId}',
        operationId: 'getAttachments',
        description: 'Returns a paginated list of attachments for a given FAQ record ID with optional sorting.',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the attachment.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'faqId',
        description: 'The FAQ record ID.',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer'),
    )]
    #[OA\Parameter(
        name: 'page',
        description: 'Page number for pagination (1-indexed)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 1, minimum: 1),
    )]
    #[OA\Parameter(
        name: 'per_page',
        description: 'Number of items per page',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 25, maximum: 100, minimum: 1),
    )]
    #[OA\Parameter(
        name: 'limit',
        description: 'Alternative to per_page for offset-based pagination',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 25, maximum: 100, minimum: 1),
    )]
    #[OA\Parameter(
        name: 'offset',
        description: 'Offset for pagination (overrides page parameter)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 0, minimum: 0),
    )]
    #[OA\Parameter(
        name: 'sort',
        description: 'Field to sort by',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', enum: ['id', 'filename', 'mime_type', 'filesize']),
    )]
    #[OA\Parameter(
        name: 'order',
        description: 'Sort order',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', default: 'asc', enum: ['asc', 'desc']),
    )]
    #[OA\Response(
        response: 200,
        description: 'Paginated list of attachments with metadata.',
        content: new OA\MediaType\Json(example: [
            'success' => true,
            'data' => [
                [
                    'filename' => 'attachment-1.pdf',
                    'url' => 'https://www.example.org/attachment/1',
                ],
                [
                    'filename' => 'attachment-2.pdf',
                    'url' => 'https://www.example.org/attachment/2',
                ],
            ],
            'meta' => [
                'pagination' => [
                    'total' => 2,
                    'count' => 2,
                    'per_page' => 25,
                    'current_page' => 1,
                    'total_pages' => 1,
                    'offset' => 0,
                    'has_more' => false,
                    'has_previous' => false,
                    'links' => [
                        'first' => '/api/v4.0/attachments/1?page=1&per_page=25',
                        'last' => '/api/v4.0/attachments/1?page=1&per_page=25',
                        'prev' => null,
                        'next' => null,
                    ],
                ],
                'sorting' => [
                    'field' => 'filename',
                    'order' => 'asc',
                ],
            ],
        ]),
    )]
    #[OA\Response(
        response: 500,
        description: 'If the attachments cannot be fetched.',
        content: new OA\MediaType\Json(example: [
            'success' => false,
            'error' => [
                'code' => 'ATTACHMENT_ERROR',
                'message' => 'Failed to fetch attachments',
            ],
        ]),
    )]
    #[Route(path: 'v4.0/attachments/{faqId}', name: 'api.attachments', methods: ['GET'])]
    #[PublicAccess]
    public function list(Request $request): JsonResponse
    {
        $faqId = (int) Filter::filterVar($request->attributes->get(key: 'faqId'), FILTER_VALIDATE_INT);

        // Get pagination and sorting parameters
        $pagination = $this->getPaginationRequest($request);
        $sort = $this->getSortRequest(
            $request,
            allowedFields: ['id', 'filename', 'mime_type', 'filesize'],
            defaultField: 'id',
            defaultOrder: 'asc',
        );

        // Do not disclose attachment metadata of a FAQ record the requester is not allowed to see.
        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);
        $faq = $this->container->get(id: 'phpmyfaq.faq');
        if (!$faq instanceof Faq) {
            throw new LogicException('Faq service not found in container.');
        }

        $faq->setUser($currentUser);
        $faq->setGroups($currentGroups);

        if (!$faq->isFaqAccessibleForUser($faqId)) {
            return $this->json([], Response::HTTP_NOT_FOUND);
        }

        try {
            // Fetch paginated attachments using property access (PHP 8.4 property hooks)
            $attachments = AttachmentFactory::fetchByRecordIdPaginated(
                configuration: $this->configuration,
                recordId: $faqId,
                limit: $pagination->limit,
                offset: $pagination->offset,
                sortField: $sort->getField() ?? 'id',
                sortOrder: $sort->getOrderSql(),
            );

            // Get total count for pagination metadata
            $total = AttachmentFactory::countByRecordId($this->configuration, $faqId);

            // Return paginated response with envelope
            return $this->paginatedResponse(
                $request,
                data: $attachments,
                total: $total,
                pagination: $pagination,
                options: new PaginatedResponseOptions(sort: $sort),
            );
        } catch (AttachmentException) {
            return $this->errorResponse(
                message: 'Failed to fetch attachments',
                code: 'ATTACHMENT_ERROR',
                status: Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }
    }
}
