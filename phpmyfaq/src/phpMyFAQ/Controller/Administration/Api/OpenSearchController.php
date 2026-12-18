<?php

/**
 * The Admin OpenSearch Controller
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2025-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2025-05-12
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use JsonException;
use OpenSearch\Exception\HttpException;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq;
use phpMyFAQ\Instance\Search\OpenSearch;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Psr\Http\Client\ClientExceptionInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class OpenSearchController extends AbstractController
{
    public function __construct(
        private readonly OpenSearch $openSearch,
        private readonly Faq $faq,
        private readonly CustomPage $customPage,
    ) {
        parent::__construct();
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'opensearch/create', name: 'admin.api.opensearch.create', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function create(Request $request): JsonResponse
    {
        if (!$this->isValidCsrfToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $this->openSearch->withLongRunningClient()->createIndex();
            return $this->json([
                'success' => Translation::get('msgAdminOpenSearchCreateIndex_success'),
            ], Response::HTTP_OK);
        } catch (Exception|\Exception $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'opensearch/drop', name: 'admin.api.opensearch.drop', methods: ['DELETE'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function drop(Request $request): JsonResponse
    {
        if (!$this->isValidCsrfToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $this->openSearch->withLongRunningClient()->dropIndex();
            return $this->json([
                'success' => Translation::get('msgAdminOpenSearchDropIndex_success'),
            ], Response::HTTP_OK);
        } catch (Exception $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'opensearch/import', name: 'admin.api.opensearch.import', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function import(Request $request): JsonResponse
    {
        if (!$this->isValidCsrfToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $this->faq->getAllFaqs();

        // A large import takes longer than the web timeout of the search client allows
        $openSearch = $this->openSearch->withLongRunningClient();

        // Index FAQs
        $bulkIndexResult = $openSearch->bulkIndex($this->faq->faqRecords);
        if (!array_key_exists('success', $bulkIndexResult)) {
            return $this->json(['error' => $bulkIndexResult], Response::HTTP_BAD_REQUEST);
        }

        // Index the visible custom pages only: an inactive or expired page must not be found
        $pages = $this->customPage->getAllPages(activeOnly: true);

        $bulkIndexPagesResult = $openSearch->bulkIndexCustomPages($pages);
        if (!array_key_exists('success', $bulkIndexPagesResult)) {
            return $this->json([
                'error' => 'FAQs indexed but custom pages failed: ' . (string) json_encode($bulkIndexPagesResult),
            ], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['success' => Translation::get(key: 'ad_os_create_import_success')], Response::HTTP_OK);
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'opensearch/statistics', name: 'admin.api.opensearch.statistics', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function statistics(): JsonResponse
    {
        $openSearchConfiguration = $this->configuration->getOpenSearchConfig();

        $indexName = $openSearchConfiguration->getIndex();

        try {
            return $this->json([
                'index' => $indexName,
                'stats' => $this->configuration->getOpenSearch()->indices()->stats(['index' => $indexName]),
            ], Response::HTTP_OK);
        } catch (HttpException|ClientExceptionInterface $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'opensearch/healthcheck', name: 'admin.api.opensearch.healthcheck', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function healthcheck(): JsonResponse
    {
        $isAvailable = $this->openSearch->isAvailable();

        return $this->json(
            [
                'available' => $isAvailable,
                'status' => $isAvailable ? 'healthy' : 'unavailable',
            ],
            $isAvailable ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
        );
    }

    private function isValidCsrfToken(Request $request): bool
    {
        try {
            $csrfToken = (string) ($this->getJsonObject($request)->csrf ?? '');
        } catch (JsonException) {
            return false;
        }

        return Token::getInstance($this->session)->verifyToken('opensearch', $csrfToken);
    }
}
