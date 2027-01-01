<?php

/**
 * Reads the most visited FAQs for the widget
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

use phpMyFAQ\Configuration;
use phpMyFAQ\Database;
use stdClass;

final readonly class WidgetFaqRepository
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * The ids of the most visited FAQs of a language, most visited first. The ids are
     * candidates only: they are not filtered by status or permission, the caller has to pass
     * them through a read that is.
     *
     * @param int $offset Number of ids to skip, for the next batch
     * @return list<int>
     */
    public function fetchMostVisitedFaqIds(string $language, int $limit, int $offset = 0): array
    {
        $db = $this->configuration->getDb();
        $query = sprintf(
            "SELECT id FROM %sfaqvisits WHERE lang = '%s' ORDER BY visits DESC, id ASC",
            Database::getTablePrefix(),
            $db->escape($language),
        );

        $result = $db->query($query, max(0, $offset), max(1, $limit));
        if ($result === false) {
            return [];
        }

        $ids = [];
        while (true) {
            $row = $db->fetchObject($result);
            if (!$row instanceof stdClass) {
                break;
            }

            $ids[] = (int) $row->id;
        }

        return $ids;
    }
}
