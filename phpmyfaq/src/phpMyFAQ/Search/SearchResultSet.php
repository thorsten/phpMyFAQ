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
use phpMyFAQ\Faq\CategoryReadGate;
use phpMyFAQ\Faq\Permission;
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

        $reviewedPages = [];
        $deniedByCategory = $this->loadFaqsDeniedByCategory(
            $this->collectFaqIds($this->rawResultSet),
            $currentGroupIds,
        );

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

            if ($this->isDeniedByCategory($deniedByCategory, $result)) {
                continue;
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
     * @param stdClass[] $results
     * @return list<int>
     */
    private function collectFaqIds(array $results): array
    {
        $faqIds = [];

        foreach ($results as $result) {
            $faqId = (int) ($result->id ?? 0);
            if ($faqId > 0 && !self::isCustomPage($result)) {
                $faqIds[$faqId] = true;
            }
        }

        return array_keys($faqIds);
    }

    /**
     * Loads, in one query, the hits whose categories do not admit the requester. The record ACL
     * checked per hit says nothing about the categories a FAQ is filed in, so without this a hit
     * would disclose the question of a FAQ in a restricted category.
     *
     * @param list<int> $faqIds
     * @param int[]     $groupIds
     * @return array<int, list<string>> the denied languages of each denied FAQ
     */
    protected function loadFaqsDeniedByCategory(array $faqIds, array $groupIds): array
    {
        if ($faqIds === []) {
            return [];
        }

        $database = $this->configuration->getDb();
        $query = sprintf(
            'SELECT fd.id AS id, fd.lang AS lang FROM %sfaqdata fd WHERE fd.id IN (%s) AND NOT %s',
            Database::getTablePrefix(),
            implode(', ', array_fill(start_index: 0, count: count($faqIds), value: '?')),
            new CategoryReadGate($this->currentUser->getUserId(), $groupIds)->toCondition(),
        );

        $denied = [];
        foreach ($database->fetchAll($database->queryPrepared($query, $faqIds)) ?? [] as $row) {
            $denied[(int) $row->id][] = (string) $row->lang;
        }

        return $denied;
    }

    /**
     * @param array<int, list<string>> $deniedByCategory
     */
    private function isDeniedByCategory(array $deniedByCategory, stdClass $result): bool
    {
        $deniedLanguages = $deniedByCategory[(int) ($result->id ?? 0)] ?? [];
        if ($deniedLanguages === []) {
            return false;
        }

        // A hit that does not say which translation it is must not be waved through.
        $language = $this->hitLanguage($result);

        return $language === null || in_array($language, $deniedLanguages, strict: true);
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
