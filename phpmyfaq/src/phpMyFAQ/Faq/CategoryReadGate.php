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
 * @copyright 2026 phpMyFAQ Team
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
        $prefix = Database::getTablePrefix();
        $groupList = $this->groups === [] ? '-1' : implode(', ', $this->groups);
        $userList = -1 === $this->userId ? '-1' : sprintf('-1, %d', $this->userId);

        $relation = sprintf(
            '%sfaqcategoryrelations pcr WHERE pcr.record_id = %s.id AND pcr.record_lang = %s.lang',
            $prefix,
            $faqAlias,
            $faqAlias,
        );
        $groupRows = sprintf('%sfaqcategory_group pcg WHERE pcg.category_id = pcr.category_id', $prefix);
        $userRows = sprintf('%sfaqcategory_user pcu WHERE pcu.category_id = pcr.category_id', $prefix);

        return sprintf(
            '( NOT EXISTS (SELECT 1 FROM %1$s)'
            . ' OR EXISTS (SELECT 1 FROM %1$s'
            . ' AND ( NOT EXISTS (SELECT 1 FROM %2$s) OR EXISTS (SELECT 1 FROM %2$s AND pcg.group_id IN (%4$s)) )'
            . ' AND ( NOT EXISTS (SELECT 1 FROM %3$s) OR EXISTS (SELECT 1 FROM %3$s AND pcu.user_id IN (%5$s)) )'
            . ' ) )',
            $relation,
            $groupRows,
            $userRows,
            $groupList,
            $userList,
        );
    }
}
