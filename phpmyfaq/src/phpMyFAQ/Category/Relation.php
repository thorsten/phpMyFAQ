<?php

/**
 * Category relations class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2019-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2019-11-22
 */

declare(strict_types=1);

namespace phpMyFAQ\Category;

use phpMyFAQ\Category;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Faq\StatusScope;

/**
 * Class CategoryRelation
 *
 * @package phpMyFAQ\Category
 */
class Relation
{
    /** @var int[] */
    private array $groups;

    /**
     * CategoryRelation constructor.
     */
    public function __construct(
        private readonly Configuration $configuration,
        private readonly Category $category,
    ) {
    }

    /**
     * @param int[] $groups
     */
    public function setGroups(array $groups): Relation
    {
        $this->groups = $groups;
        return $this;
    }

    /**
     * Create a matrix for representing categories and FAQs.
     */
    public function getCategoryFaqsMatrix(): array
    {
        $matrix = [];

        $query = sprintf(
            '
            SELECT
                fcr.category_id AS id_cat,
                fd.id AS id
            FROM
                %sfaqdata fd
            INNER JOIN
                %sfaqcategoryrelations fcr
            ON
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.category_lang
            ORDER BY
                fcr.category_id, fd.id',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
        );
        $result = $this->configuration->getDb()->query($query);

        if ($this->configuration->getDb()->numRows($result) > 0) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $matrix[(int) $row->id_cat][(int) $row->id] = true;
            }
        }

        return $matrix;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getCategoryWithFaqs(): array
    {
        $categoryTree = [];
        $groupList = $this->normalizeIdList($this->category->getGroups());

        $query = sprintf(
            '
            SELECT
                fcr.category_id AS id,
                fc.parent_id AS parent_id,
                fc.name AS category_name,
                fc.description AS description,
                count(DISTINCT fcr.record_id) AS number
            FROM
                %sfaqcategoryrelations fcr
                JOIN %sfaqdata fd ON fcr.record_id = fd.id AND fcr.record_lang = fd.lang
                LEFT JOIN %sfaqdata_group AS fdg ON fd.id = fdg.record_id
                LEFT JOIN %sfaqdata_user AS fdu ON fd.id = fdu.record_id
                LEFT JOIN %sfaqcategory_group AS fcg ON fcr.category_id = fcg.category_id
                LEFT JOIN %sfaqcategory_user AS fcu ON fcr.category_id = fcu.category_id
                LEFT JOIN %sfaqcategories AS fc ON fcr.category_id = fc.id AND fcr.category_lang = fc.lang
            WHERE 1=1 
            ',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
        );

        $userId = $this->category->getUser();
        // The category must be visible to the requester: a granted group AND a user grant that
        // covers them (-1 or no row means "all users"). Same semantics as CategoryPermissionService.
        $categoryUserClause = sprintf('( fcu.user_id IS NULL OR fcu.user_id = -1 OR fcu.user_id = %d )', $userId);

        $isBasicPermissionLevel = $this->configuration->get(item: 'security.permLevel') === 'basic';
        if ($isBasicPermissionLevel) {
            $query .= sprintf('AND ( fdu.user_id = -1 OR fdu.user_id = %d ) AND %s', $userId, $categoryUserClause);
        }

        if (!$isBasicPermissionLevel) {
            // Both dimensions have to match, same semantics as Faq\QueryHelper::queryPermission().
            $faqClause = -1 === $userId
                ? sprintf('AND fdg.group_id IN (%s) AND fdu.user_id = -1', $groupList)
                : sprintf('AND fdg.group_id IN (%s) AND ( fdu.user_id = -1 OR fdu.user_id = %d )', $groupList, $userId);
            $query .= sprintf('%s AND fcg.group_id IN (%s) AND %s', $faqClause, $groupList, $categoryUserClause);
        }

        if ($this->configuration->getLanguage()->getLanguage() !== '') {
            $query .= sprintf(
                " AND fd.lang = '%s'",
                $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage()),
            );
        }

        $query .=
            StatusScope::visibleToReaders()->toSqlFragment('fd')
            . ' GROUP BY fcr.category_id, fc.parent_id, fc.name, fc.description';

        $result = $this->configuration->getDb()->query($query);
        if ($this->configuration->getDb()->numRows($result) > 0) {
            while (true) {
                $category = $this->configuration->getDb()->fetchObject($result);
                if (!$category instanceof \stdClass) {
                    break;
                }

                $categoryTree[(int) $category->id] = [
                    'category_id' => (int) $category->id,
                    'parent_id' => (int) $category->parent_id,
                    'name' => (string) $category->category_name,
                    'description' => (string) $category->description,
                    'faqs' => (int) $category->number,
                ];
            }
        }

        return $categoryTree;
    }

    /**
     * Returns the number of records in each category.
     * @return int[]
     */
    public function getNumberOfFaqsPerCategory(bool $categoryRestriction = false, bool $onlyActive = false): array
    {
        $numRecordsByCat = [];
        $language = $this->configuration->getDb()->escape($this->configuration->getLanguage()->getLanguage());
        $query = '';
        if ($categoryRestriction) {
            $query = sprintf(
                '
                SELECT
                    fcr.category_id AS category_id,
                    fc.parent_id as parent_id,
                    COUNT(fcr.record_id) AS number
                FROM
                    %sfaqcategoryrelations fcr
                LEFT JOIN
                    %sfaqdata fd on fcr.record_id = fd.id
                LEFT JOIN
                    %sfaqdata_group fdg on fdg.record_id = fcr.record_id
                LEFT JOIN 
                    %sfaqcategories fc ON fc.id = fcr.category_id AND fcr.category_lang = fc.lang
                WHERE
                    fdg.group_id = %s
                AND
                    fcr.record_lang = fd.lang
                %s',
                Database::getTablePrefix(),
                Database::getTablePrefix(),
                Database::getTablePrefix(),
                Database::getTablePrefix(),
                (int) ($this->groups[0] ?? -1),
                $onlyActive ? StatusScope::visibleToReaders()->toSqlFragment('fd') : '',
            );
        }

        if (!$categoryRestriction) {
            $query = sprintf(
                '
                SELECT
                    fcr.category_id AS category_id,
                    fc.parent_id as parent_id,
                    COUNT(fcr.record_id) AS number
                FROM
                    %sfaqcategoryrelations fcr
                LEFT JOIN
                    %sfaqdata fd on fcr.record_id = fd.id
                LEFT JOIN 
                    %sfaqcategories fc ON fc.id = fcr.category_id
                WHERE
                    fcr.record_id = fd.id
                AND
                    fcr.record_lang = fd.lang
                %s',
                Database::getTablePrefix(),
                Database::getTablePrefix(),
                Database::getTablePrefix(),
                $onlyActive ? StatusScope::visibleToReaders()->toSqlFragment('fd') : '',
            );
        }

        if ($this->configuration->getLanguage()->getLanguage() !== '') {
            $query .= sprintf(" AND fd.lang = '%s' AND fc.lang = '%s'", $language, $language);
        }

        $query .= ' GROUP BY fcr.category_id, fc.parent_id';

        $result = $this->configuration->getDb()->query($query);
        if ($this->configuration->getDb()->numRows($result) > 0) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $numRecordsByCat[(int) $row->category_id] = (int) $row->number;
            }
        }

        return $numRecordsByCat;
    }

    /**
     * Calculates the aggregated numbers of FAQs
     *
     * @param array<int, array<string, mixed>> $categories
     * @return array<int, int>
     */
    public function getAggregatedFaqNumbers(array $categories): array
    {
        /** @var array<int, int> $aggregatedFaqs */
        $aggregatedFaqs = [];
        /** @var array<int, list<int>> $childrenMap */
        $childrenMap = [];

        // Build children map and initialize aggregated counts
        foreach ($categories as $category) {
            $categoryId = (int) ($category['category_id'] ?? 0);
            $parentId = (int) ($category['parent_id'] ?? 0);

            $aggregatedFaqs[$categoryId] = (int) ($category['faqs'] ?? 0);

            if ($parentId !== 0) {
                if (!array_key_exists($parentId, $childrenMap)) {
                    $childrenMap[$parentId] = [];
                }

                $childrenMap[$parentId][] = $categoryId;
            }
        }

        // Recursively aggregate FAQs from children to parents
        /** @var array<int, true> $processedCategories */
        $processedCategories = [];

        foreach ($categories as $category) {
            $categoryId = (int) ($category['category_id'] ?? 0);

            if (!array_key_exists($categoryId, $processedCategories)) {
                $this->aggregateRecursively($categoryId, $childrenMap, $aggregatedFaqs, $processedCategories);
            }
        }

        return $aggregatedFaqs;
    }

    /**
     * Helper method for recursive aggregation
     *
     * @param array<int, list<int>> $childrenMap
     * @param array<int, int> $aggregatedFaqs
     * @param array<int, true> $processedCategories
     */
    private function aggregateRecursively(
        int $categoryId,
        array $childrenMap,
        array &$aggregatedFaqs,
        array &$processedCategories,
    ): int {
        if (array_key_exists($categoryId, $processedCategories)) {
            return $aggregatedFaqs[$categoryId];
        }

        $total = $aggregatedFaqs[$categoryId] ?? 0;

        if (array_key_exists($categoryId, $childrenMap)) {
            foreach ($childrenMap[$categoryId] as $childId) {
                $total += $this->aggregateRecursively($childId, $childrenMap, $aggregatedFaqs, $processedCategories);
            }
        }

        $aggregatedFaqs[$categoryId] = $total;
        $processedCategories[$categoryId] = true;

        return $total;
    }

    /**
     * Returns the category ids of many records at once, keyed by record id — listing pages
     * would otherwise issue one getCategories() query per FAQ.
     *
     * @param int[] $faqIds
     * @return array<int, list<int>>
     */
    public function getCategoryIdsForRecords(array $faqIds, string $faqLang): array
    {
        $faqIds = array_values(array_unique(array_filter($faqIds, static fn(int $faqId): bool => $faqId > 0)));

        if ($faqIds === []) {
            return [];
        }

        $query = sprintf(
            'SELECT record_id, category_id FROM %sfaqcategoryrelations WHERE record_id IN (%s)'
            . ' AND record_lang = ?',
            Database::getTablePrefix(),
            implode(', ', array_fill(start_index: 0, count: count($faqIds), value: '?')),
        );

        $categoryIdsByFaq = [];
        $result = $this->configuration->getDb()->queryPrepared($query, [...$faqIds, $faqLang]);

        if ($result) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $categoryIdsByFaq[(int) $row->record_id][] = (int) $row->category_id;
            }
        }

        return $categoryIdsByFaq;
    }

    /**
     * Returns the ids of every category any translation of the FAQ is linked to.
     *
     * Permissions, tags and other record-id-keyed data are shared by all translations of
     * an FAQ, so an authorization decision about such data has to look at all of them.
     *
     * @return list<int>
     */
    public function getCategoryIdsForAllLanguages(int $faqId): array
    {
        $query = sprintf(
            'SELECT DISTINCT category_id FROM %sfaqcategoryrelations WHERE record_id = %d',
            Database::getTablePrefix(),
            $faqId,
        );

        $categoryIds = [];
        $result = $this->configuration->getDb()->query($query);
        if ($result) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $categoryIds[] = (int) $row->category_id;
            }
        }

        return array_values(array_unique($categoryIds));
    }

    /**
     * Returns the categories from a FAQ id and language.
     *
     * @param int    $faqId FAQ id
     * @param string $faqLang FAQ language
     * @return array<int, array{category_id: int, category_lang: string}>
     */
    public function getCategories(int $faqId, string $faqLang): array
    {
        $categories = [];
        $faqLang = $this->configuration->getDb()->escape($faqLang);

        $query = sprintf("
            SELECT
                category_id, category_lang
            FROM
                %sfaqcategoryrelations
            WHERE
                record_id = %d
            AND
                record_lang = '%s'", Database::getTablePrefix(), $faqId, $faqLang);

        $result = $this->configuration->getDb()->query($query);
        if ($result) {
            while (true) {
                $row = $this->configuration->getDb()->fetchObject($result);
                if (!$row instanceof \stdClass) {
                    break;
                }

                $categories[(int) $row->category_id] = [
                    'category_id' => (int) $row->category_id,
                    'category_lang' => (string) $row->category_lang,
                ];
            }
        }

        return $categories;
    }

    /**
     * Adds new category relations to a FAQ
     *
     * @param array  $categories Array of categories
     * @param int    $faqId FAQ id
     * @param string $language Language
     */
    public function add(array $categories, int $faqId, string $language): bool
    {
        $databaseDriver = $this->configuration->getDb();
        $escapedLang = $databaseDriver->escape($language);
        $prefix = Database::getTablePrefix();

        foreach ($categories as $category) {
            // Skip insert if the relation already exists to avoid UNIQUE constraint violation (SQLite warning)
            $existsQuery = sprintf(
                "SELECT 1 FROM %sfaqcategoryrelations WHERE category_id = %d AND category_lang = '%s' AND record_id = %d AND record_lang = '%s'",
                $prefix,
                (int) $category,
                $escapedLang,
                $faqId,
                $escapedLang,
            );
            $existsResult = $databaseDriver->query($existsQuery);
            if ($databaseDriver->numRows($existsResult) > 0) {
                continue; // already present
            }

            $databaseDriver->query(sprintf(
                "INSERT INTO %sfaqcategoryrelations VALUES (%d, '%s', %d, '%s')",
                $prefix,
                (int) $category,
                $escapedLang,
                $faqId,
                $escapedLang,
            ));
        }

        return true;
    }

    /**
     * Deletes a category relation for a given category
     *
     * @param int    $categoryId Category id
     * @param string $categoryLang Category language
     * @param bool   $deleteForAllLanguages Delete all languages?
     */
    public function delete(int $categoryId, string $categoryLang, bool $deleteForAllLanguages = false): bool
    {
        $query = sprintf(
            'DELETE FROM %sfaqcategoryrelations WHERE category_id = %d',
            Database::getTablePrefix(),
            $categoryId,
        );

        if (!$deleteForAllLanguages) {
            $query .= sprintf(" AND category_lang = '%s'", $this->configuration->getDb()->escape($categoryLang));
        }

        $result = $this->configuration->getDb()->query($query);

        return $result !== false && $result !== null;
    }

    /**
     * @param array<array-key, mixed> $ids
     */
    private function normalizeIdList(array $ids): string
    {
        $normalizedIds = array_map(static fn(mixed $id): int => (int) $id, $ids);

        return $normalizedIds === [] ? '-1' : implode(', ', $normalizedIds);
    }

    /**
     * Deletes category relations to a record.
     *
     * @param int    $faqId   Record id
     * @param string $faqLanguage Language
     */
    public function deleteByFAQ(int $faqId, string $faqLanguage): bool
    {
        $query = sprintf(
            "DELETE FROM %sfaqcategoryrelations WHERE record_id = %d AND record_lang = '%s'",
            Database::getTablePrefix(),
            $faqId,
            $this->configuration->getDb()->escape($faqLanguage),
        );

        $result = $this->configuration->getDb()->query($query);

        return $result !== false && $result !== null;
    }
}
