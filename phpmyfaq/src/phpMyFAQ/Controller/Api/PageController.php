<?php

/**
 * The Page Controller for the REST API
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
 * @since     2026-12-14
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use DateTimeInterface;
use OpenApi\Spec as OA;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PageController extends AbstractApiController
{
    /** Sort fields of the old news endpoint and the page column each one stands for. */
    private const array LEGACY_NEWS_SORT_FIELDS = [
        'id' => 'id',
        'datum' => 'published',
        'header' => 'page_title',
        'author_name' => 'author_name',
    ];

    /** Sort fields of the page endpoint and the page column each one stands for. */
    private const array PAGE_SORT_FIELDS = [
        'id' => 'id',
        'published' => 'published',
        'title' => 'page_title',
    ];

    #[OA\Operation\Get(path: '/api/v4.0/pages', operationId: 'getPages', tags: ['Public Endpoints'])]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the pages.',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'type',
        description: 'Only pages of this type',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', enum: ['page', 'news']),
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
        schema: new OA\Schema(type: 'string', default: 'published', enum: ['id', 'published', 'title']),
    )]
    #[OA\Parameter(
        name: 'order',
        description: 'Sort direction',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', default: 'desc', enum: ['asc', 'desc']),
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the paginated pages that are active and not expired, for the language provided by "Accept-Language".',
        content: new OA\MediaType\Json(example: [
            'success' => true,
            'data' => [[
                'id' => 1,
                'lang' => 'en',
                'type' => 'news',
                'title' => 'Hello, World!',
                'slug' => 'hello-world',
                'content' => 'Hello, phpMyFAQ!',
                'authorName' => 'phpMyFAQ User',
                'published' => '2026-08-23T20:43:00+02:00',
                'updated' => null,
                'expires' => null,
                'allowComments' => true,
                'link' => null,
                'linkTitle' => null,
                'linkTarget' => null,
                'url' => 'https://www.example.org/page/hello-world.html',
            ]],
            'meta' => [
                'pagination' => [
                    'total' => 50,
                    'count' => 25,
                    'per_page' => 25,
                    'current_page' => 1,
                    'total_pages' => 2,
                    'links' => [
                        'first' => '/api/v4.0/pages?page=1&per_page=25',
                        'last' => '/api/v4.0/pages?page=2&per_page=25',
                        'prev' => null,
                        'next' => '/api/v4.0/pages?page=2&per_page=25',
                    ],
                ],
                'sorting' => [
                    'field' => 'published',
                    'order' => 'desc',
                ],
            ],
        ]),
    )]
    #[OA\Response(response: 400, description: 'If the type is neither "page" nor "news".')]
    #[Route(path: 'v4.0/pages', name: 'api.pages.list', methods: ['GET'])]
    #[PublicAccess]
    public function list(Request $request): JsonResponse
    {
        $typeParameter = $request->query->get('type');
        $type = null;
        if ($typeParameter !== null && $typeParameter !== '') {
            $type = PageType::tryFrom($typeParameter);
            if (!$type instanceof PageType) {
                return $this->errorResponse(
                    message: 'The type must be "page" or "news".',
                    code: 'INVALID_PARAMETER',
                    status: Response::HTTP_BAD_REQUEST,
                );
            }
        }

        $pagination = $this->getPaginationRequest($request);
        $sort = $this->getSortRequest(
            $request,
            allowedFields: array_keys(self::PAGE_SORT_FIELDS),
            defaultField: 'published',
            defaultOrder: 'desc',
        );

        $customPage = new CustomPage($this->configuration);
        $pages = $customPage->getVisiblePagesPaginated(
            limit: $pagination->limit,
            offset: $pagination->offset,
            sortField: self::PAGE_SORT_FIELDS[$sort->getField() ?? 'published'],
            sortOrder: $sort->getOrderSql(),
            type: $type,
        );

        return $this->paginatedResponse(
            $request,
            data: array_map($this->toPageItem(...), $pages),
            total: $customPage->countPages(activeOnly: true, type: $type),
            pagination: $pagination,
            options: new PaginatedResponseOptions(sort: $sort),
        );
    }

    // The old news endpoint, answered from the pages of type news. Deprecated, removed in phpMyFAQ 4.4.
    #[OA\Operation\Get(
        path: '/api/v4.0/news',
        operationId: 'getNews',
        tags: ['Public Endpoints'],
        description: 'Deprecated: use /api/v4.0/pages?type=news. This endpoint is removed in phpMyFAQ 4.4. The id is the id of the page and the url is the URL of the page.',
        deprecated: true,
    )]
    #[OA\Parameter\Header(
        name: 'Accept-Language',
        description: 'The language code for the news.',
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
        default: 'datum',
        enum: ['id', 'datum', 'header', 'author_name'],
    ))]
    #[OA\Parameter(
        name: 'order',
        description: 'Sort direction',
        in: 'query',
        required: false,
        schema: new OA\Schema(type: 'string', default: 'desc', enum: ['asc', 'desc']),
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns paginated news for the given language provided by "Accept-Language".',
        content: new OA\MediaType\Json(example: [
            'success' => true,
            'data' => [[
                'id' => 1,
                'lang' => 'en',
                'date' => '2019-08-23T20:43:00+0200',
                'header' => 'Hallo, World!',
                'content' => 'Hello, phpMyFAQ!',
                'authorName' => 'phpMyFAQ User',
                'active' => true,
                'allowComments' => true,
                'link' => '',
                'linkTitle' => '',
                'target' => '',
                'url' => 'https://www.example.org/news/1/de/hallo-phpmyfaq.html',
            ]],
            'meta' => [
                'pagination' => [
                    'total' => 50,
                    'count' => 25,
                    'per_page' => 25,
                    'current_page' => 1,
                    'total_pages' => 2,
                    'links' => [
                        'first' => '/api/v4.0/news?page=1&per_page=25',
                        'last' => '/api/v4.0/news?page=2&per_page=25',
                        'prev' => null,
                        'next' => '/api/v4.0/news?page=2&per_page=25',
                    ],
                ],
                'sorting' => [
                    'field' => 'datum',
                    'order' => 'desc',
                ],
            ],
        ]),
    )]
    #[Route(path: 'v4.0/news', name: 'api.news.list', methods: ['GET'])]
    #[PublicAccess]
    public function news(Request $request): JsonResponse
    {
        $pagination = $this->getPaginationRequest($request);
        $sort = $this->getSortRequest(
            $request,
            allowedFields: array_keys(self::LEGACY_NEWS_SORT_FIELDS),
            defaultField: 'datum',
            defaultOrder: 'desc',
        );

        $customPage = new CustomPage($this->configuration);
        $pages = $customPage->getVisiblePagesPaginated(
            limit: $pagination->limit,
            offset: $pagination->offset,
            sortField: self::LEGACY_NEWS_SORT_FIELDS[$sort->getField() ?? 'datum'],
            sortOrder: $sort->getOrderSql(),
            type: PageType::News,
        );

        $response = $this->paginatedResponse(
            $request,
            data: array_map($this->toLegacyNewsItem(...), $pages),
            total: $customPage->countPages(activeOnly: true, type: PageType::News),
            pagination: $pagination,
            options: new PaginatedResponseOptions(sort: $sort),
        );
        $response->headers->set('Deprecation', 'true');

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function toPageItem(CustomPageEntity $page): array
    {
        $link = $page->getExternalLink();

        return [
            'id' => $page->getId(),
            'lang' => $page->getLanguage(),
            'type' => $page->getPageType()->value,
            'title' => $page->getPageTitle(),
            'slug' => $page->getSlug(),
            'content' => $page->getContent(),
            'authorName' => $page->getAuthorName(),
            'published' => $page->getPublicationDate()->format(DateTimeInterface::ATOM),
            'updated' => $page->getUpdated()?->format(DateTimeInterface::ATOM),
            'expires' => $page->getExpires()?->format(DateTimeInterface::ATOM),
            'allowComments' => $page->allowsComments(),
            'link' => $link?->url,
            'linkTitle' => $link?->title,
            'linkTarget' => $link?->target,
            'url' => $this->pageUrl($page),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toLegacyNewsItem(CustomPageEntity $page): array
    {
        $link = $page->getExternalLink();

        return [
            'id' => $page->getId(),
            'lang' => $page->getLanguage(),
            'date' => $page->getPublicationDate()->format(DATE_ATOM),
            'header' => $page->getPageTitle(),
            'content' => $page->getContent(),
            'authorName' => $page->getAuthorName(),
            'active' => true,
            'allowComments' => $page->allowsComments(),
            'link' => $link->url ?? '',
            'linkTitle' => $link->title ?? '',
            'target' => $link->target ?? '',
            'url' => $this->pageUrl($page),
        ];
    }

    private function pageUrl(CustomPageEntity $page): string
    {
        return $this->configuration->getDefaultUrl() . 'page/' . $page->getSlug() . '.html';
    }
}
