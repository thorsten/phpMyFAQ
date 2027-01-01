<?php

/**
 * Restricts FAQs to those filed in a category the requester may see.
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
 * @since     2026-12-16
 */

declare(strict_types=1);

namespace phpMyFAQ\Faq;

use phpMyFAQ\Database;

/**
 * Answers whether the categories of a FAQ admit a requester, as a reusable SQL fragment.
 *
 * The permissions of a category override those of the FAQs filed in it: a FAQ open to everybody
 * stays hidden while every category it belongs to is restricted to other users or groups. The
 * record's own faqdata_user / faqdata_group grants, rendered by QueryHelper::queryPermission(),
 * answer a different question and are checked next to this gate, never instead of it.
 *
 * A category admits the requester when its group restriction and its user restriction both do.
 * A dimension without any row carries no restriction. A FAQ that is filed in no category at all
 * has no category permission to enforce and is left to its record ACL.
 */
final readonly class CategoryReadGate
{
    /** @var int[] */
    private array $groups;

    /**
     * @param int[] $groups
     */
    public function __construct(
        private int $userId,
        array $groups,
    ) {
        $this->groups = array_map(intval(...), $groups);
    }

    /**
     * @param string $faqAlias the alias the query gives the faqdata table
     */
    public function toSqlFragment(string $faqAlias = 'fd'): string
    {
        return ' AND ' . $this->toCondition($faqAlias);
    }

    /**
     * The bare condition, for a query that has to negate it or combine it on its own.
     *
     * @param string $faqAlias the alias the query gives the faqdata table
     */
    public function toCondition(string $faqAlias = 'fd'): string
    {
        $relation = $this->relationRows($faqAlias);

        return sprintf(
            '( NOT EXISTS (SELECT 1 FROM %1$s) OR EXISTS (SELECT 1 FROM %1$s AND %2$s ) )',
            $relation,
            $this->admits('pcr.category_id'),
        );
    }

    /**
     * Restricts FAQs to those the requester may modify with respect to their categories.
     *
     * Other than toSqlFragment(), which keeps a FAQ readable as long as one of its categories
     * admits the requester, a write needs EVERY category the FAQ is filed in to admit them.
     * Otherwise, a FAQ shared between a restricted and a public category could be modified or
     * deleted by somebody without access to the restricted one. A FAQ filed in no category is
     * left to its record ACL.
     *
     * @param string $faqAlias the alias the query gives the faqdata table
     */
    public function toWriteSqlFragment(string $faqAlias = 'fd'): string
    {
        return sprintf(
            ' AND NOT EXISTS (SELECT 1 FROM %s AND NOT ( %s ))',
            $this->relationRows($faqAlias),
            $this->admits('pcr.category_id'),
        );
    }

    /**
     * Restricts categories to those that admit the requester.
     *
     * @param string $categoryColumn the column holding the category id, e.g. "fc.id"
     */
    public function toCategorySqlFragment(string $categoryColumn): string
    {
        return ' AND ' . $this->admits($categoryColumn);
    }

    private function relationRows(string $faqAlias): string
    {
        return sprintf(
            '%sfaqcategoryrelations pcr WHERE pcr.record_id = %s.id AND pcr.record_lang = %s.lang',
            Database::getTablePrefix(),
            $faqAlias,
            $faqAlias,
        );
    }

    /**
     * A category admits the requester when its group restriction and its user restriction both do.
     */
    private function admits(string $categoryColumn): string
    {
        $prefix = Database::getTablePrefix();
        $groupList = $this->groups === [] ? '-1' : implode(', ', $this->groups);
        $userList = -1 === $this->userId ? '-1' : sprintf('-1, %d', $this->userId);

        $groupRows = sprintf('%sfaqcategory_group pcg WHERE pcg.category_id = %s', $prefix, $categoryColumn);
        $userRows = sprintf('%sfaqcategory_user pcu WHERE pcu.category_id = %s', $prefix, $categoryColumn);

        return sprintf(
            '( NOT EXISTS (SELECT 1 FROM %1$s) OR EXISTS (SELECT 1 FROM %1$s AND pcg.group_id IN (%3$s)) )'
            . ' AND ( NOT EXISTS (SELECT 1 FROM %2$s) OR EXISTS (SELECT 1 FROM %2$s AND pcu.user_id IN (%4$s)) )',
            $groupRows,
            $userRows,
            $groupList,
            $userList,
        );
    }
}
