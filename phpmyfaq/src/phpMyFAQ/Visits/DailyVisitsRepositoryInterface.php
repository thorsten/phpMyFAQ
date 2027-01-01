<?php

/**
 * Daily visits repository interface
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

/**
 * Contract for the storage of the number of visits per calendar day.
 */
interface DailyVisitsRepositoryInterface
{
    /**
     * Adds one visit to the given day.
     */
    public function increment(DateTimeImmutable $day): bool;

    /**
     * Returns the total number of visits of all days.
     */
    public function countTotal(): int;

    /**
     * Returns the visits of the days from $firstDay to $lastDay, both included. Days without visits are missing.
     *
     * @return array<string, int> visits keyed by the day as "Y-m-d"
     */
    public function getVisitsBetween(DateTimeImmutable $firstDay, DateTimeImmutable $lastDay): array;

    /**
     * Deletes the visits of all days.
     */
    public function deleteAll(): bool;
}
