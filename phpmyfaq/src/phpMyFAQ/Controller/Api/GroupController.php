<?php

/**
 * The Group Controller for the REST API
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2023-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2023-07-29
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use OpenApi\Spec as OA;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Permission\MediumPermission;
use phpMyFAQ\Security\Attribute\IsGranted;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class GroupController extends AbstractApiController
{
    #[OA\Operation\Get(
        path: '/api/v4.0/groups',
        operationId: 'getGroups',
        description: 'Returns paginated list of group IDs. Requires the user and group administration permissions.',
        tags: ['Endpoints with Authentication'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the login.',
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
    #[OA\Parameter(
        name: 'sort',
        description: 'Field to sort by',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', default: 'group-id', enum: ['group-id']),
    )]
    #[OA\Parameter(
        name: 'order',
        description: 'Sort direction',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', default: 'asc', enum: ['asc', 'desc']),
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns paginated list of group IDs.',
        content: new OA\MediaType\Json(example: [
            'success' => true,
            'data' => [
                ['group-id' => 1],
                ['group-id' => 2],
            ],
            'meta' => [
                'pagination' => [
                    'total' => 50,
                    'count' => 25,
                    'per_page' => 25,
                    'current_page' => 1,
                    'total_pages' => 2,
                    'links' => [
                        'first' => '/api/v4.0/groups?page=1&per_page=25',
                        'last' => '/api/v4.0/groups?page=2&per_page=25',
                        'prev' => null,
                        'next' => '/api/v4.0/groups?page=2&per_page=25',
                    ],
                ],
                'sorting' => [
                    'field' => 'group-id',
                    'order' => 'asc',
                ],
            ],
        ]),
    )]
    #[OA\Response(response: 401, description: 'If the user is not authenticated.')]
    #[OA\Response(
        response: 403,
        description: 'If the user does not hold the user and group administration permissions.',
    )]
    #[Route(path: 'v4.0/groups', name: 'api.groups.list', methods: ['GET'])]
    // Group IDs are administrative data: only user/group administrators may enumerate them.
    #[IsGranted(
        PermissionType::USER_ADD,
        PermissionType::USER_EDIT,
        PermissionType::USER_DELETE,
        PermissionType::GROUP_EDIT,
    )]
    public function list(?Request $request = null): JsonResponse
    {
        $request ??= Request::createFromGlobals();

        $mediumPermission = new MediumPermission($this->configuration);
        $allGroups = $mediumPermission->getAllGroups($this->currentUser);

        // Get pagination and sorting parameters
        $pagination = $this->getPaginationRequest($request);
        $sort = $this->getSortRequest(
            $request,
            allowedFields: ['group-id'],
            defaultField: 'group-id',
            defaultOrder: 'asc',
        );

        $total = is_countable($allGroups) ? count($allGroups) : 0;

        // Apply sorting if needed
        if ($sort->getOrderSql() === 'DESC') {
            usort($allGroups, static fn($a, $b): int => (int) ($b['group-id'] ?? 0) <=> (int) ($a['group-id'] ?? 0));
        }

        // Apply pagination
        $result = array_slice($allGroups, $pagination->offset, $pagination->limit);

        return $this->paginatedResponse(
            $request,
            data: array_values($result),
            total: $total,
            pagination: $pagination,
            options: new PaginatedResponseOptions(sort: $sort),
        );
    }
}
