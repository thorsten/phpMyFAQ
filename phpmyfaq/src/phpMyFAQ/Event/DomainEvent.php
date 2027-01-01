<?php

/**
 * The contract of a domain event.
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
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Event;

use DateTimeImmutable;

/**
 * Something that happened in phpMyFAQ and is durable. A domain event is a notification: a listener
 * cannot stop it and cannot change the write it reports.
 */
interface DomainEvent
{
    /**
     * The event name, "<domain>.<past_tense_verb>"; equals the class constant NAME.
     */
    public function name(): string;

    public function occurredAt(): DateTimeImmutable;

    /**
     * The payload as scalars and arrays, with "occurredAt" as an ATOM string. This is the form that
     * goes onto the queue.
     *
     * @return array<string, scalar|array<array-key, mixed>|null>
     */
    public function toArray(): array;

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): static;
}
