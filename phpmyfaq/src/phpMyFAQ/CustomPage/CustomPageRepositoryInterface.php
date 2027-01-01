<?php

/**
 * Custom Page repository interface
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

use phpMyFAQ\Entity\CustomPageEntity;
use phpMyFAQ\Enums\PageType;
use stdClass;

/**
 * Contract for CustomPage repositories.
 */
interface CustomPageRepositoryInterface
{
    /**
     * @return iterable<stdClass>
     */
    public function getAll(string $language, bool $activeOnly = false, ?string $now = null): iterable;

    /**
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
    ): iterable;

    /**
     * Get all pages across all languages with pagination
     * @return iterable<stdClass>
     */
    public function getAllLanguagesPaginated(
        bool $activeOnly,
        int $limit,
        int $offset,
        string $sortField,
        string $sortOrder,
        ?string $now = null,
        ?PageType $type = null,
    ): iterable;

    public function countAll(
        string $language,
        bool $activeOnly = false,
        ?string $now = null,
        ?PageType $type = null,
    ): int;

    public function countAllLanguages(bool $activeOnly = false, ?string $now = null, ?PageType $type = null): int;

    /**
     * News that are active and not expired at $now, newest publication first.
     *
     * @return iterable<stdClass>
     */
    public function getVisibleNews(string $language, string $now, int $limit, int $offset): iterable;

    /**
     * Search the visible pages for words in the title or the content; the words arrive escaped for the database
     * and for LIKE (escape character '|'). A null language searches all languages.
     *
     * @param list<string> $words
     * @return list<stdClass>
     */
    public function search(array $words, ?string $language, string $now): array;

    public function countVisibleNews(string $language, string $now): int;

    /**
     * Titles of all news pages of a language, keyed by page ID.
     *
     * @return array<int, string>
     */
    public function getNewsTitles(string $language): array;

    public function getByLegacyNewsId(int $newsId, string $language): ?stdClass;

    /**
     * Changes the type of every language row of the page.
     */
    public function changeType(int $pageId, PageType $type): bool;

    public function getById(int $pageId, string $language): ?stdClass;

    public function getBySlug(string $slug, string $language): ?stdClass;

    /**
     * @return array<string>
     */
    public function getExistingLanguages(int $pageId): array;

    /**
     * Stores the page and sets the generated id on it; returns 0 when the insert failed.
     */
    public function insert(CustomPageEntity $page): int;

    public function insertTranslation(CustomPageEntity $page, int $pageId): bool;

    public function update(CustomPageEntity $page): bool;

    public function delete(int $pageId, string $language): bool;

    /**
     * Delete the comments of a page; for the page whose last language is gone.
     */
    public function deleteComments(int $pageId): bool;

    public function activate(int $pageId, bool $status): bool;

    public function slugExists(string $slug, string $language, ?int $excludeId = null): bool;
}
