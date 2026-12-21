<?php

/**
 * The query helpers for the FAQ class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-03-17
 */

declare(strict_types=1);

namespace phpMyFAQ\Faq;

use phpMyFAQ\Category;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Utils;

readonly class QueryHelper
{
    public const string FAQ_SQL_ACTIVE_YES = 'yes';

    public const string FAQ_SQL_ACTIVE_NO = 'no';

    public const string FAQ_QUERY_TYPE_APPROVAL = 'faq_approval';

    public const string FAQ_QUERY_TYPE_EXPORT_PDF = 'faq_export_pdf';

    public const string FAQ_QUERY_TYPE_EXPORT_JSON = 'faq_export_json';

    private Configuration $configuration;

    /**
     * @param int[] $groups
     */
    public function __construct(
        private int $user,
        private array $groups,
    ) {
        $this->configuration = Configuration::getConfigurationInstance();
    }

    /**
     * Returns the SQL condition every public read path has to apply: the FAQ is active and the
     * current time is inside its publication window (date_start / date_end). The condition has
     * no leading "AND", so it can be used anywhere in a WHERE clause.
     *
     * @param string $alias Alias of the faqdata table in the query
     */
    public static function queryPublished(string $alias = 'fd'): string
    {
        $now = date(format: 'YmdHis');

        return sprintf(
            "%s.active = '%s' AND %s.date_start <= '%s' AND %s.date_end >= '%s'",
            $alias,
            self::FAQ_SQL_ACTIVE_YES,
            $alias,
            $now,
            $alias,
            $now,
        );
    }

    /**
     * Returns the SQL condition that restricts FAQs to those the requester may read.
     *
     * With group support, a FAQ is visible when its group restriction matches one of the requester's groups
     * AND its user restriction is either "all users" (-1) or the requester. Both dimensions are stored
     * independently and default to -1, and every requester is a member of group -1, so combining them with
     * OR would let the group clause alone open a FAQ that is restricted to a single user.
     */
    public function queryPermission(bool $hasGroupSupport = false): string
    {
        $groupList = $this->normalizeIdList($this->groups);
        if ($hasGroupSupport) {
            if (-1 === $this->user) {
                return sprintf('AND fdg.group_id IN (%s) AND fdu.user_id = -1', $groupList);
            }

            return sprintf(
                'AND fdg.group_id IN (%s) AND ( fdu.user_id = -1 OR fdu.user_id = %d )',
                $groupList,
                $this->user,
            );
        }

        if (-1 !== $this->user) {
            return sprintf('AND ( fdu.user_id = %d OR fdu.user_id = -1 )', $this->user);
        }

        return 'AND fdu.user_id = -1';
    }

    /**
     * Returns the SQL condition that restricts FAQs to those the requester may read, written as correlated
     * EXISTS subqueries so it can be appended to queries that do not join the permission tables. Other than
     * queryPermission(), it also covers the permissions of the category the FAQ is listed in.
     *
     * The semantics match queryPermission(): the user restriction has to be "all users" (-1) or the requester
     * AND, with group support, the group restriction has to match one of the requester's groups.
     *
     * @param string $faqAlias      Alias of the faqdata table in the query
     * @param string $relationAlias Alias of the faqcategoryrelations table in the query
     */
    public function queryPermissionExists(
        bool $hasGroupSupport = false,
        string $faqAlias = 'fd',
        string $relationAlias = 'fcr',
    ): string {
        $prefix = Database::getTablePrefix();
        $userList = -1 === $this->user ? '-1' : sprintf('-1, %d', $this->user);
        $groupList = $this->normalizeIdList($this->groups);

        $conditions = [
            sprintf(
                'EXISTS (SELECT 1 FROM %sfaqdata_user fdu WHERE fdu.record_id = %s.id AND fdu.user_id IN (%s))',
                $prefix,
                $faqAlias,
                $userList,
            ),
            sprintf(
                'EXISTS (SELECT 1 FROM %sfaqcategory_user fcu WHERE fcu.category_id = %s.category_id'
                . ' AND fcu.user_id IN (%s))',
                $prefix,
                $relationAlias,
                $userList,
            ),
        ];

        if ($hasGroupSupport) {
            $conditions[] = sprintf(
                'EXISTS (SELECT 1 FROM %sfaqdata_group fdg WHERE fdg.record_id = %s.id AND fdg.group_id IN (%s))',
                $prefix,
                $faqAlias,
                $groupList,
            );
            $conditions[] = sprintf(
                'EXISTS (SELECT 1 FROM %sfaqcategory_group fcg WHERE fcg.category_id = %s.category_id'
                . ' AND fcg.group_id IN (%s))',
                $prefix,
                $relationAlias,
                $groupList,
            );
        }

        return 'AND ' . implode(' AND ', $conditions);
    }

    /**
     * Returns the SQL condition that restricts FAQs to those listed in a category the requester may read.
     * The permissions of the category override the permissions of the FAQ itself, so every read path that
     * uses queryPermission() has to apply this condition as well.
     *
     * With a relation alias, the condition is bound to the faqcategoryrelations row of the query: only the
     * rows of readable categories are kept. Without a relation alias, the FAQ is readable when at least one
     * of the categories it is listed in is readable. In both cases, a FAQ that is not listed in any category
     * has no category permissions that could apply and is only subject to queryPermission().
     *
     * The semantics match queryPermissionExists(): the user restriction of the category has to be "all users"
     * (-1) or the requester AND, with group support, its group restriction has to match one of the requester's
     * groups.
     *
     * @param string|null $relationAlias Alias of the faqcategoryrelations table in the query, null if the
     *                                   query does not join it
     * @param string      $faqAlias      Alias of the faqdata table in the query
     */
    public function queryCategoryPermission(
        bool $hasGroupSupport = false,
        ?string $relationAlias = 'fcr',
        string $faqAlias = 'fd',
    ): string {
        $prefix = Database::getTablePrefix();

        if (null !== $relationAlias) {
            return sprintf(
                'AND (%s.category_id IS NULL OR (%s))',
                $relationAlias,
                $this->categoryPermissionConditions($hasGroupSupport, $relationAlias . '.category_id'),
            );
        }

        $relations = sprintf(
            'SELECT 1 FROM %sfaqcategoryrelations pcr WHERE pcr.record_id = %s.id AND pcr.record_lang = %s.lang',
            $prefix,
            $faqAlias,
            $faqAlias,
        );

        return sprintf(
            'AND (NOT EXISTS (%s) OR EXISTS (%s AND %s))',
            $relations,
            $relations,
            $this->categoryPermissionConditions($hasGroupSupport, categoryColumn: 'pcr.category_id'),
        );
    }

    /**
     * Returns the SQL condition that restricts FAQs to those the requester may manage with respect to the
     * categories they are listed in. Other than queryCategoryPermission(), which keeps a FAQ readable as long
     * as one of its categories is readable, a write operation is only allowed if the requester has access to
     * EVERY category the FAQ is listed in. Otherwise, a FAQ shared between a restricted and a public category
     * could be modified or deleted by somebody without access to the restricted category.
     * A FAQ that is not listed in any category is only subject to queryPermission().
     *
     * @param string $faqAlias Alias of the faqdata table in the query
     */
    public function queryCategoryWritePermission(bool $hasGroupSupport = false, string $faqAlias = 'fd'): string
    {
        return sprintf(
            'AND NOT EXISTS (SELECT 1 FROM %sfaqcategoryrelations pcr WHERE pcr.record_id = %s.id'
            . ' AND pcr.record_lang = %s.lang AND NOT (%s))',
            Database::getTablePrefix(),
            $faqAlias,
            $faqAlias,
            $this->categoryPermissionConditions($hasGroupSupport, categoryColumn: 'pcr.category_id'),
        );
    }

    /**
     * Returns the SQL condition that restricts categories to those the requester has access to.
     *
     * @param string $categoryColumn Column holding the category ID, e.g. "fc.id"
     */
    public function queryCategoryAccess(bool $hasGroupSupport, string $categoryColumn): string
    {
        return 'AND ' . $this->categoryPermissionConditions($hasGroupSupport, $categoryColumn);
    }

    private function categoryPermissionConditions(bool $hasGroupSupport, string $categoryColumn): string
    {
        $prefix = Database::getTablePrefix();

        $conditions = [
            sprintf(
                'EXISTS (SELECT 1 FROM %sfaqcategory_user fcu WHERE fcu.category_id = %s AND fcu.user_id IN (%s))',
                $prefix,
                $categoryColumn,
                -1 === $this->user ? '-1' : sprintf('-1, %d', $this->user),
            ),
        ];

        if ($hasGroupSupport) {
            $conditions[] = sprintf(
                'EXISTS (SELECT 1 FROM %sfaqcategory_group fcg WHERE fcg.category_id = %s'
                . ' AND fcg.group_id IN (%s))',
                $prefix,
                $categoryColumn,
                $this->normalizeIdList($this->groups),
            );
        }

        return implode(' AND ', $conditions);
    }

    /**
     * Build the SQL query for retrieving FAQ records according to the constraints provided.
     *
     * The result is limited to the FAQs the requester may read and that are inside their publication
     * window, unless $unrestricted is set. Only pass $unrestricted for requesters who may read every FAQ,
     * e.g. super admins.
     */
    public function getQuery(
        string $queryType,
        int $categoryId,
        bool $bDownwards,
        string $lang,
        string $date,
        int $faqId = 0,
        bool $hasGroupSupport = false,
        bool $unrestricted = false,
    ): string {
        $query = sprintf(
            '
            SELECT
                fd.id AS id,
                fd.solution_id AS solution_id,
                fd.revision_id AS revision_id,
                fd.lang AS lang,
                fcr.category_id AS category_id,
                fd.active AS active,
                fd.sticky AS sticky,
                fd.keywords AS keywords,
                fd.thema AS thema,
                fd.content AS content,
                fd.author AS author,
                fd.email AS email,
                fd.comment AS comment,
                fd.updated AS updated,
                fd.notes AS notes,
                fv.visits AS visits,
                fv.last_visit AS last_visit
            FROM
                %sfaqdata fd,
                %sfaqvisits fv,
                %sfaqcategoryrelations fcr
            WHERE
                fd.id = fcr.record_id
            AND
                fd.lang = fcr.record_lang
            AND ',
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            Database::getTablePrefix(),
        );
        // faqvisits data selection
        if ($faqId !== 0) {
            // Select ONLY the faq with the provided $faqid
            $query .= "fd.id = '" . $faqId . "' AND ";
        }

        $query .= 'fd.id = fv.id
            AND
                fd.lang = fv.lang';

        if ($categoryId > 0) {
            $query .= ' AND';
            $query .= ' (fcr.category_id = ' . $categoryId;
            if ($bDownwards) {
                $query .= $this->getCategoryIdWhereSequence($categoryId);
            }

            $query .= ')';
        }

        if ($date !== '' && $date !== '0' && Utils::isLikeOnPMFDate($date)) {
            $query .= ' AND';
            $query .= " fd.updated LIKE '" . $date . "'";
        }

        if ($lang !== '' && $lang !== '0' && Utils::isLanguage($lang)) {
            $query .= ' AND';
            $query .= " fd.lang = '" . $this->configuration->getDb()->escape($lang) . "'";
        }

        switch ($queryType) {
            case self::FAQ_QUERY_TYPE_APPROVAL:
                $query .= ' AND';
                $query .= " fd.active = '" . self::FAQ_SQL_ACTIVE_NO . "'";
                break;
            case self::FAQ_QUERY_TYPE_EXPORT_PDF:
            case self::FAQ_QUERY_TYPE_EXPORT_JSON:
            default:
                // Scheduled and expired FAQs are not readable yet or anymore, so only requesters who may
                // read every FAQ get them.
                $query .= ' AND ';
                $query .= $unrestricted ? "fd.active = '" . self::FAQ_SQL_ACTIVE_YES . "'" : self::queryPublished();
                break;
        }

        if (!$unrestricted) {
            $query .= ' ' . $this->queryPermissionExists($hasGroupSupport);
        }

        match ($queryType) {
            self::FAQ_QUERY_TYPE_EXPORT_PDF,
            self::FAQ_QUERY_TYPE_EXPORT_JSON,
                => $query .= "\nORDER BY fcr.category_id, fd.id",
            default => $query .= "\nORDER BY fcr.category_id, fd.id",
        };

        return $query;
    }

    /**
     * Build a logic sequence, for a WHERE statement, of those category IDs
     * children of the provided category ID, if any.
     */
    private function getCategoryIdWhereSequence(int $categoryId, ?Category $category = null): string
    {
        $sqlWhereFilter = '';

        if (!isset($category)) {
            $category = new Category($this->configuration);
        }

        $aChildren = array_values($category->getChildren($categoryId));

        foreach ($aChildren as $aChild) {
            $sqlWhereFilter .= ' OR fcr.category_id = ' . $aChild;
            $sqlWhereFilter .= $this->getCategoryIdWhereSequence($aChild, $category);
        }

        return $sqlWhereFilter;
    }

    /**
     * @param array<int|string> $ids
     */
    private function normalizeIdList(array $ids): string
    {
        $normalizedIds = array_map(static fn($id): int => (int) $id, $ids);

        return $normalizedIds === [] ? '-1' : implode(', ', $normalizedIds);
    }
}
