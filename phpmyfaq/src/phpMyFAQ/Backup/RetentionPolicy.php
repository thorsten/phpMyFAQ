<?php

/**
 * Decides which backup sets expire.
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
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class RetentionPolicy
{
    public function __construct(
        public ?int $keepLast,
        public ?int $keepDays,
    ) {
        if ($keepLast === null && $keepDays === null) {
            throw new InvalidArgumentException('Give at least one of --keep-last and --keep-days.');
        }

        if (($keepLast ?? 1) < 1 || ($keepDays ?? 1) < 1) {
            throw new InvalidArgumentException('--keep-last and --keep-days must be 1 or greater.');
        }
    }

    /**
     * @param list<BackupId> $ids
     * @return list<BackupId> the sets to delete, oldest first
     */
    public function expired(array $ids, DateTimeImmutable $now): array
    {
        // Ids start with their UTC timestamp, so sorting the strings sorts by age.
        usort($ids, static fn(BackupId $left, BackupId $right): int => $right->value <=> $left->value);

        $limit = $this->keepDays === null ? null : $now->modify(sprintf('-%d days', $this->keepDays));
        // A number of days beyond the range of a date wraps around into the future and would expire every set.
        if ($limit !== null && $limit >= $now) {
            throw new InvalidArgumentException('--keep-days is too large.');
        }

        $expired = [];
        foreach ($ids as $position => $id) {
            $keptByCount = $this->keepLast !== null && $position < $this->keepLast;
            $keptByAge = $limit !== null && $id->createdAt() >= $limit;
            if (!$keptByCount && !$keptByAge) {
                $expired[] = $id;
            }
        }

        return array_reverse($expired);
    }
}
