<?php

/**
 * A login attempt for an existing account failed.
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

namespace phpMyFAQ\Event\User;

use DateTimeImmutable;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Event\RecordsOccurrence;

final readonly class UserLoginFailed implements DomainEvent
{
    use RecordsOccurrence;

    public const string NAME = 'user.login_failed';

    /**
     * @param bool $secondFactor true when the token step failed, false when the password was wrong
     */
    public function __construct(
        public int $userId,
        public string $login,
        public bool $secondFactor,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable();
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function toArray(): array
    {
        return [
            'userId' => $this->userId,
            'login' => $this->login,
            'secondFactor' => $this->secondFactor,
            'occurredAt' => $this->occurredAt->format(DATE_ATOM),
        ];
    }

    public static function fromArray(array $payload): static
    {
        return new self(
            userId: self::intFrom($payload, 'userId'),
            login: self::stringFrom($payload, 'login'),
            secondFactor: self::boolFrom($payload, 'secondFactor'),
            occurredAt: self::occurredAtFrom($payload),
        );
    }
}
