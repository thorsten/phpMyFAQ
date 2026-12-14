<?php

/**
 * The Admin Elasticsearch Controller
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
 * @since     2023-10-26
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use Elastic\Elasticsearch\Exception\ClientResponseException;
use Elastic\Elasticsearch\Exception\ServerResponseException;
use Elastic\Elasticsearch\Response\Elasticsearch as ElasticsearchResponse;
use Elastic\Transport\Exception\NoNodeAvailableException;
use JsonException;
use phpMyFAQ\Controller\AbstractController;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Faq;
use phpMyFAQ\Instance\Search\Elasticsearch;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ElasticsearchController extends AbstractController
{
    public function __construct(
        private readonly Elasticsearch $elasticsearch,
        private readonly Faq $faq,
        private readonly CustomPage $customPage,
    ) {
        parent::__construct();
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'elasticsearch/create', name: 'admin.api.elasticsearch.create', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function create(Request $request): JsonResponse
    {
        if (!$this->isValidCsrfToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $this->elasticsearch->withLongRunningClient()->createIndex();
            return $this->json([
                'success' => Translation::get('msgAdminElasticsearchCreateIndex_success'),
            ], Response::HTTP_OK);
        } catch (Exception $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'elasticsearch/drop', name: 'admin.api.elasticsearch.drop', methods: ['DELETE'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function drop(Request $request): JsonResponse
    {
        if (!$this->isValidCsrfToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $this->elasticsearch->withLongRunningClient()->dropIndex();
            return $this->json([
                'success' => Translation::get('msgAdminElasticsearchDropIndex_success'),
            ], Response::HTTP_OK);
        } catch (Exception $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    /**
     * @throws \Exception
     */
    #[Route(path: 'elasticsearch/import', name: 'admin.api.elasticsearch.import', methods: ['POST'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function import(Request $request): JsonResponse
    {
        if (!$this->isValidCsrfToken($request)) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        $this->faq->getAllFaqs();

        // A large import takes longer than the web timeout of the search client allows
        $elasticsearch = $this->elasticsearch->withLongRunningClient();

        // Index FAQs
        $bulkIndexResult = $elasticsearch->bulkIndex($this->faq->faqRecords);
        if (!array_key_exists('success', $bulkIndexResult)) {
            return $this->json(['error' => $bulkIndexResult], Response::HTTP_BAD_REQUEST);
        }

        // Index the visible custom pages only: an inactive or expired page must not be found
        $pages = $this->customPage->getAllPages(activeOnly: true);

        $bulkIndexPagesResult = $elasticsearch->bulkIndexCustomPages($pages);
        if (!array_key_exists('success', $bulkIndexPagesResult)) {
            return $this->json([
                'error' => 'FAQs indexed but custom pages failed: ' . (string) json_encode($bulkIndexPagesResult),
            ], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['success' => Translation::get(key: 'ad_es_create_import_success')], Response::HTTP_OK);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'elasticsearch/statistics', name: 'admin.api.elasticsearch.statistics', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function statistics(): JsonResponse
    {
        $elasticsearchConfiguration = $this->configuration->getElasticsearchConfig();

        $indexName = $elasticsearchConfiguration->getIndex();
        try {
            $statsResponse = $this->configuration->getElasticsearch()->indices()->stats(['index' => $indexName]);
            if (!$statsResponse instanceof ElasticsearchResponse) {
                throw new \RuntimeException('Unexpected asynchronous Elasticsearch response.');
            }

            return $this->json([
                'index' => $indexName,
                'stats' => $statsResponse->asArray(),
            ], Response::HTTP_OK);
        } catch (ClientResponseException|NoNodeAvailableException|ServerResponseException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    #[Route(path: 'elasticsearch/healthcheck', name: 'admin.api.elasticsearch.healthcheck', methods: ['GET'])]
    #[IsGranted(PermissionType::CONFIGURATION_EDIT)]
    public function healthcheck(): JsonResponse
    {
        $isAvailable = $this->elasticsearch->isAvailable();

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

        return Token::getInstance($this->session)->verifyToken('elasticsearch', $csrfToken);
    }
}
