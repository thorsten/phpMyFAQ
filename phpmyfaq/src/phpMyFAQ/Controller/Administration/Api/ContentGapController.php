<?php

/**
 * Admin API for the content gaps.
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use InvalidArgumentException;
use phpMyFAQ\ContentGap\ContentGapCsvExporter;
use phpMyFAQ\ContentGap\ContentGapFilter;
use phpMyFAQ\ContentGap\ContentGapService;
use phpMyFAQ\ContentGap\LowRatedFaq;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq\QueryHelper;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

final class ContentGapController extends AbstractController
{
    public function __construct(
        private readonly ContentGapService $contentGapService,
    ) {
        parent::__construct();
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'content-gaps/searches', name: 'admin.api.content-gaps.searches', methods: ['GET'])]
    public function searches(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::STATISTICS_VIEWLOGS);

        return $this->listFor($request, $this->contentGapService->getZeroResultSearches(...));
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'content-gaps/ratings', name: 'admin.api.content-gaps.ratings', methods: ['GET'])]
    public function ratings(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::STATISTICS_VIEWLOGS);

        return $this->listFor($request, $this->lowestRatedFaqs(...));
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'content-gaps/questions', name: 'admin.api.content-gaps.questions', methods: ['GET'])]
    public function questions(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::STATISTICS_VIEWLOGS);

        return $this->listFor($request, $this->contentGapService->getUnansweredQuestions(...));
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'content-gaps/export', name: 'admin.api.content-gaps.export', methods: ['GET'])]
    public function export(Request $request): Response
    {
        $this->userHasPermission(PermissionType::STATISTICS_VIEWLOGS);

        try {
            $filter = ContentGapFilter::fromQuery($request->query->all());
        } catch (InvalidArgumentException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $response = new Response(ContentGapCsvExporter::export(
            $this->contentGapService->getZeroResultSearches($filter),
            $this->lowestRatedFaqs($filter),
            $this->contentGapService->getUnansweredQuestions($filter),
        ));
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set(
            'Content-Disposition',
            'attachment; filename="content-gaps-' . date('Y-m-d-His') . '.csv"',
        );

        return $response;
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'content-gaps', name: 'admin.api.content-gaps.clear', methods: ['DELETE'])]
    public function clear(Request $request): JsonResponse
    {
        $this->userHasPermission(PermissionType::STATISTICS_VIEWLOGS);

        $data = $this->getJsonObject($request);

        if (!Token::getInstance($this->session)->verifyToken('clear-content-gaps', (string) ($data->csrfToken ?? ''))) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $this->contentGapService->clear();
        } catch (Throwable $throwable) {
            $this->configuration->getLogger()->error('Deleting the content gap data failed.', [
                'message' => $throwable->getMessage(),
            ]);

            return $this->json([
                'error' => Translation::get(key: 'msgContentGapsClearFailed'),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => Translation::get(key: 'msgContentGapsCleared')], Response::HTTP_OK);
    }

    /**
     * The lowest rated FAQs among those the current admin may read.
     *
     * @return list<LowRatedFaq>
     */
    private function lowestRatedFaqs(ContentGapFilter $filter): array
    {
        return $this->contentGapService->getLowestRatedFaqs($filter, QueryHelper::forCurrentUser($this->currentUser));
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
