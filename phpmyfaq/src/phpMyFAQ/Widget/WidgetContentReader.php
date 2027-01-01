<?php

/**
 * What the widget endpoints read.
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
 * @since     2026-12-17
 */

declare(strict_types=1);

namespace phpMyFAQ\Widget;

interface WidgetContentReader
{
    /**
     * @param list<int>    $categoryIds
     * @param list<string> $tags
     * @return list<WidgetFaq>
     */
    public function startList(array $categoryIds, array $tags, string $searchTerm): array;

    /**
     * @param list<int> $categoryIds
     * @return list<WidgetFaq>
     */
    public function search(string $term, array $categoryIds): array;

    public function faq(int $faqId): ?WidgetFaq;
}
