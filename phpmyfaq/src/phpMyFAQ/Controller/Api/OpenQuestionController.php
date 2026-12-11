<?php

/**
 * The Open Questions Controller for the REST API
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
 * @since     2023-07-29
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use OpenApi\Spec as OA;
use phpMyFAQ\Entity\QuestionEntity;
use phpMyFAQ\Question;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class OpenQuestionController extends AbstractApiController
{
    public function __construct(
        private readonly Question $question,
    ) {
        parent::__construct();
    }

    /**
     * @throws \Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/open-questions',
        operationId: 'getOpenQuestions',
        description: 'Returns paginated open questions.',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the open questions.',
        schema: new OA\Schema(type: 'string'),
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
        default: 'id',
        enum: ['id', 'username', 'created', 'categoryId'],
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
        description: 'Returns paginated open questions.',
        content: new OA\MediaType\Json(example: [
            'success' => true,
            'data' => [[
                'id' => 1,
                'lang' => 'en',
                'username' => 'phpMyFAQ User',
                'email' => 'user@example.org',
                'categoryId' => 3,
                'question' => 'Foo? Bar? Baz?',
                'created' => '20190106180429',
                'answerId' => 0,
                'isVisible' => 'N',
            ]],
            'meta' => [
                'pagination' => [
                    'total' => 50,
                    'count' => 25,
                    'per_page' => 25,
                    'current_page' => 1,
                    'total_pages' => 2,
                    'links' => [
                        'first' => '/api/v4.0/open-questions?page=1&per_page=25',
                        'last' => '/api/v4.0/open-questions?page=2&per_page=25',
                        'prev' => null,
                        'next' => '/api/v4.0/open-questions?page=2&per_page=25',
                    ],
                ],
                'sorting' => [
                    'field' => 'id',
                    'order' => 'asc',
                ],
            ],
        ]),
    )]
    #[Route(path: 'v4.0/open-questions', name: 'api.open-questions.list', methods: ['GET'])]
    #[PublicAccess]
    public function list(?Request $request = null): JsonResponse
    {
        $request ??= Request::createFromGlobals();
        // The flag restricts the API to public questions, so "show all" is its inverse.
        $showAll = !(bool) $this->configuration->get('api.onlyPublicQuestions');

        // Get pagination and sorting parameters
        $pagination = $this->getPaginationRequest($request);
        $sort = $this->getSortRequest(
            $request,
            allowedFields: ['id', 'username', 'created', 'categoryId'],
            defaultField: 'id',
            defaultOrder: 'asc',
        );

        // Get all open questions as serializable rows; entities would otherwise
        // encode as empty JSON objects and cannot be sorted by array key.
        $allQuestions = array_map(static fn(QuestionEntity $questionEntity): array => [
            'id' => $questionEntity->getId(),
            'username' => $questionEntity->getUsername(),
            'created' => $questionEntity->getCreated(),
            'categoryId' => $questionEntity->getCategoryId(),
            'question' => $questionEntity->getQuestion(),
            'language' => $questionEntity->getLanguage(),
            'answerId' => $questionEntity->getAnswerId(),
            'isVisible' => $questionEntity->isVisible(),
        ], $this->question->getAll(showAll: $showAll));
        $total = count($allQuestions);

        // Apply sorting if needed
        $sortField = $sort->getField();
        if ($sortField !== null && $sortField !== '') {
            usort($allQuestions, static function (array $a, array $b) use ($sort, $sortField): int {
                $aVal = $a[$sortField] ?? '';
                $bVal = $b[$sortField] ?? '';
                $result = is_numeric($aVal) && is_numeric($bVal)
                    ? (float) $aVal <=> (float) $bVal
                    : (string) $aVal <=> (string) $bVal;
                return $sort->getOrderSql() === 'DESC' ? -$result : $result;
            });
        }

        // Apply pagination
        $result = array_slice($allQuestions, $pagination->offset, $pagination->limit);

        return $this->paginatedResponse(
            $request,
            data: array_values($result),
            total: $total,
            pagination: $pagination,
            options: new PaginatedResponseOptions(sort: $sort),
        );
    }
}
