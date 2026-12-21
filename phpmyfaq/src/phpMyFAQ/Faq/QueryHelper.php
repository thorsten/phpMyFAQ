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

use InvalidArgumentException;
use phpMyFAQ\Category;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Utils;

readonly class QueryHelper
{
    public const string FAQ_QUERY_TYPE_APPROVAL = 'faq_approval';

    public const string FAQ_QUERY_TYPE_EXPORT_PDF = 'faq_export_pdf';

    public const string FAQ_QUERY_TYPE_EXPORT_JSON = 'faq_export_json';

    private Configuration $configuration;

    private ReadScope $readScope;

    /**
     * @param int[] $groups
     */
    public function __construct(
        private int $user,
        private array $groups,
        ?ReadScope $readScope = null,
    ) {
        // A known user must bring the scope resolved where the requester became known —
        // silently defaulting them to an unrestricted read gate would disable the FAQS_VIEW
        // enforcement for exactly the accounts it exists for.
        if ($readScope === null && $user > 0) {
            throw new InvalidArgumentException(sprintf(
                'QueryHelper requires a resolved ReadScope for user %d; only an anonymous or'
                . ' unresolved requester may omit it.',
                $user,
            ));
        }

        $this->configuration = Configuration::getConfigurationInstance();
        // No scope handed in means the caller never established a requester, in which case
        // $user is still -1 and queryPermission() already treats them as anonymous — the most
        // restrictive record ACL there is. Resolving a scope here instead would make query
        // building issue its own permission lookups.
        $this->readScope = $readScope ?? ReadScope::unrestricted();
    }

    /**
     * Restricts the result to the FAQs the requester may read at all.
     *
     * Appended next to queryPermission() / queryPermissionExistsAll(), which answer a different
     * question: those check the record's own user and group ACL, this one checks whether the
     * requester holds the FAQ read right and in which categories and languages.
     *
     * @param string      $faqAlias              the alias the query gives the faqdata table
     * @param string|null $categoryRelationAlias the alias of a faqcategoryrelations join in the
     *                                           outer query, when it has one
     */
    public function queryReadScope(string $faqAlias = 'fd', ?string $categoryRelationAlias = null): string
    {
        return $this->readScope->toSqlFragment($faqAlias, $categoryRelationAlias);
    }

    /**
     * Constrains a faqcategoryrelations alias to the scoped categories. For sub-queries that
     * aggregate a category id on their own, where queryReadScope() cannot reach.
     */
    public function queryReadScopeCategoryRelation(string $categoryRelationAlias): string
    {
        return $this->readScope->toCategoryRelationConstraint($categoryRelationAlias);
    }

    /**
     * Restricts the result to the FAQs filed in a category that admits the requester.
     *
     * Appended next to queryPermission() / queryPermissionExistsAll() on every path that reads
     * FAQs for a visitor: the record ACL alone would open a FAQ of a restricted category.
     *
     * @param string $faqAlias the alias the query gives the faqdata table
     */
    public function queryCategoryPermission(string $faqAlias = 'fd'): string
    {
        return new CategoryReadGate($this->user, $this->groups)->toSqlFragment($faqAlias);
    }

    /**
     * Restricts the result to the FAQs whose categories ALL admit the requester, for write paths.
     *
     * @param string $faqAlias the alias the query gives the faqdata table
     */
    public function queryCategoryWritePermission(string $faqAlias = 'fd'): string
    {
        return new CategoryReadGate($this->user, $this->groups)->toWriteSqlFragment($faqAlias);
    }

    /**
     * Restricts the result to the categories that admit the requester.
     *
     * @param string $categoryColumn the column holding the category id, e.g. "fc.id"
     */
    public function queryCategoryAccess(string $categoryColumn): string
    {
        return new CategoryReadGate($this->user, $this->groups)->toCategorySqlFragment($categoryColumn);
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
     * Permission filter as EXISTS subqueries with the same semantics as queryPermission():
     * with group support a FAQ needs BOTH a user grant and a group grant. Unlike
     * queryPermission(), this does not depend on LEFT JOINs against faqdata_user/faqdata_group
     * in the outer query, so it never fans one FAQ out into multiple result rows — a
     * prerequisite for SQL LIMIT and COUNT.
     */
    public function queryPermissionExistsAll(bool $hasGroupSupport = false): string
    {
        $clause = 'AND ' . $this->userGrantExists();

        if ($hasGroupSupport) {
            $clause .= ' AND ' . $this->groupGrantExists();
        }

        return $clause;
    }

    private function userGrantExists(): string
    {
        $userIds = -1 === $this->user ? '-1' : sprintf('-1, %d', $this->user);

        return sprintf(
            'EXISTS (SELECT 1 FROM %sfaqdata_user pfdu WHERE pfdu.record_id = fd.id AND pfdu.user_id IN (%s))',
            Database::getTablePrefix(),
            $userIds,
        );
    }

    private function groupGrantExists(): string
    {
        return sprintf(
            'EXISTS (SELECT 1 FROM %sfaqdata_group pfdg WHERE pfdg.record_id = fd.id AND pfdg.group_id IN (%s))',
            Database::getTablePrefix(),
            $this->normalizeIdList($this->groups),
        );
    }

    /**
     * Build the SQL query for retrieving FAQ records according to the constraints provided.
     */
    public function getQuery(
        string $queryType,
        int $categoryId,
        bool $bDownwards,
        string $lang,
        string $date,
        int $faqId = 0,
    ): string {
        $query = sprintf(
            '
            SELECT
                fd.id AS id,
                fd.solution_id AS solution_id,
                fd.revision_id AS revision_id,
                fd.lang AS lang,
                fcr.category_id AS category_id,
                fd.status AS status,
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
                $query .= " fd.status != '" . FaqStatus::Published->value . "'";
                break;
            case self::FAQ_QUERY_TYPE_EXPORT_PDF:
            case self::FAQ_QUERY_TYPE_EXPORT_JSON:
            default:
                // An export carries what readers may open: a scheduled or expired FAQ stays out.
                $query .= StatusScope::visibleToReaders()->toSqlFragment('fd');
                // The record ACL applies to an export like to every other listing: holding the
                // export right does not waive the user and group restrictions of a FAQ.
                $query .= ' ' . $this->queryPermissionExistsAll($this->hasGroupSupport());
                // Neither does it waive the restrictions of the categories a FAQ is filed in.
                $query .= $this->queryCategoryPermission();
                break;
        }

        $query .= $this->queryReadScope('fd', 'fcr');

        match ($queryType) {
            self::FAQ_QUERY_TYPE_EXPORT_PDF,
            self::FAQ_QUERY_TYPE_EXPORT_JSON,
                => $query .= "\nORDER BY fcr.category_id, fd.id",
            default => $query .= "\nORDER BY fcr.category_id, fd.id",
        };

        return $query;
    }

    private function hasGroupSupport(): bool
    {
        return $this->configuration->get(item: 'security.permLevel') !== 'basic';
    }

    /**
     * Build a logic sequence, for a WHERE statement, of those category IDs
     * children of the provided category ID, if any.
     */
    private function getCategoryIdWhereSequence(int $categoryId, ?Category $category = null): string
    {
        $sqlWhereFilter = '';

        if ($category === null) {
            $category = new Category($this->configuration);
        }

        $aChildren = array_values($category->getChildren($categoryId));

        foreach ($aChildren as $aChild) {
            $childCategoryId = (int) $aChild;
            $sqlWhereFilter .= ' OR fcr.category_id = ' . $childCategoryId;
            $sqlWhereFilter .= $this->getCategoryIdWhereSequence($childCategoryId, $category);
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
