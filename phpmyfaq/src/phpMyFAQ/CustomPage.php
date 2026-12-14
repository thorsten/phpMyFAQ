<?php

/**
 * The CustomPage class for phpMyFAQ custom pages.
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
 * @since     2026-01-12
 */

declare(strict_types=1);

namespace phpMyFAQ;

use DateTime;
use phpMyFAQ\CustomPage\CustomPageEvents;
use phpMyFAQ\CustomPage\CustomPageRepository;
use phpMyFAQ\CustomPage\CustomPageRepositoryInterface;
use phpMyFAQ\CustomPage\ExternalLink;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use stdClass;

/**
 * Class CustomPage
 *
 * @package phpMyFAQ
 */
readonly class CustomPage
{
    private CustomPageRepositoryInterface $repository;

    /**
     * Constructor.
     */
    public function __construct(
        private Configuration $configuration,
        ?CustomPageRepositoryInterface $repository = null,
    ) {
        $this->repository = $repository ?? new CustomPageRepository($this->configuration);
    }

    /**
     * Get all custom pages for the current language.
     *
     * @param bool $activeOnly Filter by active status
     * @return array<int, array<string, mixed>>
     */
    public function getAllPages(bool $activeOnly = false): array
    {
        $pages = [];
        $language = $this->configuration->getLanguage()->getLanguage();

        foreach ($this->repository->getAll($language, $activeOnly) as $row) {
            $pages[] = $this->mapRowToArray($row);
        }

        return $pages;
    }

    /**
     * Get paginated custom pages with sorting support.
     *
     * @param bool $activeOnly Filter by active status
     * @param int $limit Number of items per page
     * @param int $offset Starting offset
     * @param string $sortField Field to sort by
     * @param string $sortOrder Sort direction (ASC, DESC)
     * @return array
     */
    public function getPagesPaginated(
        bool $activeOnly = false,
        int $limit = 25,
        int $offset = 0,
        string $sortField = 'created',
        string $sortOrder = 'DESC',
        ?PageType $type = null,
    ): array {
        $pages = [];
        $language = $this->configuration->getLanguage()->getLanguage();

        foreach ($this->repository->getAllPaginated(
            $language,
            $activeOnly,
            $limit,
            $offset,
            $sortField,
            $sortOrder,
            null,
            $type,
        ) as $row) {
            $pages[] = $this->mapRowToArray($row);
        }

        return $pages;
    }

    /**
     * Pages that are active and not expired, for the public API.
     *
     * @return list<CustomPageEntity>
     */
    public function getVisiblePagesPaginated(
        int $limit,
        int $offset,
        string $sortField,
        string $sortOrder,
        ?PageType $type = null,
    ): array {
        $language = $this->configuration->getLanguage()->getLanguage();
        $pages = [];

        foreach ($this->repository->getAllPaginated(
            $language,
            true,
            $limit,
            $offset,
            $sortField,
            $sortOrder,
            null,
            $type,
        ) as $row) {
            $pages[] = $this->mapRowToEntity($row);
        }

        return $pages;
    }

    /**
     * Get paginated custom pages across all languages with sorting support.
     *
     * @param bool $activeOnly Filter by active status
     * @param int $limit Number of items per page
     * @param int $offset Starting offset
     * @param string $sortField Field to sort by
     * @param string $sortOrder Sort direction (ASC, DESC)
     * @return array
     */
    public function getAllLanguagesPaginated(
        bool $activeOnly = false,
        int $limit = 25,
        int $offset = 0,
        string $sortField = 'created',
        string $sortOrder = 'DESC',
        ?PageType $type = null,
    ): array {
        $pages = [];

        foreach ($this->repository->getAllLanguagesPaginated(
            $activeOnly,
            $limit,
            $offset,
            $sortField,
            $sortOrder,
            null,
            $type,
        ) as $row) {
            $pages[] = $this->mapRowToArray($row);
        }

        return $pages;
    }

    /**
     * Count total pages for the current language.
     *
     * @param bool $activeOnly Filter by active status
     * @return int Total count
     */
    public function countPages(bool $activeOnly = false, ?PageType $type = null): int
    {
        $language = $this->configuration->getLanguage()->getLanguage();
        return $this->repository->countAll($language, $activeOnly, null, $type);
    }

    /**
     * Count total pages across all languages.
     *
     * @param bool $activeOnly Filter by active status
     * @return int Total count
     */
    public function countAllLanguages(bool $activeOnly = false, ?PageType $type = null): int
    {
        return $this->repository->countAllLanguages($activeOnly, null, $type);
    }

    /**
     * News that are active and not expired, newest publication first.
     *
     * @return list<CustomPageEntity>
     */
    public function getVisibleNews(int $limit, int $offset = 0, ?string $language = null): array
    {
        $language ??= $this->configuration->getLanguage()->getLanguage();
        $news = [];

        foreach ($this->repository->getVisibleNews($language, date('Y-m-d H:i:s'), $limit, $offset) as $row) {
            $news[] = $this->mapRowToEntity($row);
        }

        return $news;
    }

    public function countVisibleNews(?string $language = null): int
    {
        $language ??= $this->configuration->getLanguage()->getLanguage();
        return $this->repository->countVisibleNews($language, date('Y-m-d H:i:s'));
    }

    /**
     * Titles of the news pages in the current language, keyed by page ID.
     *
     * @return array<int, string>
     */
    public function getTitlesOfNews(): array
    {
        return $this->repository->getNewsTitles($this->configuration->getLanguage()->getLanguage());
    }

    public function getByLegacyNewsId(int $newsId, string $language): ?CustomPageEntity
    {
        $row = $this->repository->getByLegacyNewsId($newsId, $language);
        return $row ? $this->mapRowToEntity($row) : null;
    }

    /**
     * Get a custom page by ID.
     *
     * @param int $pageId Page ID
     * @param string|null $language Language code (optional, uses current if not provided)
     * @return CustomPageEntity|null Page entity or null if not found
     */
    public function getById(int $pageId, ?string $language = null): ?CustomPageEntity
    {
        $language ??= $this->configuration->getLanguage()->getLanguage();
        $row = $this->repository->getById($pageId, $language);
        return $row ? $this->mapRowToEntity($row) : null;
    }

    /**
     * Get a custom page by slug.
     *
     * @param string $slug URL slug
     * @param string|null $language Language code (optional, uses current if not provided)
     * @return CustomPageEntity|null Page entity or null if not found
     */
    public function getBySlug(string $slug, ?string $language = null): ?CustomPageEntity
    {
        $language ??= $this->configuration->getLanguage()->getLanguage();
        $row = $this->repository->getBySlug($slug, $language);
        return $row ? $this->mapRowToEntity($row) : null;
    }

    /**
     * Get all existing languages for a given page ID.
     *
     * @param int $pageId Page ID
     * @return array<string> Array of language codes
     */
    public function getExistingLanguages(int $pageId): array
    {
        return $this->repository->getExistingLanguages($pageId);
    }

    /**
     * Create a new custom page.
     *
     * @param CustomPageEntity $page Custom page entity
     * @return int The new page ID, 0 when the page could not be stored
     */
    public function create(CustomPageEntity $page): int
    {
        $pageId = $this->repository->insert($page);
        new CustomPageEvents($this->configuration)->created($pageId > 0, $pageId, $page);

        return $pageId;
    }

    /**
     * Create a translation for an existing custom page. A translation of a news page starts with the publication
     * date, the expiry date, the external link and the comment setting of the page it translates.
     *
     * @param CustomPageEntity $page Custom page entity
     * @param int $pageId The existing page ID to use
     * @return bool Success status
     */
    public function createTranslation(CustomPageEntity $page, int $pageId): bool
    {
        // The page in the current language, as the translate form shows it; the first stored language otherwise
        $translated = $this->getById($pageId) ?? $this->getById(
            $pageId,
            $this->repository->getExistingLanguages($pageId)[0] ?? '',
        );
        if ($translated?->getPageType() === PageType::News) {
            $page
                ->setPageType(PageType::News)
                ->setPublished($translated->getPublished())
                ->setExpires($translated->getExpires())
                ->setExternalLink($translated->getExternalLink())
                ->setAllowComments($translated->allowsComments());
        }

        $created = $this->repository->insertTranslation($page, $pageId);
        new CustomPageEvents($this->configuration)->created($created, $pageId, $page);

        return $created;
    }

    /**
     * Update an existing custom page.
     *
     * @param CustomPageEntity $page Custom page entity
     * @return bool Success status
     */
    public function update(CustomPageEntity $page): bool
    {
        if (!$page->getUpdated()) {
            $page->setUpdated(new DateTime());
        }

        $stored = $this->repository->getById($page->getId(), $page->getLanguage());
        $updated = $this->repository->update($page);
        if ($updated && $stored !== null && ($stored->page_type ?? 'page') !== $page->getPageType()->value) {
            $updated = $this->repository->changeType($page->getId(), $page->getPageType());
        }

        new CustomPageEvents($this->configuration)->updated($updated, $page);

        return $updated;
    }

    /**
     * Delete a custom page.
     *
     * @param int $pageId Page ID
     * @param string|null $language Language code (optional, uses current if not provided)
     * @return bool Success status
     */
    public function delete(int $pageId, ?string $language = null): bool
    {
        $language ??= $this->configuration->getLanguage()->getLanguage();
        $stored = $this->repository->getById($pageId, $language);
        $type = PageType::tryFrom((string) ($stored->page_type ?? 'page')) ?? PageType::Page;
        $deleted = $this->repository->delete($pageId, $language);
        // A new page can get the ID of a page whose last language is gone, and with it its comments. The page row
        // goes first: a comment left without its page is the safer partial state.
        $lastLanguageDeleted = $deleted && $this->repository->getExistingLanguages($pageId) === [];
        if ($lastLanguageDeleted && !$this->repository->deleteComments($pageId)) {
            $this->configuration->getLogger()->error('The comments of a deleted page could not be deleted; delete its comments of type "page".', [
                'page_id' => $pageId,
            ]);
        }

        new CustomPageEvents($this->configuration)->deleted($deleted, $pageId, $language, $type);

        return $deleted;
    }

    /**
     * Activate or deactivate a custom page.
     *
     * @param int $pageId Page ID
     * @param bool $status Active status
     * @return bool Success status
     */
    public function activate(int $pageId, bool $status): bool
    {
        return $this->repository->activate($pageId, $status);
    }

    /**
     * Check if a slug exists.
     *
     * @param string $slug URL slug
     * @param string|null $language Language code (optional, uses current if not provided)
     * @param int|null $excludeId Optional page ID to exclude from check
     * @return bool True if slug exists
     */
    public function slugExists(string $slug, ?string $language = null, ?int $excludeId = null): bool
    {
        $language ??= $this->configuration->getLanguage()->getLanguage();
        return $this->repository->slugExists($slug, $language, $excludeId);
    }

    /**
     * Generate a unique slug from a base string.
     *
     * @param string $baseSlug Base slug string
     * @param string|null $language Language code (optional, uses current if not provided)
     * @param int|null $excludeId Optional page ID to exclude from check
     * @return string Unique slug
     */
    public function generateUniqueSlug(string $baseSlug, ?string $language = null, ?int $excludeId = null): string
    {
        $language ??= $this->configuration->getLanguage()->getLanguage();
        $slug = $baseSlug;
        $counter = 1;

        while ($this->slugExists($slug, $language, $excludeId)) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * Map database row to array.
     *
     * @param stdClass $row Database row
     * @return array<string, mixed> Mapped data
     */
    private function mapRowToArray(stdClass $row): array
    {
        return [
            'id' => (int) $row->id,
            'lang' => $row->lang,
            'page_title' => $row->page_title,
            'slug' => $row->slug,
            'content' => $row->content,
            'author_name' => $row->author_name,
            'author_email' => $row->author_email,
            'active' => $row->active,
            'created' => $row->created,
            'updated' => $row->updated ?? null,
            'seo_title' => $row->seo_title ?? null,
            'seo_description' => $row->seo_description ?? null,
            'seo_robots' => $row->seo_robots ?? 'index,follow',
            'page_type' => $row->page_type ?? PageType::Page->value,
            'published' => $row->published ?? null,
            'expires' => $row->expires ?? null,
            'link' => $row->link ?? null,
            'link_title' => $row->link_title ?? null,
            'link_target' => $row->link_target ?? null,
            'allow_comments' => (int) ($row->allow_comments ?? 0) === 1,
        ];
    }

    /**
     * Map database row to CustomPageEntity.
     *
     * @param stdClass $row Database row
     * @return CustomPageEntity Page entity
     * @throws \DateMalformedStringException
     */
    private function mapRowToEntity(stdClass $row): CustomPageEntity
    {
        $seoTitle = $row->seo_title ?? null;
        $seoDescription = $row->seo_description ?? null;

        $entity = new CustomPageEntity();
        $entity
            ->setId((int) $row->id)
            ->setLanguage((string) $row->lang)
            ->setPageTitle((string) $row->page_title)
            ->setSlug((string) $row->slug)
            ->setContent((string) $row->content)
            ->setAuthorName((string) $row->author_name)
            ->setAuthorEmail((string) $row->author_email)
            ->setActive($row->active === 'y')
            ->setSeoTitle($seoTitle === null ? null : (string) $seoTitle)
            ->setSeoDescription($seoDescription === null ? null : (string) $seoDescription)
            ->setSeoRobots((string) ($row->seo_robots ?? 'index,follow'))
            ->setCreated(new DateTime((string) $row->created))
            ->setPageType(PageType::tryFrom((string) ($row->page_type ?? 'page')) ?? PageType::Page)
            ->setPublished(($row->published ?? null) === null ? null : new DateTime((string) $row->published))
            ->setExpires(($row->expires ?? null) === null ? null : new DateTime((string) $row->expires))
            ->setExternalLink(ExternalLink::tryFromStrings(
                $this->nullableString($row->link ?? null),
                $this->nullableString($row->link_title ?? null),
                $this->nullableString($row->link_target ?? null),
            ))
            ->setAllowComments((int) ($row->allow_comments ?? 0) === 1);

        if (property_exists($row, 'updated') && $row->updated !== null) {
            $entity->setUpdated(new DateTime((string) $row->updated));
        }

        return $entity;
    }

    private function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
