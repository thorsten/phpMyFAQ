<?php

/**
 * Security support window of the installed phpMyFAQ release branch.
 *
 * Decides purely from a fixed end date and a given day whether the branch still
 * receives security updates. It never contacts a remote service.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2027-01-01
 */

declare(strict_types=1);

namespace phpMyFAQ\Administration;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

final readonly class SecuritySupport
{
    private const string DATE_FORMAT = 'Y-m-d';

    /**
     * @param string $endDate Last day with security updates as YYYY-MM-DD, or an empty string when no end is known
     * @throws InvalidArgumentException
     */
    public function __construct(
        private string $endDate,
    ) {
        if ($endDate === '') {
            return;
        }

        $parsed = DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $endDate);
        if ($parsed === false || $parsed->format(self::DATE_FORMAT) !== $endDate) {
            throw new InvalidArgumentException(sprintf(
                'Invalid end of security support date "%s": expected an empty string or a date formatted as YYYY-MM-DD.',
                $endDate,
            ));
        }
    }

    /**
     * Returns true once the given day lies after the last day with security updates.
     */
    public function hasEnded(DateTimeInterface $today): bool
    {
        if ($this->endDate === '') {
            return false;
        }

        return $today->format(self::DATE_FORMAT) > $this->endDate;
    }
}
