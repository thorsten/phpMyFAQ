<?php

/**
 * The time a domain event occurred.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Event;

use DateTimeImmutable;

/**
 * The using class assigns $this->occurredAt in its constructor.
 */
trait RecordsOccurrence
{
    private readonly DateTimeImmutable $occurredAt;

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function occurredAtFrom(array $payload): DateTimeImmutable
    {
        $occurredAt = is_string($payload['occurredAt'] ?? null)
            ? DateTimeImmutable::createFromFormat(DATE_ATOM, $payload['occurredAt'])
            : false;

        return $occurredAt instanceof DateTimeImmutable ? $occurredAt : new DateTimeImmutable();
    }
}
