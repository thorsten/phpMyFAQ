<?php

/**
 * Implements result sets for phpMyFAQ search classes.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2010-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2010-06-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Search;

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Faq\Permission;
use phpMyFAQ\Faq\QueryHelper;
use phpMyFAQ\Faq\ReadScope;
use phpMyFAQ\User\CurrentUser;
use stdClass;

/**
 * Class SearchResultSet
 *
 * @package phpMyFAQ\Search
 */
class SearchResultSet
{
    /**
     * "Raw" search result set without permission checks and with possible
     * duplicates.
     *
     * @var stdClass[]
     */
    protected array $rawResultSet = [];

    /**
     * "Reviewed" search result set with checked permissions and without
     * duplicates.
     *
     * @var stdClass[]
     */
    protected array $reviewedResultSet = [];

    /**
     * Ordering of result set.
     */
    protected string $ordering;

    /**
     * Number of search results.
     */
    protected int $numberOfResults = 0;

    /**
     * Constructor.
     *
     * @param CurrentUser $currentUser User object
     * @param Configuration $configuration Configuration object
     */
    public function __construct(
        protected CurrentUser $currentUser,
        private readonly Permission $faqPermission,
        protected Configuration $configuration,
    ) {
    }

    /**
     * Check on user and group permissions and on duplicate FAQs.
     *
     * @param stdClass[] $resultSet Array with search results
     */
    public function reviewResultSet(array $resultSet): void
    {
        $this->review($resultSet, readerCategoryGate: true);
    }

    /**
     * The review of the edit suggestions in the administration: the hits come from
     * Search::searchForAdmin(), which already kept the FAQs the edit scope admits, including those
     * without a category or only in categories that readers may not enter. The record ACL, the
     * read scope and the deduplication still apply; the readers' category gate does not.
     *
     * @param stdClass[] $resultSet Array with search results
     */
    public function reviewAdministrationResultSet(array $resultSet): void
    {
        $this->review($resultSet, readerCategoryGate: false);
    }

    /**
     * @param stdClass[] $resultSet
     */
    private function review(array $resultSet, bool $readerCategoryGate): void
    {
        $this->setResultSet($resultSet);

        $duplicateResults = [];
        $currentGroupIds = [-1];

        // Not every caller routes its hits through Faq::getFaqResult() first, so the read scope
        // is applied here too — a hit a user may not open must not leak its question text.
        $readScope = $this->resolveReadScope();

        $storedRowsByFaq = $readScope->isUnrestricted()
            ? []
            : $this->loadStoredRowsForIncompleteHits($this->rawResultSet);

        if (
            'basic' !== $this->configuration->get(item: 'security.permLevel')
            && isset($this->currentUser->perm) // @mago-expect lint:no-isset - typed property may be uninitialized
        ) {
            $permission = $this->currentUser->perm;
            if (method_exists($permission, 'getUserGroups')) {
                $currentGroupIds = $permission->getUserGroups($this->currentUser->getUserId());
            }
        }

        $faqsInReadableCategories = $readerCategoryGate
            ? $this->loadFaqsInReadableCategories($this->rawResultSet, $readScope, $currentGroupIds)
            : [];

        $reviewedPages = [];

        foreach ($this->rawResultSet as $result) {
            $permission = false;

            // A custom page is no FAQ: its ID lives in another table, so it has neither a FAQ
            // record ACL nor a category, and must not be deduplicated against FAQ IDs.
            if (self::isCustomPage($result)) {
                $pageKey = (int) $result->id . '-' . (string) ($result->lang ?? '');
                if (array_key_exists($pageKey, $reviewedPages)) {
                    continue;
                }

                $reviewedPages[$pageKey] = true;

                if (($result->score ?? null) === null) {
                    $result->score = $this->getScore($result);
                }

                $this->reviewedResultSet[] = $result;
                continue;
            }

            if (!$this->isWithinReadScope($readScope, $result, $storedRowsByFaq)) {
                continue;
            }

            // The permissions of the categories override those of their FAQs.
            if ($readerCategoryGate) {
                $readableCategories = $faqsInReadableCategories[(int) $result->id] ?? [];
                if (!$this->isInReadableCategory($result, $readableCategories)) {
                    continue;
                }

                $this->admitCategoryOfHit($result, $readableCategories);
            }

            // check permissions for groups and users: both dimensions have to match, same semantics as
            // Faq\QueryHelper::queryPermission()
            if ('medium' === $this->configuration->get(item: 'security.permLevel')) {
                $groupPermissions = $this->faqPermission->get(Permission::GROUP, (int) $result->id);
                $userPermission = $this->faqPermission->get(Permission::USER, (int) $result->id);
                $permission =
                    array_intersect($groupPermissions, $currentGroupIds) !== []
                    && (
                        in_array(-1, $userPermission, strict: true)
                        || in_array($this->currentUser->getUserId(), $userPermission, strict: true)
                    );
            }

            // check permission for a user
            if ('basic' === $this->configuration->get(item: 'security.permLevel')) {
                $userPermission = $this->faqPermission->get(Permission::USER, (int) $result->id);
                $permission =
                    in_array(-1, $userPermission, strict: true)
                    || in_array($this->currentUser->getUserId(), $userPermission, strict: true);
            }

            // check on duplicates
            $resultId = (int) $result->id;
            if (array_key_exists($resultId, $duplicateResults)) {
                continue;
            }

            $duplicateResults[$resultId] = true;

            if (($result->score ?? null) === null) {
                $result->score = $this->getScore($result);
            }

            if ($permission) {
                $this->reviewedResultSet[] = $result;
            }
        }

        $this->setNumberOfResults($this->reviewedResultSet);
    }

