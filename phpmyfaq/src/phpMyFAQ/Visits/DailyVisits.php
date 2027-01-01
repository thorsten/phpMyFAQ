<?php

/**
 * Aggregated visits per day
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
use stdClass;

/**
 * The number of visits per calendar day. This is the only visitor statistic phpMyFAQ keeps:
 * a visit is a number added to a day, never a record about the visitor.
 */
final readonly class DailyVisits
{
    public function __construct(
        private DailyVisitsRepositoryInterface $dailyVisitsRepository,
    ) {
    }

    /**
     * Counts one visit on the day of the given Unix time.
     */
    public function countVisit(int $timestamp): bool
    {
        return $this->dailyVisitsRepository->increment($this->dayOf($timestamp));
    }

    /**
     * Returns the number of visits of all days.
     */
    public function getTotal(): int
    {
        return $this->dailyVisitsRepository->countTotal();
    }

    /**
     * Returns the visits of each of the last $days days up to the day of $endDate, days without visits included.
     *
     * @return array<int, stdClass> objects with the day as "date" (Y-m-d) and its visits as "number"
     */
    public function getVisitsForDays(int $endDate, int $days = 30): array
    {
        $days = max(1, min($days, 365));
        // Step by calendar day, not by 86400 seconds: days around a DST change are 23 or 25 hours long
        $lastDay = $this->dayOf($endDate);
        $firstDay = $lastDay->modify(sprintf('-%d days', $days - 1));

        $visits = $this->dailyVisitsRepository->getVisitsBetween($firstDay, $lastDay);

        $visitsPerDay = [];
        for ($day = $firstDay; $day <= $lastDay; $day = $day->modify('+1 day')) {
            $visit = new stdClass();
            $visit->date = $day->format('Y-m-d');
            $visit->number = $visits[$visit->date] ?? 0;
            $visitsPerDay[] = $visit;
        }

        return $visitsPerDay;
    }

    /**
     * Deletes the visits of all days.
     */
    public function clear(): bool
    {
        return $this->dailyVisitsRepository->deleteAll();
    }

    private function dayOf(int $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable()
            ->setTimestamp($timestamp)
            ->setTime(0, 0);
    }
}
