<?php

/**
 * The Category Controller for the REST API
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

use JsonException;
use OpenApi\Spec as OA;
use phpMyFAQ\Category;
use phpMyFAQ\Category\Order;
use phpMyFAQ\Category\Permission as CategoryPermission;
use phpMyFAQ\Entity\CategoryEntity;
use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Language;
use phpMyFAQ\Security\Attribute\ApiCredential;
use phpMyFAQ\Security\Attribute\ChecksObject;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Security\ObjectAccess\CategoryAction;
use phpMyFAQ\Security\ObjectAccess\Placement;
use phpMyFAQ\User\CurrentUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CategoryController extends AbstractApiController
{
    /** @var (callable(array<array-key, mixed>, int): Category)|null */
    private $categoryFactory = null;

    /** @var (callable(): CategoryPermission)|null */
    private $categoryPermissionFactory = null;

    /** @var (callable(): Order)|null */
    private $orderFactory = null;

    public function __construct(
        private readonly Language $language,
    ) {
        parent::__construct();
    }

    /**
     * @param callable(array<array-key, mixed>, int): Category $categoryFactory
     */
    public function setCategoryFactory(callable $categoryFactory): void
    {
        $this->categoryFactory = $categoryFactory;
    }

    /**
     * @param callable(): CategoryPermission $categoryPermissionFactory
     */
    public function setCategoryPermissionFactory(callable $categoryPermissionFactory): void
    {
        $this->categoryPermissionFactory = $categoryPermissionFactory;
    }

    /**
     * @param callable(): Order $orderFactory
     */
    public function setOrderFactory(callable $orderFactory): void
    {
        $this->orderFactory = $orderFactory;
    }

    /**
     * @throws \Exception
     */
    #[OA\Operation\Get(path: '/api/v4.0/categories', operationId: 'getCategories', tags: ['Public Endpoints'])]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the categories.',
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
        enum: ['id', 'name', 'parent_id', 'active'],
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
        description: 'Returns paginated categories for the given language provided by "Accept-Language".',
        content: new OA\MediaType\Json(example: [
            'success' => true,
            'data' => [[
                'id' => 1,
                'lang' => 'en',
                'parent_id' => 0,
                'name' => 'Test',
                'description' => 'Hello, World! Hello, Tests!',
                'user_id' => 1,
                'group_id' => 1,
                'active' => 1,
                'show_home' => 1,
                'image' => 'category-1-en.png',
                'level' => 1,
            ]],
            'meta' => [
                'pagination' => [
                    'total' => 50,
                    'count' => 25,
                    'per_page' => 25,
                    'current_page' => 1,
                    'total_pages' => 2,
                    'links' => [
                        'first' => '/api/v4.0/categories?page=1&per_page=25',
                        'last' => '/api/v4.0/categories?page=2&per_page=25',
                        'prev' => null,
                        'next' => '/api/v4.0/categories?page=2&per_page=25',
                    ],
                ],
                'sorting' => [
                    'field' => 'id',
                    'order' => 'asc',
                ],
            ],
        ]),
    )]
    #[Route(path: 'v4.0/categories', name: 'api.categories.list', methods: ['GET'])]
    #[PublicAccess]
    public function list(?Request $request = null): JsonResponse
    {
        $request ??= Request::createFromGlobals();
        $currentLanguage = $this->language->setLanguageByAcceptLanguage();

        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $category = $this->createCategory($currentGroups, $currentUser);
        $category->setLanguage($currentLanguage);

        $onlyActive = (bool) $this->configuration->get('api.onlyActiveCategories');

        // Get pagination and sorting parameters
        $pagination = $this->getPaginationRequest($request);
        $sort = $this->getSortRequest(
            $request,
            allowedFields: ['id', 'name', 'parent_id', 'active'],
            defaultField: 'id',
            defaultOrder: 'asc',
        );

        // Get paginated categories
        $categories = $category->getCategoriesPaginated(
            limit: $pagination->limit,
            offset: $pagination->offset,
            sortField: $sort->getField() ?? 'id',
            sortOrder: $sort->getOrderSql(),
            activeOnly: $onlyActive,
        );

        // Get total count
        $total = $category->countCategories(activeOnly: $onlyActive);

        return $this->paginatedResponse(
            $request,
            data: array_values($categories),
            total: $total,
            pagination: $pagination,
            options: new PaginatedResponseOptions(sort: $sort),
        );
    }

    /**
     * @throws JsonException
     * @throws \Exception
     */
    #[OA\Operation\Post(
        path: '/api/v4.0/category',
        operationId: 'createCategory',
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
    #[OA\RequestBody(
        description: 'The parent category ID is a required value, the parent category name is optional. '
        . 'If the parent category name is present and the ID can be mapped, the parent category ID from the name '
        . 'will be used. If the parent category name cannot be mapped, a 409 error is thrown',
        required: true,
        content: new OA\MediaType(
            mediaType: 'application/json',
            schema: new OA\Schema(
                required: [
                    'language',
                    'parent-id',
                    'parent-category-name',
                    'category-name',
                    'description',
                    'user-id',
                    'group-id',
                    'is-active',
                    'show-on-homepage',
                ],
                properties: [
                    new OA\Property(property: 'language', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'parent-id', schema: new OA\Schema(type: 'integer')),
                    new OA\Property(property: 'parent-category-name', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'category-name', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'description', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'user-id', schema: new OA\Schema(type: 'integer')),
                    new OA\Property(property: 'group-id', schema: new OA\Schema(type: 'integer')),
                    new OA\Property(property: 'is-active', schema: new OA\Schema(type: 'boolean')),
                    new OA\Property(property: 'show-on-homepage', schema: new OA\Schema(type: 'boolean')),
                ],
                type: 'object',
            ),
            example: '{
                "language": "en",
                "parent-id": 1,
                "parent-category-name": "Test",
                "category-name": "Test 2",
                "description": "Hello, World! Hello, Tests!",
                "user-id": 1,
                "group-id": 1,
                "is-active": true,
                "show-on-homepage": true
            }',
        ),
    )]
    #[OA\Response(
        response: 201,
        description: 'If all posted data is correct.',
        content: new OA\MediaType\Json(example: [
            'stored' => true,
        ]),
    )]
    #[OA\Response(
        response: 400,
        description: "If something didn't worked out.",
        content: new OA\MediaType\Json(example: [
            'stored' => false,
            'error' => 'Cannot add category',
        ]),
    )]
    #[OA\Response(
        response: 409,
        description: 'If the parent category name cannot be mapped.',
        content: new OA\MediaType\Json(example: [
            'stored' => false,
            'error' => 'The given parent category name was not found.',
        ]),
    )]
    #[OA\Response(response: 401, description: 'If the user is not authenticated.')]
    #[Route(path: 'v4.0/category', name: 'api.category.create', methods: ['POST'])]
    #[ApiCredential(ApiKeyScope::CATEGORY_WRITE)]
    #[IsGranted(PermissionType::CATEGORY_ADD)]
    #[ChecksObject(CategoryAction::Create)]
    public function create(Request $request): JsonResponse
    {
        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $data = $this->decodeJsonObject($request, JSON_THROW_ON_ERROR);
        if ($data === null) {
            return $this->json([
                'stored' => false,
                'error' => 'The request body must be a JSON object.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $currentLanguage = $this->configuration->getLanguage()->getLanguage();

        $category = $this->createCategory($currentGroups, $currentUser);
        $category->setLanguage($currentLanguage);

        $categoryPermission = $this->createCategoryPermission();

        $languageCode = Filter::filterVar($data->language ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $parentId = Filter::filterVar($data->{'parent-id'} ?? null, FILTER_VALIDATE_INT);
        $parentCategoryName = null;

        if (property_exists($data, 'parent-category-name') && $data->{'parent-category-name'} !== null) {
            $parentCategoryName = Filter::filterVar($data->{'parent-category-name'}, FILTER_SANITIZE_SPECIAL_CHARS);
        }

        $name = Filter::filterVar($data->{'category-name'} ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $description = Filter::filterVar($data->{'description'} ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $userId = property_exists($data, 'user-id') && $data->{'user-id'} !== null
            ? Filter::filterVar($data->{'user-id'}, FILTER_VALIDATE_INT)
            : 1;
        $groupId = property_exists($data, 'group-id') && $data->{'group-id'} !== null
            ? Filter::filterVar($data->{'group-id'}, FILTER_VALIDATE_INT)
            : -1;
        $active = Filter::filterVar($data->{'is-active'} ?? false, FILTER_VALIDATE_BOOLEAN);
        $showOnHome = Filter::filterVar($data->{'show-on-homepage'} ?? false, FILTER_VALIDATE_BOOLEAN);

        // Check if the parent category name can be mapped
        if (!is_null($parentCategoryName)) {
            $parentCategoryIdFound = $category->getCategoryIdFromName($parentCategoryName);
            if ($parentCategoryIdFound === false) {
                $result = [
                    'stored' => false,
                    'error' => 'The given parent category name was not found.',
                ];
                return $this->json($result, Response::HTTP_CONFLICT);
            }

            $parentId = $parentCategoryIdFound;
        }

        if ($parentId === null || $userId === null || $groupId === null) {
            $result = [
                'stored' => false,
                'error' => 'Cannot add category',
            ];
            return $this->json($result, Response::HTTP_BAD_REQUEST);
        }

        $parentId = (int) $parentId;

        // A category-restricted "add category" right only covers children of the allowed
        // categories; root categories (parent 0) stay reserved for unrestricted holders.
        // The new category is stored in the language taken from the request body, so the same
        // grant that covers the parent must cover that language.
        $this->denyUnlessGranted(CategoryAction::Create, Placement::in([$parentId], $languageCode));

        $categoryEntity = new CategoryEntity();
        $categoryEntity
            ->setLang($languageCode)
            ->setParentId($parentId)
            ->setName($name)
            ->setDescription($description)
            ->setUserId((int) $userId)
            ->setGroupId((int) $groupId)
            ->setActive((bool) $active)
            ->setImage(image: '')
            ->setShowHome((bool) $showOnHome);

        $categoryId = $category->create($categoryEntity);

        if ($categoryId === null) {
            $result = [
                'stored' => false,
                'error' => 'Cannot add category',
            ];
            return $this->json($result, Response::HTTP_BAD_REQUEST);
        }

        // Category Order entry
        $categoryOrder = $this->createOrder();
        $categoryOrder->add($categoryId, $parentId);

        if ($categoryId) {
            $categoryPermission->add(CategoryPermission::USER, [$categoryId], [-1]);
            $categoryPermission->add(CategoryPermission::GROUP, [$categoryId], [-1]);

            $result = [
                'stored' => true,
            ];
            return $this->json($result, Response::HTTP_CREATED);
        }

        $result = [
            'stored' => false,
            'error' => 'Cannot add category',
        ];
        return $this->json($result, Response::HTTP_BAD_REQUEST);
    }

    private function createCategory(array $currentGroups, int $currentUser): Category
    {
        if ($this->categoryFactory !== null) {
            return ($this->categoryFactory)($currentGroups, $currentUser);
        }

        return new Category($this->configuration, $currentGroups, withPermission: true, user: $currentUser);
    }

    private function createCategoryPermission(): CategoryPermission
    {
        if ($this->categoryPermissionFactory !== null) {
            return ($this->categoryPermissionFactory)();
        }

        return new CategoryPermission($this->configuration);
    }

    private function createOrder(): Order
    {
        if ($this->orderFactory !== null) {
            return ($this->orderFactory)();
        }

        return new Order($this->configuration);
    }
}