    /**
     * The hits that sit in at least one category the requester may enter, in one query. A FAQ
     * without a restriction of its own must not leak its question through the search while its
     * category is restricted to other users or groups.
     *
     * @param stdClass[] $results
     * @param int[] $currentGroupIds
     * @return array<int, array<string, list<int>>> the readable categories of each FAQ id, by language
     */
    protected function loadFaqsInReadableCategories(array $results, ReadScope $readScope, array $currentGroupIds): array
    {
        $faqIds = [];
        foreach ($results as $result) {
            $faqId = (int) ($result->id ?? 0);
            if ($faqId > 0 && !self::isCustomPage($result)) {
                $faqIds[$faqId] = true;
            }
        }

        if ($faqIds === []) {
            return [];
        }

        $queryHelper = new QueryHelper($this->currentUser->getUserId(), $currentGroupIds, $readScope);

        $database = $this->configuration->getDb();
        $query = sprintf(
            'SELECT DISTINCT fcr.record_id AS id, fcr.record_lang AS lang, fcr.category_id AS category_id'
            . ' FROM %sfaqcategoryrelations fcr WHERE fcr.record_id IN (%s) %s%s ORDER BY fcr.category_id',
            Database::getTablePrefix(),
            implode(', ', array_fill(start_index: 0, count: count($faqIds), value: '?')),
            $queryHelper->queryCategoryPermission('basic' !== $this->configuration->get(item: 'security.permLevel')),
            $queryHelper->queryReadScopeCategoryRelation('fcr'),
        );

        $readable = [];
        foreach ($database->fetchAll($database->queryPrepared($query, array_keys($faqIds))) ?? [] as $row) {
            $readable[(int) $row->id][strtolower((string) $row->lang)][] = (int) $row->category_id;
        }

        return $readable;
    }

    /**
     * Categories are assigned per translation, so a hit is checked in its own language. A hit
     * that does not carry one is kept when any translation is readable.
     *
     * @param array<string, list<int>> $readableLanguages
     */
    private function isInReadableCategory(stdClass $result, array $readableLanguages): bool
    {
        if ($readableLanguages === []) {
            return false;
        }

        $language = $this->hitLanguage($result);

        return $language === null || array_key_exists(strtolower($language), $readableLanguages);
    }

    /**
     * The category of a hit ends up in the URL of the result, and the FAQ page refuses a category
     * the requester may not enter. A hit that names such a category, while its translation is
     * readable through another one, is pointed at the lowest readable category instead.
     *
     * @param array<string, list<int>> $readableLanguages
     */
    private function admitCategoryOfHit(stdClass $result, array $readableLanguages): void
    {
        $language = $this->hitLanguage($result);
        $categoryId = $this->hitCategoryId($result);
        if ($language === null || $categoryId === null) {
            return;
        }

        $readableCategories = $readableLanguages[strtolower($language)] ?? [];
        if ($readableCategories === [] || in_array($categoryId, $readableCategories, strict: true)) {
            return;
        }

        $result->category_id = min($readableCategories);
    }

    /**
     * The single place the requester's read scope is resolved, overridable so tests can review
     * a result set under a chosen scope without a database-backed permission lookup.
     */
    protected function resolveReadScope(): ReadScope
    {
        return ReadScope::forUserId($this->configuration, $this->currentUser->getUserId());
    }

