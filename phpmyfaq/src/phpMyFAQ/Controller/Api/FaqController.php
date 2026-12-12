<?php

/**
 * The Faq Controller for the REST API
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-02-26
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use Exception;
use League\CommonMark\Exception\CommonMarkException;
use OpenApi\Spec as OA;
use phpMyFAQ\Category;
use phpMyFAQ\Entity\FaqEntity;
use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq;
use phpMyFAQ\Faq\MetaData as FaqMetaData;
use phpMyFAQ\Faq\Statistics as FaqStatistics;
use phpMyFAQ\Filter;
use phpMyFAQ\Language;
use phpMyFAQ\Security\Attribute\ApiCredential;
use phpMyFAQ\Security\Attribute\ChecksObject;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Security\Attribute\MayCheckObject;
use phpMyFAQ\Security\Attribute\PublicAccess;
use phpMyFAQ\Security\ObjectAccess\FaqAction;
use phpMyFAQ\Security\ObjectAccess\Placement;
use phpMyFAQ\Security\ObjectAccess\StoredFaqInLanguage;
use phpMyFAQ\Tags;
use phpMyFAQ\User\CurrentUser;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FaqController extends AbstractApiController
{
    public function __construct(
        private readonly Faq $faq,
        private readonly Tags $tags,
        private readonly FaqStatistics $faqStatistics,
        private readonly FaqMetaData $faqMetaData,
        private readonly Language $language,
    ) {
        parent::__construct();
    }

    /**
     * @throws \phpMyFAQ\Core\Exception|Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/faqs/{categoryId}',
        operationId: 'getByCategoryId',
        description: 'This endpoint returns all the FAQs with a preview of the answer for the given category ID and '
        . 'the language provided by "Accept-Language".',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the FAQ.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'categoryId',
        description: 'The category ID.',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer'),
    )]
    #[OA\Response(
        response: 200,
        description: 'If the category returns at least one FAQ.',
        content: new OA\MediaType\Json(example: [[
            'record_id' => 1,
            'record_lang' => 'en',
            'category_id' => 1,
            'record_title' => 'Is there life after death?',
            'record_preview' => 'Maybe!',
            'record_link' => '/phpmyfaq/content/1/1/en/is-there-life-after-death.html',
            'record_updated' => '20191010175452',
            'visits' => 3,
            'record_created' => '2018-09-03T21:30:17+02:00',
        ]]),
    )]
    #[OA\Response(response: 500, description: 'If fetching the FAQs fails.', content: new OA\MediaType\Json(example: [
        'error' => 'Error message',
    ]))]
    #[Route(
        path: 'v4.0/faqs/{categoryId}',
        name: 'api.faqs.by-category-id',
        requirements: ['categoryId' => '\d+'],
        methods: ['GET'],
    )]
    #[PublicAccess]
    public function getByCategoryId(Request $request): JsonResponse
    {
        return $this->withRequestLanguage($request, function () use ($request): JsonResponse {
            [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

            $this->faq->setUser($currentUser);
            $this->faq->setGroups($currentGroups);

            $categoryId = (int) Filter::filterVar($request->attributes->get(key: 'categoryId'), FILTER_VALIDATE_INT);

            try {
                $result = $this->faq->getAllAvailableFaqsByCategoryId($categoryId);
                return $this->json($result, Response::HTTP_OK);
            } catch (Exception|CommonMarkException $exception) {
                return $this->json(['error' => $exception->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        });
    }

    /**
     * @throws \phpMyFAQ\Core\Exception|Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/faq/{categoryId}/{faqId}',
        operationId: 'getFaqById',
        description: 'This endpoint returns the FAQ for the given FAQ ID and the language provided by '
        . '"Accept-Language".',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the FAQ.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'categoryId',
        description: 'The category ID.',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer'),
    )]
    #[OA\Parameter(
        name: 'faqId',
        description: 'The FAQ ID.',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer'),
    )]
    #[OA\Response(response: 200, description: 'If the FAQ exists.', content: new OA\MediaType\Json(example: [
        'id' => 1,
        'lang' => 'en',
        'solution_id' => 1000,
        'revision_id' => 0,
        'status' => 'published',
        'sticky' => 0,
        'keywords' => '',
        'question' => 'Is there life after death?',
        'answer' => 'Maybe!',
        'author' => 'phpMyFAQ User',
        'comment' => 'y',
        'updated' => '2019-10-10 17:54',
        'dateStart' => '00000000000000',
        'dateEnd' => '99991231235959',
        'created' => '2019-09-03T21:30:17+02:00',
        'category_id' => 1,
        'link' => 'https://localhost/content/1/1/en/is_there_life_after_death.html',
    ]))]
    #[OA\Response(
        response: 404,
        description: 'If there are no FAQs for the given FAQ ID.',
        content: new OA\MediaType\Json(example: new \stdClass()),
    )]
    #[Route(path: 'v4.0/faq/{categoryId}/{faqId}', name: 'api.faq.by-id', methods: ['GET'])]
    #[PublicAccess]
    public function getById(Request $request): JsonResponse
    {
        return $this->withRequestLanguage($request, function () use ($request): JsonResponse {
            [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

            $this->faq->setUser($currentUser);
            $this->faq->setGroups($currentGroups);

            $faqId = (int) Filter::filterVar($request->attributes->get(key: 'faqId'), FILTER_VALIDATE_INT);
            $categoryId = (int) Filter::filterVar($request->attributes->get(key: 'categoryId'), FILTER_VALIDATE_INT);
            $onlyActive = (bool) $this->configuration->get('api.onlyActiveFaqs');

            $result = $this->faq->getFaqByIdAndCategoryId($faqId, $categoryId);

            if (
                (is_countable($result) ? count($result) : 0) === 0
                || $result['solution_id'] === 42
                || $onlyActive && $result['status'] !== FaqStatus::Published->value
            ) {
                $result = new stdClass();
                return $this->json($result, Response::HTTP_NOT_FOUND);
            }

            return $this->json($this->toPublicRecord($result), Response::HTTP_OK);
        });
    }

    /**
     * @throws Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/faqs/tags/{tagId}',
        operationId: 'getByTagId',
        description: 'This endpoint returns all the FAQs for the given tag ID and the language provided by '
        . '
        "Accept-Language"',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the FAQ.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'tagId',
        description: 'The tag ID.',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'integer'),
    )]
    #[OA\Response(
        response: 200,
        description: 'If the tag ID returns at least one FAQ.',
        content: new OA\MediaType\Json(example: [[
            'record_id' => 1,
            'record_lang' => 'en',
            'category_id' => 1,
            'record_title' => 'Is there life after death?',
            'record_preview' => 'Maybe!',
            'record_link' => '/phpmyfaq/content/1/1/en/is-there-life-after-death.html',
            'record_updated' => '20191010175452',
            'visits' => 3,
            'record_created' => '2018-09-03T21:30:17+02:00',
        ]]),
    )]
    #[OA\Response(
        response: 500,
        description: 'If fetching the tagged FAQs fails.',
        content: new OA\MediaType\Json(example: ['error' => 'Error message']),
    )]
    #[Route(path: 'v4.0/faqs/tags/{tagId}', name: 'api.faqs.by-tag-id', methods: ['GET'])]
    #[PublicAccess]
    public function getByTagId(Request $request): JsonResponse
    {
        return $this->withRequestLanguage($request, function () use ($request): JsonResponse {
            [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

            $this->faq->setUser($currentUser);
            $this->faq->setGroups($currentGroups);

            $tagId = (int) Filter::filterVar($request->attributes->get(key: 'tagId'), FILTER_VALIDATE_INT);

            $recordIds = $this->tags->getFaqsByTagId($tagId);

            try {
                $result = $this->faq->getFaqsByIds($recordIds);
                return $this->json($result, Response::HTTP_OK);
            } catch (Exception $exception) {
                return $this->json(['error' => $exception->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
            }
        });
    }

    /**
     * @throws \phpMyFAQ\Core\Exception|Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/faqs/popular',
        operationId: 'getPopular',
        description: 'This endpoint returns the popular FAQs for the given language provided by "Accept-Language".',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the FAQ.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Response(
        response: 200,
        description: "If there's at least one popular FAQ.",
        content: new OA\MediaType\Json(example: [[
            'date' => '2019-07-13T11:28:00+0200',
            'question' => 'How can I survive without phpMyFAQ?',
            'answer' => 'A good question!',
            'visits' => 10,
            'url' => 'https://www.example.org/content/1/36/de/how-can-i-survive-without-phpmyfaq.html',
        ]]),
    )]
    #[OA\Response(
        response: 404,
        description: "If there's not a single popular FAQ.",
        content: new OA\MediaType\Json(example: []),
    )]
    #[Route(path: 'v4.0/faqs/popular', name: 'api.faqs.popular', methods: ['GET'])]
    #[PublicAccess]
    public function getPopular(Request $request): JsonResponse
    {
        return $this->withRequestLanguage($request, function (): JsonResponse {
            [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

            $this->faqStatistics->setUser($currentUser);
            $this->faqStatistics->setGroups($currentGroups);

            $result = array_values($this->faqStatistics->getTopTenData());

            if ((is_countable($result) ? count($result) : 0) === 0) {
                return $this->json($result, Response::HTTP_NOT_FOUND);
            }

            return $this->json($result, Response::HTTP_OK);
        });
    }

    /**
     * @throws \phpMyFAQ\Core\Exception
     * @throws Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/faqs/latest',
        operationId: 'getLatest',
        description: 'This endpoint returns the latest FAQs for the given language provided by "Accept-Language".',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the FAQ.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Response(
        response: 200,
        description: "If there's at least one latest FAQ.",
        content: new OA\MediaType\Json(example: [[
            'date' => '2019-07-13T11:28:00+0200',
            'question' => 'How can I survive without phpMyFAQ?',
            'answer' => 'A good question!',
            'visits' => 10,
            'url' => 'https://www.example.org/content/1/36/de/how-can-i-survive-without-phpmyfaq.html',
        ]]),
    )]
    #[OA\Response(
        response: 404,
        description: "If there's not one latest FAQ.",
        content: new OA\MediaType\Json(example: []),
    )]
    #[Route(path: 'v4.0/faqs/latest', name: 'api.faqs.latest', methods: ['GET'])]
    #[PublicAccess]
    public function getLatest(Request $request): JsonResponse
    {
        return $this->withRequestLanguage($request, function (): JsonResponse {
            [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

            $this->faqStatistics->setUser($currentUser);
            $this->faqStatistics->setGroups($currentGroups);

            $result = array_values($this->faqStatistics->getLatestData());

            if ((is_countable($result) ? count($result) : 0) === 0) {
                return $this->json($result, Response::HTTP_NOT_FOUND);
            }

            return $this->json($result, Response::HTTP_OK);
        });
    }

    /**
     * @throws \phpMyFAQ\Core\Exception|Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/faqs/trending',
        operationId: 'getTrending',
        description: 'This endpoint returns the trending FAQs for the given language provided by "Accept-Language".',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the FAQ.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Response(
        response: 200,
        description: "If there's at least one trending FAQ.",
        content: new OA\MediaType\Json(example: [[
            'date' => '2019-07-13T11:28:00+0200',
            'question' => 'How can I survive without phpMyFAQ?',
            'answer' => 'A good question!',
            'visits' => 10,
            'url' => 'https://www.example.org/content/1/36/de/how-can-i-survive-without-phpmyfaq.html',
        ]]),
    )]
    #[OA\Response(
        response: 404,
        description: "If there's not a single trending FAQ.",
        content: new OA\MediaType\Json(example: []),
    )]
    #[Route(path: 'v4.0/faqs/trending', name: 'api.faqs.trending', methods: ['GET'])]
    #[PublicAccess]
    public function getTrending(Request $request): JsonResponse
    {
        return $this->withRequestLanguage($request, function (): JsonResponse {
            [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

            $this->faqStatistics->setUser($currentUser);
            $this->faqStatistics->setGroups($currentGroups);

            $result = array_values($this->faqStatistics->getTrendingData());

            if ((is_countable($result) ? count($result) : 0) === 0) {
                return $this->json($result, Response::HTTP_NOT_FOUND);
            }

            return $this->json($result, Response::HTTP_OK);
        });
    }

    /**
     * @throws \phpMyFAQ\Core\Exception|Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/faqs/sticky',
        operationId: 'getSticky',
        description: 'This endpoint returns the sticky FAQs for the given language provided by "Accept-Language".',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the FAQ.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Response(
        response: 200,
        description: "If there's at least one sticky FAQ.",
        content: new OA\MediaType\Json(example: [
            [
                'question' => 'How can I survive without phpMyFAQ?',
                'url' => 'https://www.example.org/content/1/36/de/how-can-i-survive-without-phpmyfaq.html',
                'id' => 8,
                'order' => 1,
            ],
            [
                'question' => 'Is there life after death?',
                'url' => 'https://www.example.org/content/1/1/de/is-there-life-after-death.html',
                'id' => 10,
                'order' => 2,
            ],
        ]),
    )]
    #[OA\Response(
        response: 404,
        description: "If there's not one sticky FAQ.",
        content: new OA\MediaType\Json(example: []),
    )]
    #[Route(path: 'v4.0/faqs/sticky', name: 'api.faqs.sticky', methods: ['GET'])]
    #[PublicAccess]
    public function getSticky(Request $request): JsonResponse
    {
        return $this->withRequestLanguage($request, function (): JsonResponse {
            [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

            $this->faq->setUser($currentUser);
            $this->faq->setGroups($currentGroups);

            $result = array_values($this->faq->getStickyFaqsData());

            if ((is_countable($result) ? count($result) : 0) === 0) {
                return $this->json($result, Response::HTTP_NOT_FOUND);
            }

            return $this->json($result, Response::HTTP_OK);
        });
    }

    /**
     * @throws \phpMyFAQ\Core\Exception|Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/faqs',
        operationId: 'getAll',
        description: 'This endpoint returns paginated FAQs for the given language provided by "Accept-Language". '
        . 'Anonymous callers only get the FAQs a reader can see: published and inside their publication window. '
        . 'If the configuration setting "api.onlyActiveFaqs" is disabled, a caller that sends a valid "x-pmf-token" '
        . 'header or a bearer credential (API key or OAuth2 access token) with the "faq.read" scope also gets '
        . 'drafts, scheduled and expired FAQs. A missing or invalid credential is not rejected, the list is '
        . 'filtered instead.',
        tags: ['Public Endpoints'],
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the FAQ.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter\Header(
        name: 'x-pmf-token',
        description: 'phpMyFAQ client API Token, generated in admin backend. Only needed to list FAQs that are not '
        . 'visible to readers while "api.onlyActiveFaqs" is disabled.',
        required: false,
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
        enum: ['id', 'title', 'author', 'updated', 'created'],
    ))]
    #[OA\Parameter(
        name: 'order',
        description: 'Sort direction',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', default: 'asc', enum: ['asc', 'desc']),
    )]
    #[OA\Response(response: 200, description: 'Returns paginated FAQs.', content: new OA\MediaType\Json(example: [
        'success' => true,
        'data' => [[
            'id' => '1',
            'lang' => 'en',
            'solution_id' => '1000',
            'revision_id' => '0',
            'status' => 'published',
            'sticky' => '0',
            'keywords' => '',
            'title' => 'Is there life after death?',
            'content' => 'Maybe!',
            'author' => 'phpMyFAQ User',
            'comment' => 'y',
            'updated' => '2009-10-10 17:54:00',
            'dateStart' => '00000000000000',
            'dateEnd' => '99991231235959',
            'created' => '2008-09-03T21:30:17+02:00',
        ]],
        'meta' => [
            'pagination' => [
                'total' => 50,
                'count' => 25,
                'per_page' => 25,
                'current_page' => 1,
                'total_pages' => 2,
                'links' => [
                    'first' => '/api/v4.0/faqs?page=1&per_page=25',
                    'last' => '/api/v4.0/faqs?page=2&per_page=25',
                    'prev' => null,
                    'next' => '/api/v4.0/faqs?page=2&per_page=25',
                ],
            ],
            'sorting' => [
                'field' => 'id',
                'order' => 'asc',
            ],
        ],
    ]))]
    #[Route(path: 'v4.0/faqs', name: 'api.faqs.list', methods: ['GET'])]
    #[PublicAccess]
    public function list(?Request $request = null): JsonResponse
    {
        $request ??= Request::createFromGlobals();
        return $this->withRequestLanguage($request, function () use ($request): JsonResponse {
            [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

            $this->faq->setUser($currentUser);
            $this->faq->setGroups($currentGroups);

            // Get pagination and sorting parameters
            $pagination = $this->getPaginationRequest($request);
            $sort = $this->getSortRequest(
                $request,
                allowedFields: ['id', 'title', 'author', 'updated', 'created'],
                defaultField: 'id',
                defaultOrder: 'asc',
            );

            // FAQs a reader cannot see (not published, or outside their publication window) are
            // only listed for a caller the write endpoints would accept, never anonymously.
            $onlyActive =
                (bool) $this->configuration->get('api.onlyActiveFaqs')
                || !$this->sendsValidApiCredential($request, ApiKeyScope::FAQ_READ);
            $ignoreOrphanedFaqs = (bool) $this->configuration->get('api.ignoreOrphanedFaqs');

            $condition = [
                'lang' => $this->configuration->getLanguage()->getLanguage(),
                'fcr.category_id' => $ignoreOrphanedFaqs ? 'IS NOT NULL' : null,
                'fd.status' => $onlyActive ? FaqStatus::Published->value : null,
            ];

            // Sorting and paging happen in the database: loading every FAQ into PHP only to
            // slice one page out of it would let a single unauthenticated request exhaust
            // memory and CPU on a large installation.
            $this->faq->getAllFaqs(
                $this->sortTypeForField($sort->getField()),
                $condition,
                $sort->getOrderSql(),
                $pagination->limit,
                $pagination->offset,
            );

            $publicRecords = array_map($this->toPublicRecord(...), array_values($this->faq->faqRecords));

            $response = $this->paginatedResponse(
                $request,
                data: $publicRecords,
                total: $this->faq->countAllFaqs($condition),
                pagination: $pagination,
                options: new PaginatedResponseOptions(sort: $sort),
            );

            // A list widened by a credential must not end up in a shared or browser cache
            if (!$onlyActive) {
                $response->headers->set(key: 'Cache-Control', values: 'private, no-store');
            }

            return $response;
        });
    }

    /**
     * @throws \phpMyFAQ\Core\Exception|\JsonException|Exception
     */
    #[OA\Operation\Post(
        path: '/api/v4.0/faq/create',
        operationId: 'createFaq',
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
        description: 'The category ID is a required value, the category name is optional. If the category name is '
        . 'present and the ID can be mapped, the category ID from the name will be used. If the category name '
        . 'cannot be mapped, a 409 error is thrown.',
        required: true,
        content: new OA\MediaType(
            mediaType: 'application/json',
            schema: new OA\Schema(
                required: [
                    'language',
                    'category-id',
                    'category-name',
                    'question',
                    'answer',
                    'keywords',
                    'author',
                    'email',
                    'is-active',
                    'is-sticky',
                ],
                properties: [
                    new OA\Property(property: 'language', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'category-id', schema: new OA\Schema(type: 'integer')),
                    new OA\Property(property: 'category-name', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'question', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'answer', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'keywords', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'author', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'email', schema: new OA\Schema(type: 'string')),
                    new OA\Property(property: 'is-active', schema: new OA\Schema(type: 'boolean')),
                    new OA\Property(property: 'is-sticky', schema: new OA\Schema(type: 'boolean')),
                ],
                type: 'object',
            ),
            example: '{
                "language": "de",
                "category-id": 1,
                "category-name": "Queen Songs",
                "question": "Is this the world we created?",
                "answer": "What did we do it for, is this the world we invaded, against the law, so it seems in the '
            . 'end, is this what we\'re all living for today",
                "keywords": "phpMyFAQ, FAQ, Foo, Bar",
                "author": "Freddie Mercury",
                "email": "freddie.mercury@example.org",
                "is-active": "true",
                "is-sticky": "false"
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
            'error' => 'It is not allowed, that the question title contains a hash.',
        ]),
    )]
    #[OA\Response(
        response: 409,
        description: 'If the category name cannot be mapped or the category ID does not exist.',
        content: new OA\MediaType\Json(example: [
            'stored' => false,
            'error' => 'The given category name was not found',
        ]),
    )]
    #[OA\Response(response: 401, description: 'If the user is not authenticated.')]
    #[Route(path: 'v4.0/faq/create', name: 'api.faq.create', methods: ['POST'])]
    #[ApiCredential(ApiKeyScope::FAQ_WRITE)]
    #[IsGranted(PermissionType::FAQ_ADD)]
    #[ChecksObject(FaqAction::Create)]
    #[MayCheckObject(FaqAction::Publish)]
    public function create(Request $request): JsonResponse
    {
        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $data = $this->getJsonObject($request);

        $currentLanguage = $this->configuration->getLanguage()->getLanguage();

        $category = new Category($this->configuration, $currentGroups, withPermission: true, user: $currentUser);
        $category->setLanguage($currentLanguage);

        $this->faq->setUser($currentUser);
        $this->faq->setGroups($currentGroups);

        $languageCode = Filter::filterVar($data->language ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $categoryId = Filter::filterVar($data->{'category-id'} ?? null, FILTER_VALIDATE_INT);
        $categoryName = null;

        if (property_exists($data, 'category-name') && $data->{'category-name'} !== null) {
            $categoryName = Filter::filterVar($data->{'category-name'}, FILTER_SANITIZE_SPECIAL_CHARS);
        }

        $question = Filter::filterHtml($data->question ?? '', '');
        $answer = Filter::filterHtml($data->answer ?? '', '');
        $keywords = Filter::filterVar($data->keywords ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $author = Filter::filterVar($data->author ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $email = Filter::filterVar($data->email ?? '', FILTER_SANITIZE_EMAIL, '');
        $isActive = Filter::filterVar($data->{'is-active'} ?? null, FILTER_VALIDATE_BOOLEAN);
        $isSticky = Filter::filterVar($data->{'is-sticky'} ?? null, FILTER_VALIDATE_BOOLEAN);

        // Check if the category name can be mapped
        if (!is_null($categoryName)) {
            $categoryIdFound = $category->getCategoryIdFromName($categoryName);
            if ($categoryIdFound === false) {
                $result = [
                    'stored' => false,
                    'error' => 'The given category name was not found.',
                ];

                return $this->json($result, Response::HTTP_CONFLICT);
            }

            $categoryId = $categoryIdFound;
        }

        if (!Language::isASupportedLanguage($languageCode)) {
            return $this->json([
                'stored' => false,
                'error' => 'The given language is not supported.',
            ], Response::HTTP_BAD_REQUEST);
        }

        if (!is_int($categoryId) || $categoryId < 1) {
            return $this->json([
                'stored' => false,
                'error' => 'A category ID or a category name is required.',
            ], Response::HTTP_BAD_REQUEST);
        }

        if (trim($question) === '') {
            return $this->json([
                'stored' => false,
                'error' => 'The question must not be empty.',
            ], Response::HTTP_BAD_REQUEST);
        }

        // The global right can be limited to categories and languages; the scope is part of
        // the right, so it has to hold for the category and language the FAQ is created in.
        $this->denyUnlessGranted(FaqAction::Create, Placement::in([$categoryId], $languageCode));

        // Checked after the scope, so a caller limited to some categories cannot probe which
        // other category ids exist. An FAQ in a category that does not exist would be stored
        // but reachable from no category page.
        if ($this->configuration->getLanguage()->isLanguageAvailable($categoryId, table: 'faqcategories') === []) {
            return $this->json([
                'stored' => false,
                'error' => 'The given category ID was not found.',
            ], Response::HTTP_CONFLICT);
        }

        if ($this->faq->hasTitleAHash($question)) {
            $result = [
                'stored' => false,
                'error' => 'It is not allowed, that the question title contains a hash.',
            ];
            return $this->json($result, Response::HTTP_BAD_REQUEST);
        }

        $categories = [$categoryId];
        $isActive = $isActive === true;
        $isSticky = $isSticky === true;

        // Creating an FAQ and making it public are separate rights.
        if ($isActive) {
            $this->denyUnlessGranted(FaqAction::Publish, Placement::in([(int) $categoryId], $languageCode));
        }

        $faqData = new FaqEntity();
        $faqData
            ->setLanguage($languageCode)
            ->setQuestion($question)
            ->setAnswer($answer)
            ->setKeywords($keywords)
            ->setAuthor($author)
            ->setEmail($email)
            ->setStatus($isActive ? FaqStatus::Published : FaqStatus::Draft)
            ->setSticky($isSticky)
            ->setComment(comment: false)
            ->setNotes(notes: '');

        $faqEntity = $this->faq->create($faqData);

        if ($faqEntity->getId() === null) {
            $result = [
                'stored' => false,
                'error' => 'Cannot add FAQ',
            ];
            return $this->json($result, Response::HTTP_BAD_REQUEST);
        }

        $this->faqMetaData
            ->setFaqId((int) $faqEntity->getId())
            ->setFaqLanguage($languageCode)
            ->setCategories(array_map(intval(...), $categories))
            ->save();

        return $this->json(['stored' => true], Response::HTTP_CREATED);
    }

    /**
     * @throws \phpMyFAQ\Core\Exception|\JsonException|Exception
     */
    #[OA\Operation\Put(
        path: '/api/v4.0/faq/update',
        operationId: 'updateFaq',
        description: 'Used to update a FAQ in one existing category.',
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
    #[OA\RequestBody(required: true, content: new OA\MediaType(
        mediaType: 'application/json',
        schema: new OA\Schema(
            required: [
                'faq-id',
                'language',
                'category-id',
                'question',
                'answer',
                'keywords',
                'author',
                'email',
                'is-active',
                'is-sticky',
            ],
            properties: [
                new OA\Property(property: 'faq-id', schema: new OA\Schema(type: 'integer')),
                new OA\Property(property: 'language', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'category-id', schema: new OA\Schema(type: 'integer')),
                new OA\Property(property: 'question', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'answer', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'keywords', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'author', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'email', schema: new OA\Schema(type: 'string')),
                new OA\Property(property: 'is-active', schema: new OA\Schema(type: 'boolean')),
                new OA\Property(property: 'is-sticky', schema: new OA\Schema(type: 'boolean')),
            ],
            type: 'object',
        ),
        example: '{
                "faq-id": 1,
                "language": "de",
                "category-id": 1,
                "question": "Is this the world we updated?",
                "answer": "What did we do it for, is this the world we invaded, against the law, so it seems in the " .
                    "end, is this what we\'re all living for today",
                "keywords": "phpMyFAQ, FAQ, Foo, Bar",
                "author": "Freddie Mercury",
                "email": "freddie.mercury@example.org",
                "is-active": "true",
                "is-sticky": "false"
            }',
    ))]
    #[OA\Response(
        response: 200,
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
            'error' => 'It is not allowed, that the question title contains a hash.',
        ]),
    )]
    #[OA\Response(response: 401, description: 'If the user is not authenticated.')]
    #[OA\Response(
        response: 404,
        description: 'If the FAQ does not exist or the user is not permitted to access it.',
        content: new OA\MediaType\Json(example: '{ "stored": false, "error": "The given FAQ was not found." }'),
    )]
    #[Route(path: 'v4.0/faq/update', name: 'api.faq.update', methods: ['PUT'])]
    #[ApiCredential(ApiKeyScope::FAQ_WRITE)]
    #[IsGranted(PermissionType::FAQ_EDIT)]
    #[ChecksObject(FaqAction::Edit)]
    #[MayCheckObject(FaqAction::Publish)]
    public function update(Request $request): JsonResponse
    {
        [$currentUser, $currentGroups] = CurrentUser::getCurrentUserGroupId($this->currentUser);

        $data = $this->getJsonObject($request);

        $currentLanguage = $this->configuration->getLanguage()->getLanguage();

        $category = new Category($this->configuration, $currentGroups, withPermission: true, user: $currentUser);
        $category->setLanguage($currentLanguage);

        $this->faq->setUser($currentUser);
        $this->faq->setGroups($currentGroups);

        $faqId = Filter::filterVar($data->{'faq-id'} ?? null, FILTER_VALIDATE_INT);
        $languageCode = Filter::filterVar($data->language ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $question = Filter::filterHtml($data->question ?? '', '');
        $answer = Filter::filterHtml($data->answer ?? '', '');
        $keywords = Filter::filterVar($data->keywords ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $author = Filter::filterVar($data->author ?? '', FILTER_SANITIZE_SPECIAL_CHARS, '');
        $email = Filter::filterVar($data->email ?? '', FILTER_SANITIZE_EMAIL, '');
        $isActive = Filter::filterVar($data->{'is-active'} ?? null, FILTER_VALIDATE_BOOLEAN);
        $isSticky = Filter::filterVar($data->{'is-sticky'} ?? null, FILTER_VALIDATE_BOOLEAN);

        if ($faqId === null) {
            $result = [
                'stored' => false,
                'error' => 'Cannot update FAQ',
            ];
            return $this->json($result, Response::HTTP_BAD_REQUEST);
        }

        // Object-level authorization: the global "edit FAQ" right alone is not sufficient.
        // The requester must also be permitted to access the very record they want to modify,
        // otherwise a valid FAQ ID would be enough to rewrite restricted or pending records.
        // Non-existing and non-permitted records are treated alike to mirror the read path.
        if (!$this->faq->isFaqEditableForUser($faqId, $languageCode)) {
            $result = [
                'stored' => false,
                'error' => 'The given FAQ was not found.',
            ];
            return $this->json($result, Response::HTTP_NOT_FOUND);
        }

        // The "edit FAQ" right can be limited to categories and languages. The record ACL above
        // only tells whether the requester may see the FAQ; the FAQ voter decides whether the right
        // applies to the categories and language the FAQ lives in.
        $this->denyUnlessGranted(FaqAction::Edit, new StoredFaqInLanguage($faqId, $languageCode));

        if ($this->faq->hasTitleAHash($question)) {
            $result = [
                'stored' => false,
                'error' => 'It is not allowed, that the question title contains a hash.',
            ];
            return $this->json($result, Response::HTTP_BAD_REQUEST);
        }

        $isActive = $isActive === true;
        $isSticky = $isSticky === true;

        // The boolean can only express published/not-published; a deactivating update must
        // not flatten an editorial state it cannot see, so review stays review.
        $currentStatus = $this->faq->getStatus($faqId, $languageCode);
        $status = match (true) {
            $isActive => FaqStatus::Published,
            $currentStatus === FaqStatus::Published => FaqStatus::Draft,
            default => $currentStatus,
        };

        // Editing an FAQ and deciding that it goes live are separate rights, so a change of
        // the publication state needs FAQ_PUBLISH on top of the FAQ_EDIT guard above.
        if ($isActive !== ($currentStatus === FaqStatus::Published)) {
            $this->denyUnlessGranted(FaqAction::Publish, new StoredFaqInLanguage($faqId, $languageCode));
        }

        // The update writes the editorial columns of the record, so the ones this endpoint does
        // not accept have to be carried over from the stored record instead of being reset.
        // The publication window is not among them: an entity without a window leaves the
        // stored date_start / date_end untouched.
        $this->faq->getFaq($faqId, faqRevisionId: null, isAdmin: true, faqLanguage: $languageCode);
        $storedRecord = $this->faq->faqRecord;

        $faqEntity = new FaqEntity();
        $faqEntity
            ->setId($faqId)
            ->setRevisionId((int) ($storedRecord['revision_id'] ?? 0))
            ->setLanguage($languageCode)
            ->setQuestion($question)
            ->setAnswer($answer)
            ->setKeywords($keywords)
            ->setAuthor($author)
            ->setEmail($email)
            ->setStatus($status)
            ->setSticky($isSticky)
            ->setComment(($storedRecord['comment'] ?? '') === 'y')
            ->setNotes((string) ($storedRecord['notes'] ?? ''));

        $this->faq->update($faqEntity);

        return $this->json(['stored' => true], Response::HTTP_OK);
    }

    /**
     * Strips fields that must never leave the server through the unauthenticated public
     * endpoints: the author e-mail address and the editor-only "private notes" field.
     * The author name follows the same "Author visibility (GDPR)" rule as the HTML
     * frontend and the PDF export: a registered user who opted out is shown as "n/a".
     *
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    private function toPublicRecord(array $record): array
    {
        if (array_key_exists('author', $record)) {
            $record['author'] = $this->currentUser->getUserVisibilityByEmail((string) ($record['email'] ?? ''))
                ? $record['author']
                : 'n/a';
        }

        unset($record['email'], $record['notes']);

        return $record;
    }

    private function applyRequestLanguage(Request $request): void
    {
        $currentLanguage = $this->resolveRequestLanguage($request);
        Language::$language = $currentLanguage;
        $this->session->set(name: 'lang', value: $currentLanguage);
        $this->configuration->setLanguage($this->language);
    }

    private function resolveRequestLanguage(Request $request): string
    {
        foreach ($request->getLanguages() as $language) {
            if (Language::isASupportedLanguage(strtoupper($language))) {
                return strtolower($language);
            }

            $shortLanguage = substr(string: $language, offset: 0, length: 2);
            if (Language::isASupportedLanguage(strtoupper($shortLanguage))) {
                return strtolower($shortLanguage);
            }
        }

        return $this->configuration->getLanguage()->getLanguage();
    }

    /** @param callable(): JsonResponse $callback */
    private function withRequestLanguage(Request $request, callable $callback): JsonResponse
    {
        $previousLanguage = $this->configuration->getLanguage()->getLanguage();
        $previousStaticLanguage = Language::$language;

        try {
            $this->applyRequestLanguage($request);
            return $callback();
        } finally {
            Language::$language = $previousStaticLanguage !== '' ? $previousStaticLanguage : $previousLanguage;
            $this->session->set(name: 'lang', value: Language::$language);
            $this->configuration->setLanguage($this->language);
        }
    }

    /**
     * Maps a validated API sort field to the sorting the FAQ facade applies in SQL.
     */
    private function sortTypeForField(?string $field): int
    {
        return match ($field) {
            'title' => Faq::SORTING_TYPE_FAQTITLE,
            'author' => Faq::SORTING_TYPE_AUTHOR,
            'updated' => Faq::SORTING_TYPE_UPDATED,
            'created' => Faq::SORTING_TYPE_CREATED,
            default => Faq::SORTING_TYPE_CATID_FAQID,
        };
    }
}
