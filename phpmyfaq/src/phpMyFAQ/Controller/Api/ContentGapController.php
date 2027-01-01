<?php

/**
 * The content gap API controller.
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use Exception;
use InvalidArgumentException;
use OpenApi\Spec as OA;
use phpMyFAQ\ContentGap\ContentGapFilter;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\Enums\ApiKeyScope;
use phpMyFAQ\Faq\QueryHelper;
use phpMyFAQ\Security\Attribute\ApiCredential;
use phpMyFAQ\Security\Attribute\PublicAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ContentGapController extends AbstractApiController
{
    public function __construct(
        private readonly ContentGapService $contentGapService,
    ) {
        parent::__construct();
    }

    /**
     * @throws Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/content-gaps/searches',
        operationId: 'getContentGapSearches',
        description: 'Returns the searches that found nothing, most frequent first. '
        . 'Requires the "x-pmf-token" or a bearer credential with the "statistics.read" scope.',
        tags: ['Endpoints with Authentication'],
    )]
    #[OA\Parameter\Header(
        name: 'x-pmf-token',
        description: 'phpMyFAQ client API Token, generated in admin backend. Not needed when the request sends a '
        . 'bearer credential (API key or OAuth2 access token) in the "Authorization" header.',
        required: false,
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'language',
        description: 'Language code, e.g. "en"',
        in: 'query',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'category',
        description: 'Only searches restricted to this category id',
        in: 'query',
        schema: new OA\Schema(type: 'integer'),
    )]
    #[OA\Parameter(
        name: 'from',
        description: 'First day, YYYY-MM-DD',
        in: 'query',
        schema: new OA\Schema(type: 'string', format: 'date'),
    )]
    #[OA\Parameter(
        name: 'to',
        description: 'Last day (inclusive), YYYY-MM-DD',
        in: 'query',
        schema: new OA\Schema(type: 'string', format: 'date'),
    )]
    #[OA\Parameter(
        name: 'limit',
        description: 'Number of rows, 1 to 500, default 50',
        in: 'query',
        schema: new OA\Schema(type: 'integer'),
    )]
    #[OA\Response(response: 200, description: 'The searches without results.', content: new OA\MediaType\Json(example: [
        [
            'searchTerm' => 'single sign-on',
            'language' => 'en',
            'count' => 12,
            'lastSearched' => '2026-12-06 17:42:10',
        ],
    ]))]
    #[OA\Response(response: 400, description: 'A filter parameter is invalid; "error" names it.')]
    #[OA\Response(response: 401, description: 'If the credential is missing or invalid.')]
    #[Route(path: 'v4.0/content-gaps/searches', name: 'api.content-gaps.searches', methods: ['GET'])]
    #[ApiCredential(ApiKeyScope::STATISTICS_READ)]
    #[PublicAccess]
    public function searches(Request $request): JsonResponse
    {
        return $this->listFor($request, $this->contentGapService->getZeroResultSearches(...));
    }

    /**
     * @throws Exception
     */
    #[OA\Operation\Get(
        path: '/api/v4.0/content-gaps/ratings',
        operationId: 'getContentGapRatings',
        description: 'Returns the FAQs with the lowest average rating and, per FAQ, how often each reason was given. '
        . 'Only FAQs the credential may read are listed. The time range restricts the reason counts. '
        . 'Requires the "x-pmf-token" or a bearer credential with the "statistics.read" scope.',
        tags: ['Endpoints with Authentication'],
    )]
    #[OA\Parameter\Header(
        name: 'x-pmf-token',
        description: 'phpMyFAQ client API Token, generated in admin backend. Not needed when the request sends a '
        . 'bearer credential (API key or OAuth2 access token) in the "Authorization" header.',
        required: false,
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'language',
        description: 'Language code, e.g. "en"',
        in: 'query',
        schema: new OA\Schema(type: 'string'),
    )]
    #[OA\Parameter(
        name: 'category',
        description: 'Only FAQs of this category id',
        in: 'query',
        schema: new OA\Schema(type: 'integer'),
    )]
    #[OA\Parameter(
        name: 'from',
        description: 'First day of the reason counts, YYYY-MM-DD',
        in: 'query',
        schema: new OA\Schema(type: 'string', format: 'date'),
    )]
    #[OA\Parameter(
        name: 'to',
        description: 'Last day (inclusive) of the reason counts, YYYY-MM-DD',
        in: 'query',
        schema: new OA\Schema(type: 'string', format: 'date'),
    )]
    #[OA\Parameter(
        name: 'limit',
        description: 'Number of rows, 1 to 500, default 50',
        in: 'query',
        schema: new OA\Schema(type: 'integer'),
    )]
    #[OA\Response(response: 200, description: 'The lowest rated FAQs.', content: new OA\MediaType\Json(example: [
        [
            'faqId' => 42,
            'language' => 'en',
            'question' => 'How do I reset my password?',
            'averageRating' => 1.75,
            'votes' => 8,
            'reasons' => ['outdated' => 3, 'incomplete' => 1, 'hard_to_understand' => 0, 'did_not_answer' => 2],
        ],
    ]))]
    #[OA\Response(response: 400, description: 'A filter parameter is invalid; "error" names it.')]
    #[OA\Response(response: 401, description: 'If the credential is missing or invalid.')]
    #[Route(path: 'v4.0/content-gaps/ratings', name: 'api.content-gaps.ratings', methods: ['GET'])]
    #[ApiCredential(ApiKeyScope::STATISTICS_READ)]
    #[PublicAccess]
    public function ratings(Request $request): JsonResponse
    {
        $requester = QueryHelper::forCurrentUser($this->currentUser);

        return $this->listFor($request, fn(
            ContentGapFilter $filter,
        ): array => $this->contentGapService->getLowestRatedFaqs($filter, $requester));
    }

    /**
     * @param callable(ContentGapFilter): list<\JsonSerializable> $list
     */
    private function listFor(Request $request, callable $list): JsonResponse
    {
        try {
            $filter = ContentGapFilter::fromQuery($request->query->all());
        } catch (InvalidArgumentException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json($list($filter), Response::HTTP_OK);
    }
}