    /**
     * Search hits vary by backend, so a restricted scope must not take a hit at its word: a hit
     * that does not carry a usable language or category is authorized against the stored FAQ
     * data instead of being waved through — an absent field would otherwise become a way to
     * leak the question text of an FAQ the requester may not open.
     *
     * @param array<int, list<stdClass>> $storedRowsByFaq
     */
    private function isWithinReadScope(ReadScope $readScope, stdClass $result, array $storedRowsByFaq): bool
    {
        if ($readScope->isUnrestricted()) {
            return true;
        }

        $language = $this->hitLanguage($result);
        $categoryId = $this->hitCategoryId($result);

        if ($language === null || $categoryId === null) {
            return $this->isStoredFaqWithinReadScope(
                $readScope,
                $storedRowsByFaq[(int) ($result->id ?? 0)] ?? [],
                $language,
                $categoryId,
            );
        }

        return $readScope->allows($categoryId, $language);
    }

    /**
     * Loads the stored language and category rows of every hit that will need the storage
     * fallback, in one query — resolving them per hit would issue one query for each
     * incomplete hit in the raw result set.
     *
     * @param stdClass[] $results
     * @return array<int, list<stdClass>>
     */
    private function loadStoredRowsForIncompleteHits(array $results): array
    {
        $faqIds = [];

        foreach ($results as $result) {
            if (self::isCustomPage($result)) {
                continue;
            }

            if ($this->hitLanguage($result) !== null && $this->hitCategoryId($result) !== null) {
                continue;
            }

            $faqId = (int) ($result->id ?? 0);
            if ($faqId > 0) {
                $faqIds[$faqId] = true;
            }
        }

        if ($faqIds === []) {
            return [];
        }

        $database = $this->configuration->getDb();
        $query = sprintf(
            'SELECT fd.id AS id, fd.lang AS lang, fcr.category_id AS category_id FROM %sfaqdata fd '
            . 'LEFT JOIN %sfaqcategoryrelations fcr ON fcr.record_id = fd.id AND fcr.record_lang = fd.lang '
            . 'WHERE fd.id IN (%s)',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            implode(', ', array_fill(start_index: 0, count: count($faqIds), value: '?')),
        );

        $storedRowsByFaq = [];
        foreach ($database->fetchAll($database->queryPrepared($query, array_keys($faqIds))) ?? [] as $row) {
            $storedRowsByFaq[(int) $row->id][] = $row;
        }

        return $storedRowsByFaq;
    }

    /**
     * Authorizes an incomplete hit from its stored rows: the hit passes when at least one
     * stored language and category combination lies within the scope, constrained to the
     * language and category the hit itself carried — a hit claiming a denied category must
     * not slip through on another membership of the same FAQ. A hit whose record resolved
     * to no matching rows fails closed.
     *
     * @param list<stdClass> $storedRows
     */
    private function isStoredFaqWithinReadScope(
        ReadScope $readScope,
        array $storedRows,
        ?string $language,
        ?int $categoryId,
    ): bool {
        foreach ($storedRows as $row) {
            if ($language !== null && (string) $row->lang !== $language) {
                continue;
            }

            if ($categoryId !== null && (int) $row->category_id !== $categoryId) {
                continue;
            }

            if ($readScope->allows((int) $row->category_id, (string) $row->lang)) {
                return true;
            }
        }

        return false;
    }

    private static function isCustomPage(stdClass $result): bool
    {
        return ($result->content_type ?? null) === 'page';
    }

    private function hitLanguage(stdClass $result): ?string
    {
        return property_exists($result, 'lang') && (string) $result->lang !== '' ? (string) $result->lang : null;
    }

    private function hitCategoryId(stdClass $result): ?int
    {
        return property_exists($result, 'category_id') && (int) $result->category_id > 0
            ? (int) $result->category_id
            : null;
    }

    /**
     * Sets the "raw" search results.
     *
     * @param stdClass[] $resultSet Array with search results
     */
    public function setResultSet(array $resultSet): void
    {
        $this->rawResultSet = $resultSet;
    }

    public function getScore(stdClass $object): float
    {
        $score = 0.0;

        if (property_exists($object, 'relevance_thema') && is_numeric($object->relevance_thema)) {
            $score += (float) $object->relevance_thema;
        }

        if (property_exists($object, 'relevance_content') && is_numeric($object->relevance_content)) {
            $score += (float) $object->relevance_content;
        }

        if (property_exists($object, 'relevance_keywords') && is_numeric($object->relevance_keywords)) {
            $score += (float) $object->relevance_keywords;
        }

        return round(($score / 3) * 100);
    }

    /**
     * Returns the "reviewed" search results.
     *
     * @return stdClass[]
     */
    public function getResultSet(): array
    {
        return $this->reviewedResultSet;
    }

    /**
     * Returns the number search results.
     */
    public function getNumberOfResults(): int
    {
        return $this->numberOfResults;
    }

    /**
     * Sets the number of search results.
     *
     * @param stdClass[] $resultSet
     */
    public function setNumberOfResults(array $resultSet): void
    {
        $this->numberOfResults = count($resultSet);
    }
}
