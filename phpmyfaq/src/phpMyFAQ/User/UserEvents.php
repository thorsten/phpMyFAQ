<?php

/**
 * Announces user account writes that succeeded as domain events.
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

namespace phpMyFAQ\User;

use phpMyFAQ\Configuration;
use phpMyFAQ\Event\User\UserDeleted;
use phpMyFAQ\Event\User\UserLoggedIn;
use phpMyFAQ\Event\User\UserLoggedOut;
use phpMyFAQ\Event\User\UserLoginFailed;
use phpMyFAQ\Event\User\UserRegistered;
use phpMyFAQ\Event\User\UserUpdated;

/**
 * Pass whether the write succeeded: nothing is announced for a failed write.
 */
final readonly class UserEvents
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function registered(bool $created, int $userId, string $login): void
    {
        if (!$created) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new UserRegistered($userId, $login));
    }

    public function updated(bool $saved, int $userId): void
    {
        // The anonymous user (-1) and an unloaded object (0) are not accounts.
        if (!$saved || $userId < 1) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new UserUpdated($userId));
    }

    public function deleted(bool $deleted, int $userId, string $login): void
    {
        if (!$deleted) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new UserDeleted($userId, $login));
    }

    public function loggedIn(bool $stored, int $userId, string $login): void
    {
        // The anonymous user (-1) and an unloaded object (0) are not accounts.
        if (!$stored || $userId < 1) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new UserLoggedIn($userId, $login));
    }

    public function loggedOut(bool $ended, int $userId, string $login): void
    {
        if (!$ended || $userId < 1) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new UserLoggedOut($userId, $login));
    }

    public function loginFailed(bool $counted, int $userId, string $login, bool $secondFactor): void
    {
        if (!$counted || $userId < 1) {
            return;
        }

        $this->configuration->getDomainEventDispatcher()->dispatch(new UserLoginFailed($userId, $login, $secondFactor));
    }
}
