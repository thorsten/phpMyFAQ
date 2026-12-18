<?php

/**
 * The Comment Controller for the REST API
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

use Exception;
use LogicException;
use OpenApi\Spec as OA;
use phpMyFAQ\Comments;
use phpMyFAQ\Entity\CommentType;
use phpMyFAQ\Faq;
use phpMyFAQ\Filter;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CommentController extends AbstractApiController
{
    public function __construct(
        private readonly Comments $comments,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/comments/{faqId}',
        operationId: 'getComments',
        description: 'Returns a paginated list of comments for a given FAQ record ID.',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the login.',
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
        description: 'Page number for pagination (page-based)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 1),
    )]
    #[OA\Parameter(
        name: 'per_page',
        description: 'Items per page (page-based, max 100)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 25),
    )]
    #[OA\Parameter(
        name: 'limit',
        description: 'Number of items to return (offset-based, max 100)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 25),
    )]
    #[OA\Parameter(
        name: 'offset',
        description: 'Starting offset (offset-based)',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'integer', default: 0),
    )]
    #[OA\Parameter(name: 'sort', description: 'Field to sort by', in: 'query', required: false, schema: new OA\Schema(
        type: 'string',
        default: 'id_comment',
        enum: ['id_comment', 'id', 'usr', 'datum'],
    ))]
    #[OA\Parameter(
        name: 'order',
        description: 'Sort direction',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', default: 'asc', enum: ['asc', 'desc']),
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns paginated comments for the FAQ.',
        content: new OA\MediaType\Json(example: [
            'success' => true,
            'data' => [[
                'id' => 2,
                'recordId' => 142,
                'categoryId' => null,
                'type' => 'faq',
                'username' => 'phpMyFAQ User',
                'comment' => 'Foo! Bar?',
                'date' => '2019-12-24T12:24:57+0100',
                'helped' => null,
            ]],
            'meta' => [
                'pagination' => [
                    'total' => 50,
                    'count' => 25,
                    'per_page' => 25,
                    'current_page' => 1,
                    'total_pages' => 2,
                    'links' => [
                        'first' => '/api/v4.0/comments/142?page=1&per_page=25',
                        'last' => '/api/v4.0/comments/142?page=2&per_page=25',
                        'prev' => null,
                        'next' => '/api/v4.0/comments/142?page=2&per_page=25',
                    ],
                ],
                'sorting' => [
                    'field' => 'id_comment',
                    'order' => 'asc',
                ],
            ],
        ]),
    )]
    #[Route(path: 'v4.0/comments/{recordId}', name: 'api.comments', methods: ['GET'])]
    #[PublicAccess]
    public function list(Request $request): JsonResponse
    {
        $recordId = (int) Filter::filterVar($request->attributes->get(key: 'recordId'), FILTER_VALIDATE_INT);

        // Get pagination and sorting parameters
        $pagination = $this->getPaginationRequest($request);
        $sort = $this->getSortRequest(
            $request,
            allowedFields: ['id_comment', 'id', 'usr', 'datum'],
            defaultField: 'id_comment',
            defaultOrder: 'asc',
        );

        // Do not disclose comments of a FAQ record the requester is not allowed to see.
        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);
        $faq = $this->container->get(id: 'phpmyfaq.faq');
        if (!$faq instanceof Faq) {
            throw new LogicException('Faq service not found in container.');
        }

        $faq->setUser($currentUser);
        $faq->setGroups($currentGroups);

        if (!$faq->isFaqAccessibleForUser($recordId)) {
            return $this->json([], Response::HTTP_NOT_FOUND);
        }

        // Get paginated comments
        $result = $this->comments->getCommentsDataPaginated(
            referenceId: $recordId,
            type: CommentType::FAQ,
            limit: $pagination->limit,
            offset: $pagination->offset,
            sortField: $sort->getField() ?? 'id_comment',
            sortOrder: $sort->getOrderSql(),
        );

        // Get total count
        $total = $this->comments->countComments($recordId, CommentType::FAQ);

        return $this->paginatedResponse(
            $request,
            data: $result,
            total: $total,
            pagination: $pagination,
            options: new PaginatedResponseOptions(sort: $sort),
        );
    }
}
