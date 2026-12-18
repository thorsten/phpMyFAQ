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
use phpMyFAQ\User\CurrentUser;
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
     * The helper for a requester a controller already holds: the user's groups and, for a
     * logged-in user, the FAQ read scope from the permissions that are already loaded.
     */
    public static function forCurrentUser(CurrentUser $currentUser): self
    {
        [$userId, $groups] = CurrentUser::getCurrentUserGroupId($currentUser);

        return new self(
            $userId,
            $groups,
            $userId > 0 ? ReadScope::forUser($currentUser->perm, $userId) : ReadScope::unrestricted(),
        );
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
     * Returns the SQL condition that restricts FAQs to those the requester may read.
     *
     * With group support, a FAQ is visible when its group restriction matches one of the requester's groups
     * AND its user restriction is either "all users" (-1) or the requester. Both dimensions are stored
     * independently and default to -1, and every requester is a member of group -1, so combining them with
     * OR would let the group clause alone open a FAQ that is restricted to a single user.
     *
     * The FAQ also has to sit in a category the requester may enter, see readableCategoryExists().
     * The query has to name the faqdata table "fd".
     */
    public function queryPermission(bool $hasGroupSupport = false): string
    {
        return $this->recordPermission($hasGroupSupport) . ' AND ' . $this->readableCategoryExists($hasGroupSupport);
    }

    /**
     * The user and group lists of the FAQ itself, against the fdu and fdg joins of the query,
     * without its categories. For a write path: whether the right covers the categories is the
     * FAQ voter's question, not the reader's category gate.
     */
    public function queryRecordPermission(bool $hasGroupSupport = false): string
    {
        return $this->recordPermission($hasGroupSupport);
    }

    /**
     * The user and group lists of the FAQ itself, against the fdu and fdg joins of the query.
     */
    private function recordPermission(bool $hasGroupSupport): string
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
     * Like queryPermission(), it also requires a category the requester may enter.
     */
    public function queryPermissionExistsAll(bool $hasGroupSupport = false): string
    {
        return (
            $this->queryRecordPermissionExistsAll($hasGroupSupport)
            . ' AND '
            . $this->readableCategoryExists($hasGroupSupport)
        );
    }

    /**
     * The user and group lists of the FAQ itself, without its categories. Only for a listing that
     * also shows FAQs without a category to their administrators and applies
     * queryCategoryPermissionOrUncategorised() to its category join; every other query uses
     * queryPermissionExistsAll().
     */
    public function queryRecordPermissionExistsAll(bool $hasGroupSupport = false): string
    {
        $clause = 'AND ' . $this->userGrantExists();

        if ($hasGroupSupport) {
            $clause .= ' AND ' . $this->groupGrantExists();
        }

        return $clause;
    }

    /**
     * Keeps the rows of a LEFT JOIN on faqcategoryrelations that name a category the requester
     * may enter, and the row of a FAQ without a category. A FAQ that sits only in categories the
     * requester may not enter loses all its rows.
     *
     * @param string $categoryRelationAlias the alias the query gives the faqcategoryrelations table
     */
    public function queryCategoryPermissionOrUncategorised(
        bool $hasGroupSupport,
        string $categoryRelationAlias = 'fcr',
    ): string {
        return sprintf(
            'AND (%1$s.category_id IS NULL OR %2$s)',
            $categoryRelationAlias,
            $this->categoryGrantExists($categoryRelationAlias . '.category_id', $hasGroupSupport),
        );
    }

    /**
     * Restricts a query that names a category to the categories the requester may enter. The
     * permissions of a category override those of its FAQs: a FAQ without a restriction of its
     * own is not handed out under a category that is restricted to other users or groups, even
     * when another, public category lists it too.
     *
     * @param string $categoryRelationAlias the alias the query gives the faqcategoryrelations table
     */
    public function queryCategoryPermission(bool $hasGroupSupport, string $categoryRelationAlias = 'fcr'): string
    {
        return 'AND ' . $this->categoryGrantExists($categoryRelationAlias . '.category_id', $hasGroupSupport);
    }

    /**
     * The category part of queryPermission() on its own, for a query that renders the record ACL
     * itself or deliberately skips it.
     *
     * @param string $faqAlias the alias the query gives the faqdata table
     */
    public function queryAnyCategoryPermission(bool $hasGroupSupport, string $faqAlias = 'fd'): string
    {
        return 'AND ' . $this->readableCategoryExists($hasGroupSupport, $faqAlias);
    }

    /**
     * A FAQ is readable through at least one category the requester may enter. A FAQ that sits
     * only in categories restricted to other users or groups stays hidden, whatever its own user
     * and group lists say, and so does a FAQ without a category.
     */
    private function readableCategoryExists(bool $hasGroupSupport, string $faqAlias = 'fd'): string
    {
        return sprintf(
            'EXISTS (SELECT 1 FROM %1$sfaqcategoryrelations pfcr WHERE pfcr.record_id = %2$s.id'
            . ' AND pfcr.record_lang = %2$s.lang AND %3$s)',
            Database::getTablePrefix(),
            $faqAlias,
            $this->categoryGrantExists('pfcr.category_id', $hasGroupSupport),
        );
    }

    /**
     * Same semantics as the category listing: the user list of the category has to admit the
     * requester and, with group support, its group list has to match one of the requester's
     * groups.
     */
    private function categoryGrantExists(string $categoryIdColumn, bool $hasGroupSupport): string
    {
        $prefix = Database::getTablePrefix();
        // A category without a user row is open to all users, as in the category listing
        // (CategoryPermissionService).
        $clause = sprintf(
            '(NOT EXISTS (SELECT 1 FROM %1$sfaqcategory_user pfcn WHERE pfcn.category_id = %2$s)'
            . ' OR EXISTS (SELECT 1 FROM %1$sfaqcategory_user pfcu WHERE pfcu.category_id = %2$s'
            . ' AND pfcu.user_id IN (%3$s)))',
            $prefix,
            $categoryIdColumn,
            -1 === $this->user ? '-1' : sprintf('-1, %d', $this->user),
        );

        if (!$hasGroupSupport) {
            return $clause;
        }

        $groupClause = sprintf(
            ' AND EXISTS (SELECT 1 FROM %sfaqcategory_group pfcg WHERE pfcg.category_id = %s'
            . ' AND pfcg.group_id IN (%s))',
            $prefix,
            $categoryIdColumn,
            $this->normalizeIdList($this->groups),
        );

        return $clause . $groupClause;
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
                // Each row names the category it is exported under.
                $query .= ' ' . $this->queryCategoryPermission($this->hasGroupSupport());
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

        $category ??= new Category($this->configuration);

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
