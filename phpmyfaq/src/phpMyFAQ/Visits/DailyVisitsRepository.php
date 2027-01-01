<?php

/**
 * Daily visits repository class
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
 * @since     2026-12-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Visits;

use DateTimeImmutable;
use phpMyFAQ\Configuration;
use phpMyFAQ\Database;

/**
 * Repository for the faqvisitsdaily table: one row per calendar day with the number of visits.
 * The table holds no data about a single visitor.
 */
final readonly class DailyVisitsRepository implements DailyVisitsRepositoryInterface
{
    private const string DAY_FORMAT = 'Y-m-d';

    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function increment(DateTimeImmutable $day): bool
    {
        $db = $this->configuration->getDb();

        if ($this->incrementExistingDay($day)) {
            return true;
        }

        $inserted = (bool) $db->query(sprintf(
            "INSERT INTO %sfaqvisitsdaily (day, visits) VALUES ('%s', 1)",
            Database::getTablePrefix(),
            $day->format(self::DAY_FORMAT),
        ));

        // Another request created the row of this day in the meantime: count on that row instead
        return $inserted || $this->incrementExistingDay($day);
    }

    public function countTotal(): int
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf('SELECT SUM(visits) AS total FROM %sfaqvisitsdaily', Database::getTablePrefix()));
        if (!$result) {
            return 0;
        }

        $row = $db->fetchObject($result);

        return $row instanceof \stdClass ? (int) ($row->total ?? 0) : 0;
    }

    public function getVisitsBetween(DateTimeImmutable $firstDay, DateTimeImmutable $lastDay): array
    {
        $db = $this->configuration->getDb();
        $result = $db->query(sprintf(
            "SELECT day, visits FROM %sfaqvisitsdaily WHERE day >= '%s' AND day <= '%s' ORDER BY day",
            Database::getTablePrefix(),
            $firstDay->format(self::DAY_FORMAT),
            $lastDay->format(self::DAY_FORMAT),
        ));

        $visits = [];
        if (!$result) {
            return $visits;
        }

        while (true) {
            $row = $db->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $visits[(string) $row->day] = (int) $row->visits;
        }

        return $visits;
    }

    public function deleteAll(): bool
    {
        return (bool) $this->configuration
            ->getDb()
            ->query(sprintf('DELETE FROM %sfaqvisitsdaily', Database::getTablePrefix()));
    }

    private function incrementExistingDay(DateTimeImmutable $day): bool
    {
        $db = $this->configuration->getDb();
        $updated = (bool) $db->query(sprintf(
            "UPDATE %sfaqvisitsdaily SET visits = visits + 1 WHERE day = '%s'",
            Database::getTablePrefix(),
            $day->format(self::DAY_FORMAT),
        ));

        return $updated && $db->affectedRows() > 0;
    }
}
