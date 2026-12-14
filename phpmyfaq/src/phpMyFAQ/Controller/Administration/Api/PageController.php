<?php

/**
 * The Admin Page API Controller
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
 * @since     2026-01-15
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use DateTime;
use Exception;
use phpMyFAQ\CustomPage;
use phpMyFAQ\CustomPage\NewsFieldsReader;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\AdminLogType;
use phpMyFAQ\Enums\PageType;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Filter;
use phpMyFAQ\Instance\Search\Elasticsearch;
use phpMyFAQ\Instance\Search\OpenSearch;
use phpMyFAQ\Security\Attribute\IsGranted;
use phpMyFAQ\Session\Token;
use phpMyFAQ\Translation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PageController extends AbstractAdministrationApiController
{
    public function __construct(
        private readonly Elasticsearch $elasticsearch,
        private readonly OpenSearch $openSearch,
    ) {
        parent::__construct();
    }

    /**
     * Index a custom page in Elasticsearch and OpenSearch
     *
     * @param array<string, mixed> $pageData
     * @throws Exception
     */
    private function indexCustomPage(array $pageData): void
    {
        // Index in Elasticsearch if enabled
        if ($this->configuration->get(item: 'search.enableElasticsearch')) {
            try {
                $this->elasticsearch->indexCustomPage($pageData);
            } catch (Exception $e) {
                $this->configuration->getLogger()->error('Failed to index custom page in Elasticsearch', [
                    'error' => $e->getMessage(),
                    'page_id' => $pageData['id'] ?? null,
                ]);
            }
        }

        // Index in OpenSearch if enabled
        if ($this->configuration->get(item: 'search.enableOpenSearch')) {
            try {
                $this->openSearch->indexCustomPage($pageData);
            } catch (Exception $e) {
                $this->configuration->getLogger()->error('Failed to index custom page in OpenSearch', [
                    'error' => $e->getMessage(),
                    'page_id' => $pageData['id'] ?? null,
                ]);
            }
        }
    }

    /**
     * Update a custom page in Elasticsearch and OpenSearch
     *
     * @param array<string, mixed> $pageData
     * @throws Exception
     */
    private function updateCustomPageIndex(array $pageData): void
    {
        // Update in Elasticsearch if enabled
        if ($this->configuration->get(item: 'search.enableElasticsearch')) {
            try {
                $this->elasticsearch->updateCustomPage($pageData);
            } catch (Exception $e) {
                $this->configuration->getLogger()->error('Failed to update custom page in Elasticsearch', [
                    'error' => $e->getMessage(),
                    'page_id' => $pageData['id'] ?? null,
                ]);
            }
        }

        // Update in OpenSearch if enabled
        if ($this->configuration->get(item: 'search.enableOpenSearch')) {
            try {
                $this->openSearch->updateCustomPage($pageData);
            } catch (Exception $e) {
                $this->configuration->getLogger()->error('Failed to update custom page in OpenSearch', [
                    'error' => $e->getMessage(),
                    'page_id' => $pageData['id'] ?? null,
                ]);
            }
        }
    }

    /**
     * Delete a custom page from Elasticsearch and OpenSearch
     */
    private function deleteCustomPageFromIndex(int $pageId, string $lang): void
    {
        // Delete it from Elasticsearch if enabled
        if ($this->configuration->get(item: 'search.enableElasticsearch')) {
            try {
                $this->elasticsearch->deleteCustomPage($pageId, $lang);
            } catch (Exception $e) {
                $this->configuration->getLogger()->error('Failed to delete custom page from Elasticsearch', [
                    'error' => $e->getMessage(),
                    'page_id' => $pageId,
                ]);
            }
        }

        // Delete from OpenSearch if enabled
        if ($this->configuration->get(item: 'search.enableOpenSearch')) {
            try {
                $this->openSearch->deleteCustomPage($pageId, $lang);
            } catch (Exception $e) {
                $this->configuration->getLogger()->error('Failed to delete custom page from OpenSearch', [
                    'error' => $e->getMessage(),
                    'page_id' => $pageId,
                ]);
            }
        }
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'page/create', name: 'admin.api.page.create', methods: ['POST'])]
    #[IsGranted(PermissionType::PAGE_ADD)]
    public function create(Request $request): JsonResponse
    {
        $data = $this->decodeJsonObject($request);

        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON: ' . json_last_error_msg()], Response::HTTP_BAD_REQUEST);
        }

        $customPage = new CustomPage($this->configuration);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'save-page',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        // Validate required fields
        $requiredFields = ['pageTitle', 'slug', 'authorName', 'authorEmail', 'lang'];
        foreach ($requiredFields as $field) {
            if (!(($data->$field ?? null) === null || $data->$field === '')) {
                continue;
            }

            return $this->json(['error' => "Missing required field: {$field}"], Response::HTTP_BAD_REQUEST);
        }

        $pageTitle = Filter::filterVar($data->pageTitle, FILTER_SANITIZE_SPECIAL_CHARS, '');
        $slug = Filter::filterVar($data->slug, FILTER_SANITIZE_SPECIAL_CHARS, '');
        // The content is HTML from the editor: only the HtmlSanitizer may filter it, since
        // FILTER_SANITIZE_SPECIAL_CHARS strips every tag
        $content = Filter::removeAttributes(
            is_string($data->content ?? null) ? $data->content : '',
            $this->configuration->getAllowedMediaHosts(),
        );
        $authorName = Filter::filterVar($data->authorName, FILTER_SANITIZE_SPECIAL_CHARS, '');
        $authorEmail = Filter::filterEmail($data->authorEmail);
        if (!is_string($authorEmail) || $authorEmail === '') {
            return $this->json(['error' => 'Missing required field: authorEmail'], Response::HTTP_BAD_REQUEST);
        }
        $active = Filter::filterVar($data->active ?? false, FILTER_SANITIZE_SPECIAL_CHARS);
        $language = Filter::filterVar($data->lang, FILTER_SANITIZE_SPECIAL_CHARS, '');
        $seoTitle = Filter::filterVar($data->seoTitle ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $seoDescription = Filter::filterVar($data->seoDescription ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $seoRobots = Filter::filterVar($data->seoRobots ?? 'index,follow', FILTER_SANITIZE_SPECIAL_CHARS, '');

        // Check if this is a translation (pageId provided)
        $rawPageId = $data->pageId ?? null;
        $isTranslation = $rawPageId !== null && (int) $rawPageId > 0;
        $translationPageId = $isTranslation ? Filter::filterVar($rawPageId, FILTER_VALIDATE_INT) : null;

        // A translation takes the type of the page it belongs to
        $fixedType = null;

        // For translations, check if language already exists for this page ID
        if ($isTranslation) {
            if ($translationPageId === null) {
                return $this->json([
                    'error' => Translation::get(key: 'ad_page_insertfail'),
                ], Response::HTTP_BAD_REQUEST);
            }

            $fixedType = $customPage->getById($translationPageId)?->getPageType();
            $existingLanguages = $customPage->getExistingLanguages($translationPageId);
            if (in_array($language, $existingLanguages, strict: true)) {
                return $this->json([
                    'error' => 'Translation for this language already exists',
                ], Response::HTTP_CONFLICT);
            }
        }

        // Check if slug exists
        if ($customPage->slugExists($slug, $language)) {
            return $this->json(['error' => Translation::get(key: 'ad_page_slug_exists')], Response::HTTP_CONFLICT);
        }

        $pageEntity = new CustomPageEntity();
        $pageEntity
            ->setLanguage($language)
            ->setPageTitle($pageTitle)
            ->setSlug($slug)
            ->setContent($content)
            ->setAuthorName($authorName)
            ->setAuthorEmail($authorEmail)
            ->setActive((bool) $active)
            ->setSeoTitle($seoTitle !== '' ? $seoTitle : null)
            ->setSeoDescription($seoDescription !== '' ? $seoDescription : null)
            ->setSeoRobots($seoRobots)
            ->setCreated(new DateTime());

        $invalidField = new NewsFieldsReader()->applyTo($data, $pageEntity, $fixedType);
        if ($invalidField !== null) {
            return $this->json(['error' => $invalidField], Response::HTTP_BAD_REQUEST);
        }

        // Create a translation or new page
        $success = false;
        $pageId = 0;
        if ($isTranslation && $translationPageId !== null) {
            $success = $customPage->createTranslation($pageEntity, $translationPageId);
            $pageId = $success ? $translationPageId : 0;
        }

        if (!$isTranslation) {
            $pageId = $customPage->create($pageEntity);
            $success = $pageId > 0;
        }

        if ($success) {
            $this->adminLog->log($this->currentUser, AdminLogType::PAGE_ADD->value);

            // Index in Elasticsearch/OpenSearch
            $this->indexCustomPage([
                'id' => $pageId,
                'lang' => $language,
                'page_title' => $pageTitle,
                'content' => $pageEntity->getContent(),
                'slug' => $slug,
                'active' => $active ? 'y' : 'n',
            ]);

            return $this->json([
                'success' => Translation::get(key: 'ad_page_updatesuc'),
                'id' => $pageId,
            ], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'ad_page_insertfail')], Response::HTTP_BAD_GATEWAY);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'page/delete', name: 'admin.api.page.delete', methods: ['DELETE'])]
    #[IsGranted(PermissionType::PAGE_DELETE)]
    public function delete(Request $request): JsonResponse
    {
        $data = $this->decodeJsonObject($request);

        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON: ' . json_last_error_msg()], Response::HTTP_BAD_REQUEST);
        }

        $customPage = new CustomPage($this->configuration);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'delete-page',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        // Validate required fields
        if (($data->id ?? null) === null || ($data->lang ?? null) === null) {
            return $this->json(['error' => 'Missing required fields: id, lang'], Response::HTTP_BAD_REQUEST);
        }

        $deleteId = Filter::filterVar($data->id, FILTER_VALIDATE_INT);
        $language = Filter::filterVar($data->lang, FILTER_SANITIZE_SPECIAL_CHARS, '');

        if ($customPage->delete((int) $deleteId, $language)) {
            $this->adminLog->log($this->currentUser, AdminLogType::PAGE_DELETE->value . ':' . (int) $deleteId);

            // Delete from Elasticsearch/OpenSearch
            $this->deleteCustomPageFromIndex((int) $deleteId, $language);

            return $this->json(['success' => Translation::get(key: 'ad_page_delsuc')], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'ad_page_updatefail')], Response::HTTP_BAD_GATEWAY);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'page/update', name: 'admin.api.page.update', methods: ['PUT'])]
    #[IsGranted(PermissionType::PAGE_EDIT)]
    public function update(Request $request): JsonResponse
    {
        $data = $this->decodeJsonObject($request);

        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON: ' . json_last_error_msg()], Response::HTTP_BAD_REQUEST);
        }

        $customPage = new CustomPage($this->configuration);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'update-page',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        // Validate required fields
        $requiredFields = ['id', 'pageTitle', 'slug', 'authorName', 'authorEmail', 'lang'];
        foreach ($requiredFields as $field) {
            if (!(($data->$field ?? null) === null || $data->$field === '')) {
                continue;
            }

            return $this->json(['error' => "Missing required field: {$field}"], Response::HTTP_BAD_REQUEST);
        }

        $pageId = Filter::filterVar($data->id, FILTER_VALIDATE_INT);

        if ($pageId === null) {
            return $this->json(['error' => Translation::get(key: 'ad_page_updatefail')], Response::HTTP_BAD_REQUEST);
        }

        $pageTitle = Filter::filterVar($data->pageTitle, FILTER_SANITIZE_SPECIAL_CHARS, '');
        $slug = Filter::filterVar($data->slug, FILTER_SANITIZE_SPECIAL_CHARS, '');
        // The content is HTML from the editor: only the HtmlSanitizer may filter it, since
        // FILTER_SANITIZE_SPECIAL_CHARS strips every tag
        $content = Filter::removeAttributes(
            is_string($data->content ?? null) ? $data->content : '',
            $this->configuration->getAllowedMediaHosts(),
        );
        $authorName = Filter::filterVar($data->authorName, FILTER_SANITIZE_SPECIAL_CHARS, '');
        $authorEmail = Filter::filterEmail($data->authorEmail);
        if (!is_string($authorEmail) || $authorEmail === '') {
            return $this->json(['error' => 'Missing required field: authorEmail'], Response::HTTP_BAD_REQUEST);
        }
        $active = Filter::filterVar($data->active ?? false, FILTER_SANITIZE_SPECIAL_CHARS);
        $language = Filter::filterVar($data->lang, FILTER_SANITIZE_SPECIAL_CHARS, '');
        $seoTitle = Filter::filterVar($data->seoTitle ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $seoDescription = Filter::filterVar($data->seoDescription ?? null, FILTER_SANITIZE_SPECIAL_CHARS);
        $seoRobots = Filter::filterVar($data->seoRobots ?? 'index,follow', FILTER_SANITIZE_SPECIAL_CHARS, '');

        // Check if slug exists (excluding current page)
        if ($customPage->slugExists($slug, $language, $pageId)) {
            return $this->json(['error' => Translation::get(key: 'ad_page_slug_exists')], Response::HTTP_CONFLICT);
        }

        $storedPage = $customPage->getById($pageId, $language);
        $pageEntity = new CustomPageEntity();
        $pageEntity
            ->setId($pageId)
            ->setLanguage($language)
            ->setPageTitle($pageTitle)
            ->setSlug($slug)
            ->setContent($content)
            ->setAuthorName($authorName)
            ->setAuthorEmail($authorEmail)
            ->setActive((bool) $active)
            ->setSeoTitle($seoTitle !== '' ? $seoTitle : null)
            ->setSeoDescription($seoDescription !== '' ? $seoDescription : null)
            ->setSeoRobots($seoRobots)
            ->setCreated($storedPage?->getCreated() ?? new DateTime())
            ->setUpdated(new DateTime())
            ->setPageType($storedPage?->getPageType() ?? PageType::Page);

        $invalidField = new NewsFieldsReader()->applyTo($data, $pageEntity);
        if ($invalidField !== null) {
            return $this->json(['error' => $invalidField], Response::HTTP_BAD_REQUEST);
        }

        if ($customPage->update($pageEntity)) {
            $this->adminLog->log($this->currentUser, AdminLogType::PAGE_EDIT->value . ':' . $pageId);

            // Update in Elasticsearch/OpenSearch
            $this->updateCustomPageIndex([
                'id' => $pageId,
                'lang' => $language,
                'page_title' => $pageTitle,
                'content' => $pageEntity->getContent(),
                'slug' => $slug,
                'active' => $active ? 'y' : 'n',
            ]);

            return $this->json(['success' => Translation::get(key: 'ad_page_updatesuc')], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'ad_page_updatefail')], Response::HTTP_BAD_GATEWAY);
    }

    /**
     * @throws Exception
     */
    #[Route(path: 'page/activate', name: 'admin.api.page.activate', methods: ['PUT'])]
    #[IsGranted(PermissionType::PAGE_EDIT)]
    public function activate(Request $request): JsonResponse
    {
        $data = $this->decodeJsonObject($request);

        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON: ' . json_last_error_msg()], Response::HTTP_BAD_REQUEST);
        }

        $customPage = new CustomPage($this->configuration);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'activate-page',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        // Validate required fields
        if (($data->id ?? null) === null || ($data->status ?? null) === null) {
            return $this->json(['error' => 'Missing required fields: id, status'], Response::HTTP_BAD_REQUEST);
        }

        $pageId = Filter::filterVar($data->id, FILTER_VALIDATE_INT);
        $status = Filter::filterVar($data->status, FILTER_VALIDATE_BOOLEAN, default: false);

        if ($pageId === null) {
            return $this->json(['error' => Translation::get(key: 'ad_page_updatefail')], Response::HTTP_BAD_REQUEST);
        }

        if ($customPage->activate($pageId, $status)) {
            $this->adminLog->log($this->currentUser, AdminLogType::PAGE_EDIT->value . ':' . $pageId);

            // Get page data for indexing
            $pageEntity = $customPage->getById($pageId);
            if ($pageEntity) {
                // Update in Elasticsearch/OpenSearch with new active status
                $this->updateCustomPageIndex([
                    'id' => $pageId,
                    'lang' => $pageEntity->getLanguage(),
                    'page_title' => $pageEntity->getPageTitle(),
                    'content' => $pageEntity->getContent(),
                    'slug' => $pageEntity->getSlug(),
                    'active' => $status ? 'y' : 'n',
                ]);
            }

            return $this->json(['success' => Translation::get(key: 'ad_page_updatesuc')], Response::HTTP_OK);
        }

        return $this->json(['error' => Translation::get(key: 'ad_page_updatefail')], Response::HTTP_BAD_GATEWAY);
    }

    /**
     * Check if a slug is available
     *
     * @throws Exception
     */
    #[Route(path: 'page/check-slug', name: 'admin.api.page.check-slug', methods: ['POST'])]
    #[IsGranted(PermissionType::PAGE_ADD)]
    public function checkSlug(Request $request): JsonResponse
    {
        $data = $this->decodeJsonObject($request);

        if ($data === null) {
            return $this->json(['error' => 'Invalid JSON: ' . json_last_error_msg()], Response::HTTP_BAD_REQUEST);
        }

        $customPage = new CustomPage($this->configuration);

        if (!Token::getInstance($this->session)->verifyToken(
            page: 'save-page',
            requestToken: (string) ($data->csrfToken ?? ''),
        )) {
            return $this->json(['error' => Translation::get(key: 'msgNoPermission')], Response::HTTP_UNAUTHORIZED);
        }

        // Validate required fields
        if (($data->slug ?? null) === null || ($data->lang ?? null) === null) {
            return $this->json(['error' => 'Missing required fields: slug, lang'], Response::HTTP_BAD_REQUEST);
        }

        $slug = Filter::filterVar($data->slug, FILTER_SANITIZE_SPECIAL_CHARS, '');
        $language = Filter::filterVar($data->lang, FILTER_SANITIZE_SPECIAL_CHARS, '');
        $excludeId = ($data->excludeId ?? null) !== null
            ? Filter::filterVar($data->excludeId, FILTER_VALIDATE_INT)
            : null;

        $exists = $customPage->slugExists($slug, $language, $excludeId);

        return $this->json([
            'available' => !$exists,
            'slug' => $slug,
        ], Response::HTTP_OK);
    }

    /**
     * Get a paginated list of pages
     *
     * @throws Exception
     */
    #[Route(path: 'page/list', name: 'admin.api.page.list', methods: ['GET'])]
    #[IsGranted(PermissionType::PAGE_EDIT)]
    public function list(Request $request): JsonResponse
    {
        $customPage = new CustomPage($this->configuration);

        $limit = Filter::filterVar($request->query->get('limit'), FILTER_VALIDATE_INT, 25);
        $offset = Filter::filterVar($request->query->get('offset'), FILTER_VALIDATE_INT, 0);
        $sortField = Filter::filterVar($request->query->get('sortField'), FILTER_SANITIZE_SPECIAL_CHARS, 'created');
        $sortOrder = Filter::filterVar($request->query->get('sortOrder'), FILTER_SANITIZE_SPECIAL_CHARS, 'DESC');
        $activeOnly = Filter::filterVar($request->query->get('activeOnly'), FILTER_VALIDATE_BOOLEAN, false);
        $type = PageType::tryFrom($request->query->get('type', ''));

        $pages = $customPage->getPagesPaginated(
            activeOnly: $activeOnly,
            limit: $limit,
            offset: $offset,
            sortField: $sortField,
            sortOrder: $sortOrder,
            type: $type,
        );

        $total = $customPage->countPages(activeOnly: $activeOnly, type: $type);

        return $this->json([
            'data' => $pages,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ], Response::HTTP_OK);
    }
}
