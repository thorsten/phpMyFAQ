<?php

/**
 * Custom Page repository class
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
 * @since     2026-01-12
 */

declare(strict_types=1);

namespace phpMyFAQ\CustomPage;

use DateTime;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use stdClass;

/**
 * Repository for "faqcustompages" table access.
 */
/* @mago-expect lint:too-many-methods - one repository per table; the news queries and SQL helpers belong with it */
final readonly class CustomPageRepository implements CustomPageRepositoryInterface
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * Fetch all custom pages for a language, optionally filtered by active status.
     *
     * @return iterable<stdClass>
     */
    public function getAll(string $language, bool $activeOnly = false, ?string $now = null): iterable
    {
        $whereActive = $this->activeCondition($activeOnly, $now);
        $query = sprintf(
            "SELECT * FROM %sfaqcustompages WHERE lang = '%s' %s ORDER BY created DESC",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($language),
            $whereActive,
        );

        $result = $this->configuration->getDb()->query($query);
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            yield $row;
        }
    }

    /**
     * Fetch paginated custom pages for a language with sorting support.
     *
     * @param string $language Language code
     * @param bool $activeOnly Filter by active status
     * @param int $limit Number of items per page
     * @param int $offset Starting offset
     * @param string $sortField Field to sort by (id, page_title, slug, created, updated)
     * @param string $sortOrder Sort direction (ASC, DESC)
     * @return iterable<stdClass>
     */
    /* @mago-expect lint:excessive-parameter-list - the filters are trailing optional parameters of an established signature */
    public function getAllPaginated(
        string $language,
        bool $activeOnly,
        int $limit,
        int $offset,
        string $sortField,
        string $sortOrder,
        ?string $now = null,
        ?PageType $type = null,
    ): iterable {
        // Whitelist validation for the sort field
        $allowedSortFields = [
            'id',
            'page_title',
            'slug',
            'author_name',
            'created',
            'updated',
            'active',
            'published',
            'page_type',
        ];
        if (!in_array($sortField, $allowedSortFields, strict: true)) {
            $sortField = 'created';
        }

        // Validate sort order
        $sortOrder = strtoupper($sortOrder);
        if (!in_array($sortOrder, ['ASC', 'DESC'], strict: true)) {
            $sortOrder = 'DESC';
        }

        if ($limit < 1) {
            return;
        }

        // A page without a publication date is displayed with its creation date.
        $orderBy = $sortField === 'published' ? 'COALESCE(published, created)' : $sortField;
        // The id keeps the paging stable when the first key is equal; SQL Server refuses a column listed twice
        $tieBreaker = $sortField === 'id' ? '' : ', id DESC';

        $whereActive = $this->activeCondition($activeOnly, $now) . $this->typeCondition($type);
        $query = sprintf(
            "SELECT * FROM %sfaqcustompages WHERE lang = '%s' %s ORDER BY %s %s%s",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($language),
            $whereActive,
            $orderBy,
            $sortOrder,
            $tieBreaker,
        );

        // The row limit is rendered by the database driver in its own dialect: SQL Server knows no LIMIT.
        $result = $this->configuration->getDb()->query($query, $offset, $limit);
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            yield $row;
        }
    }

    /**
     * Get all custom pages across all languages with pagination.
     *
     * @param bool $activeOnly Filter by active status
     * @param int $limit Number of items per page
     * @param int $offset Starting offset
     * @param string $sortField Field to sort by
     * @param string $sortOrder Sort direction (ASC, DESC)
     * @return iterable<stdClass> Generator of page data
     */
    public function getAllLanguagesPaginated(
        bool $activeOnly,
        int $limit,
        int $offset,
        string $sortField,
        string $sortOrder,
        ?string $now = null,
        ?PageType $type = null,
    ): iterable {
        // Validate sort field
        $allowedSortFields = ['id', 'lang', 'page_title', 'slug', 'created', 'updated', 'published', 'page_type'];
        if (!in_array($sortField, $allowedSortFields, strict: true)) {
            $sortField = 'created';
        }

        // Validate sort order
        $sortOrder = strtoupper($sortOrder);
        if (!in_array($sortOrder, ['ASC', 'DESC'], strict: true)) {
            $sortOrder = 'DESC';
        }

        if ($limit < 1) {
            return;
        }

        $whereActive = $this->allLanguagesCondition($activeOnly, $now, $type);
        $query = sprintf(
            'SELECT * FROM %sfaqcustompages %s ORDER BY %s %s',
            Database::getTablePrefix(),
            $whereActive,
            $sortField,
            $sortOrder,
        );

        // The row limit is rendered by the database driver in its own dialect: SQL Server knows no LIMIT.
        $result = $this->configuration->getDb()->query($query, $offset, $limit);
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            yield $row;
        }
    }

    /**
     * Count total custom pages for a language.
     *
     * @param string $language Language code
     * @param bool $activeOnly Filter by active status
     * @return int Total count
     */
    public function countAll(
        string $language,
        bool $activeOnly = false,
        ?string $now = null,
        ?PageType $type = null,
    ): int {
        $whereActive = $this->activeCondition($activeOnly, $now) . $this->typeCondition($type);
        $query = sprintf(
            "SELECT COUNT(*) as total FROM %sfaqcustompages WHERE lang = '%s' %s",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($language),
            $whereActive,
        );

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);

        return $row instanceof \stdClass ? (int) ($row->total ?? 0) : 0;
    }

    /**
     * Count total custom pages across all languages.
     *
     * @param bool $activeOnly Filter by active status
     * @return int Total count
     */
    public function countAllLanguages(bool $activeOnly = false, ?string $now = null, ?PageType $type = null): int
    {
        $whereActive = $this->allLanguagesCondition($activeOnly, $now, $type);
        $query = sprintf('SELECT COUNT(*) as total FROM %sfaqcustompages %s', Database::getTablePrefix(), $whereActive);

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);

        return $row instanceof \stdClass ? (int) ($row->total ?? 0) : 0;
    }

    /**
     * Fetch the visible news of a language (active, not expired), newest publication first.
     *
     * @return iterable<stdClass>
     */
    public function getVisibleNews(string $language, string $now, int $limit, int $offset): iterable
    {
        if ($limit < 1) {
            return;
        }

        $query = sprintf(
            "SELECT * FROM %sfaqcustompages WHERE lang = '%s' AND page_type = 'news' AND %s
            ORDER BY COALESCE(published, created) DESC, id DESC",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($language),
            $this->visibilityCondition($now),
        );

        // The row limit is rendered by the database driver in its own dialect: SQL Server knows no LIMIT.
        $result = $this->configuration->getDb()->query($query, $offset, $limit);
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            yield $row;
        }
    }

    /**
     * Titles of all news pages of a language, keyed by page ID.
     *
     * @return array<int, string>
     */
    public function getNewsTitles(string $language): array
    {
        $query = sprintf(
            "SELECT id, page_title FROM %sfaqcustompages WHERE lang = '%s' AND page_type = 'news' ORDER BY id",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($language),
        );

        $titles = [];
        $result = $this->configuration->getDb()->query($query);
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $titles[(int) $row->id] = (string) $row->page_title;
        }

        return $titles;
    }

    public function countVisibleNews(string $language, string $now): int
    {
        $query = sprintf(
            "SELECT COUNT(*) as total FROM %sfaqcustompages WHERE lang = '%s' AND page_type = 'news' AND %s",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($language),
            $this->visibilityCondition($now),
        );

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);

        return $row instanceof \stdClass ? (int) ($row->total ?? 0) : 0;
    }

    /**
     * Search the visible pages for words in the title or the content.
     *
     * The words arrive prepared by the caller: escaped for the database and with the LIKE metacharacters escaped
     * by the escape character '|'. A page matches when it contains any of the words.
     *
     * @param list<string> $words
     * @param string|null $language Restrict the search to this language, null searches all languages
     * @return list<stdClass>
     */
    public function search(array $words, ?string $language, string $now): array
    {
        if ($words === []) {
            return [];
        }

        $conditions = array_map(static fn(string $word): string => sprintf(
            "(page_title LIKE '%%%s%%' ESCAPE '|' OR content LIKE '%%%s%%' ESCAPE '|')",
            $word,
            $word,
        ), $words);

        $languageCondition = $language === null
            ? ''
            : sprintf(" AND lang = '%s'", $this->configuration->getDb()->escape($language));

        $query = sprintf(
            'SELECT id, lang, 0 AS solution_id, 0 AS category_id, page_title AS question, content AS answer, slug,
                0.5 AS score
            FROM %sfaqcustompages
            WHERE %s%s AND (%s)',
            Database::getTablePrefix(),
            $this->visibilityCondition($now),
            $languageCondition,
            implode(' OR ', $conditions),
        );

        $result = $this->configuration->getDb()->query($query);
        if (!$result || $this->configuration->getDb()->numRows($result) === 0) {
            return [];
        }

        return $this->configuration->getDb()->fetchAll($result) ?? [];
    }

    public function getByLegacyNewsId(int $newsId, string $language): ?stdClass
    {
        $query = sprintf(
            "SELECT * FROM %sfaqcustompages WHERE legacy_news_id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $newsId,
            $this->configuration->getDb()->escape($language),
        );
        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);
        return $row instanceof \stdClass ? $row : null;
    }

    /**
     * Change the type of every language row of a page.
     */
    public function changeType(int $pageId, PageType $type): bool
    {
        $query = sprintf(
            "UPDATE %sfaqcustompages SET page_type = '%s' WHERE id = %d",
            Database::getTablePrefix(),
            $type->value,
            $pageId,
        );

        return (bool) $this->configuration->getDb()->query($query);
    }

    /**
     * Fetch a custom page by ID and language.
     *
     * @param int $pageId Page ID
     * @param string $language Language code
     * @return stdClass|null Page data or null if not found
     */
    public function getById(int $pageId, string $language): ?stdClass
    {
        $query = sprintf(
            "SELECT * FROM %sfaqcustompages WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $pageId,
            $this->configuration->getDb()->escape($language),
        );
        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);
        return $row === false ? null : $row;
    }

    /**
     * Fetch a custom page by slug and language.
     *
     * @param string $slug URL slug
     * @param string $language Language code
     * @return stdClass|null Page data or null if not found
     */
    public function getBySlug(string $slug, string $language): ?stdClass
    {
        $query = sprintf(
            "SELECT * FROM %sfaqcustompages WHERE slug = '%s' AND lang = '%s'",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($slug),
            $this->configuration->getDb()->escape($language),
        );
        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);
        return $row === false ? null : $row;
    }

    /**
     * Get all existing languages for a given page ID.
     *
     * @param int $pageId Page ID
     * @return array<string> Array of language codes
     */
    public function getExistingLanguages(int $pageId): array
    {
        $query = sprintf(
            'SELECT lang FROM %sfaqcustompages WHERE id = %d ORDER BY lang',
            Database::getTablePrefix(),
            $pageId,
        );
        $result = $this->configuration->getDb()->query($query);
        $languages = [];
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $languages[] = (string) $row->lang;
        }
        return $languages;
    }

    /**
     * Insert a new custom page.
     *
     * @param CustomPageEntity $page Custom page entity
     * @return int The new page ID
     */
    public function insert(CustomPageEntity $page): int
    {
        $id = $this->configuration->getDb()->nextId(Database::getTablePrefix() . 'faqcustompages', column: 'id');
        $query = sprintf(
            "
            INSERT INTO %sfaqcustompages
            (id, lang, page_title, slug, content, author_name, author_email, active, created, updated, seo_title, seo_description, seo_robots, page_type, published, expires, link, link_title, link_target, allow_comments)
            VALUES
            (%d, '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', %s, %s, %s, '%s', %s)",
            Database::getTablePrefix(),
            $id,
            $this->configuration->getDb()->escape($page->getLanguage()),
            $this->configuration->getDb()->escape($page->getPageTitle()),
            $this->configuration->getDb()->escape($page->getSlug()),
            $this->configuration->getDb()->escape($page->getContent()),
            $this->configuration->getDb()->escape($page->getAuthorName()),
            $this->configuration->getDb()->escape($page->getAuthorEmail()),
            $page->isActive() ? 'y' : 'n',
            $page->getCreated()->format(format: 'Y-m-d H:i:s'),
            'NULL',
            ($seoTitle = $page->getSeoTitle()) !== null && $seoTitle !== ''
                ? "'" . $this->configuration->getDb()->escape($seoTitle) . "'"
                : 'NULL',
            ($seoDescription = $page->getSeoDescription()) !== null && $seoDescription !== ''
                ? "'" . $this->configuration->getDb()->escape($seoDescription) . "'"
                : 'NULL',
            $this->configuration->getDb()->escape($page->getSeoRobots()),
            $this->newsFieldValues($page, $page->getPageType()),
        );
        if ($this->configuration->getDb()->query($query) === false) {
            return 0;
        }

        $page->setId($id);

        return $id;
    }

    /**
     * Insert a translation for an existing custom page (using same ID, different language).
     *
     * @param CustomPageEntity $page Custom page entity
     * @param int $pageId The existing page ID to use
     * @return bool Success status
     */
    public function insertTranslation(CustomPageEntity $page, int $pageId): bool
    {
        $query = sprintf(
            "
            INSERT INTO %sfaqcustompages
            (id, lang, page_title, slug, content, author_name, author_email, active, created, updated, seo_title, seo_description, seo_robots, page_type, published, expires, link, link_title, link_target, allow_comments)
            VALUES
            (%d, '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', %s, %s, %s, '%s', %s)",
            Database::getTablePrefix(),
            $pageId,
            $this->configuration->getDb()->escape($page->getLanguage()),
            $this->configuration->getDb()->escape($page->getPageTitle()),
            $this->configuration->getDb()->escape($page->getSlug()),
            $this->configuration->getDb()->escape($page->getContent()),
            $this->configuration->getDb()->escape($page->getAuthorName()),
            $this->configuration->getDb()->escape($page->getAuthorEmail()),
            $page->isActive() ? 'y' : 'n',
            $page->getCreated()->format(format: 'Y-m-d H:i:s'),
            'NULL',
            ($seoTitle = $page->getSeoTitle()) !== null && $seoTitle !== ''
                ? "'" . $this->configuration->getDb()->escape($seoTitle) . "'"
                : 'NULL',
            ($seoDescription = $page->getSeoDescription()) !== null && $seoDescription !== ''
                ? "'" . $this->configuration->getDb()->escape($seoDescription) . "'"
                : 'NULL',
            $this->configuration->getDb()->escape($page->getSeoRobots()),
            $this->newsFieldValues($page, $this->typeOfPage($pageId) ?? $page->getPageType()),
        );

        $result = $this->configuration->getDb()->query($query);
        if ($result) {
            $page->setId($pageId);
        }
        return (bool) $result;
    }

    /**
     * Update an existing custom page.
     *
     * @param CustomPageEntity $page Custom page entity
     * @return bool Success status
     */
    public function update(CustomPageEntity $page): bool
    {
        $query = sprintf(
            "
            UPDATE %sfaqcustompages SET
                page_title = '%s',
                slug = '%s',
                content = '%s',
                author_name = '%s',
                author_email = '%s',
                active = '%s',
                updated = '%s',
                seo_title = %s,
                seo_description = %s,
                seo_robots = '%s',
                published = %s,
                expires = %s,
                link = %s,
                link_title = %s,
                link_target = %s,
                allow_comments = %d
            WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($page->getPageTitle()),
            $this->configuration->getDb()->escape($page->getSlug()),
            $this->configuration->getDb()->escape($page->getContent()),
            $this->configuration->getDb()->escape($page->getAuthorName()),
            $this->configuration->getDb()->escape($page->getAuthorEmail()),
            $page->isActive() ? 'y' : 'n',
            $page->getUpdated()?->format(format: 'Y-m-d H:i:s') ?? date('Y-m-d H:i:s'),
            ($seoTitle = $page->getSeoTitle()) !== null && $seoTitle !== ''
                ? "'" . $this->configuration->getDb()->escape($seoTitle) . "'"
                : 'NULL',
            ($seoDescription = $page->getSeoDescription()) !== null && $seoDescription !== ''
                ? "'" . $this->configuration->getDb()->escape($seoDescription) . "'"
                : 'NULL',
            $this->configuration->getDb()->escape($page->getSeoRobots()),
            $this->nullableDate($page->getPublished()),
            $this->nullableDate($page->getExpires()),
            $this->nullableString($page->getExternalLink()?->url),
            $this->nullableString($page->getExternalLink()?->title),
            $this->nullableString($page->getExternalLink()?->target),
            $page->allowsComments() ? 1 : 0,
            $page->getId(),
            $this->configuration->getDb()->escape($page->getLanguage()),
        );
        return (bool) $this->configuration->getDb()->query($query);
    }

    /**
     * Delete a custom page.
     *
     * @param int $pageId Page ID
     * @param string $language Language code
     * @return bool Success status
     */
    public function delete(int $pageId, string $language): bool
    {
        $query = sprintf(
            "DELETE FROM %sfaqcustompages WHERE id = %d AND lang = '%s'",
            Database::getTablePrefix(),
            $pageId,
            $this->configuration->getDb()->escape($language),
        );
        return (bool) $this->configuration->getDb()->query($query);
    }

    /**
     * Delete the comments of a page. A new page can get the ID of a deleted one, so the comments of a page
     * whose last language is deleted must not stay behind.
     */
    public function deleteComments(int $pageId): bool
    {
        $query = sprintf(
            "DELETE FROM %sfaqcomments WHERE type = 'page' AND id = %d",
            Database::getTablePrefix(),
            $pageId,
        );

        return (bool) $this->configuration->getDb()->query($query);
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
        $query = sprintf(
            "UPDATE %sfaqcustompages SET active = '%s' WHERE id = %d",
            Database::getTablePrefix(),
            $status ? 'y' : 'n',
            $pageId,
        );
        return (bool) $this->configuration->getDb()->query($query);
    }

    /**
     * Check if a slug already exists for a language.
     *
     * @param string $slug URL slug
     * @param string $language Language code
     * @param int|null $excludeId Optional page ID to exclude from check (for updates)
     * @return bool True if slug exists
     */
    public function slugExists(string $slug, string $language, ?int $excludeId = null): bool
    {
        $excludeCondition = $excludeId !== null ? sprintf('AND id != %d', $excludeId) : '';
        $query = sprintf(
            "SELECT COUNT(*) as total FROM %sfaqcustompages WHERE slug = '%s' AND lang = '%s' %s",
            Database::getTablePrefix(),
            $this->configuration->getDb()->escape($slug),
            $this->configuration->getDb()->escape($language),
            $excludeCondition,
        );

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);

        return $row instanceof \stdClass && (int) ($row->total ?? 0) > 0;
    }

    private function activeCondition(bool $activeOnly, ?string $now): string
    {
        return $activeOnly ? 'AND ' . $this->visibilityCondition($now ?? date('Y-m-d H:i:s')) : '';
    }

    private function typeCondition(?PageType $type): string
    {
        return $type === null ? '' : sprintf(" AND page_type = '%s'", $type->value);
    }

    /**
     * The WHERE clause of the queries across all languages.
     */
    private function allLanguagesCondition(bool $activeOnly, ?string $now, ?PageType $type): string
    {
        $conditions = [];
        if ($activeOnly) {
            $conditions[] = $this->visibilityCondition($now ?? date('Y-m-d H:i:s'));
        }

        if ($type !== null) {
            $conditions[] = sprintf("page_type = '%s'", $type->value);
        }

        return $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);
    }

    private function visibilityCondition(string $now): string
    {
        return sprintf(
            "active = 'y' AND (expires IS NULL OR expires > '%s')",
            $this->configuration->getDb()->escape($now),
        );
    }

    /**
     * The type of the existing page with this ID, or null when the ID has no row yet.
     */
    private function typeOfPage(int $pageId): ?PageType
    {
        $query = sprintf('SELECT page_type FROM %sfaqcustompages WHERE id = %d', Database::getTablePrefix(), $pageId);
        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);

        return $row instanceof \stdClass ? PageType::tryFrom((string) $row->page_type) : null;
    }

    private function nullableString(?string $value): string
    {
        return $value === null || $value === '' ? 'NULL' : "'" . $this->configuration->getDb()->escape($value) . "'";
    }

    private function nullableDate(?DateTime $date): string
    {
        return $date === null ? 'NULL' : "'" . $date->format(format: 'Y-m-d H:i:s') . "'";
    }

    /**
     * @return string the SQL values of page_type, published, expires, link, link_title, link_target, allow_comments
     */
    private function newsFieldValues(CustomPageEntity $page, PageType $type): string
    {
        $link = $page->getExternalLink();

        return sprintf(
            "'%s', %s, %s, %s, %s, %s, %d",
            $type->value,
            $this->nullableDate($page->getPublished()),
            $this->nullableDate($page->getExpires()),
            $this->nullableString($link?->url),
            $this->nullableString($link?->title),
            $this->nullableString($link?->target),
            $page->allowsComments() ? 1 : 0,
        );
    }
}
