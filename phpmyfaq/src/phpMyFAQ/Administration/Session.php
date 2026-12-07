<?php

/**
 * The Administration Session class.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-10-29
 */

declare(strict_types=1);

namespace phpMyFAQ\Administration;

use phpMyFAQ\Configuration;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

readonly class Session
{
    private SessionRepository $sessionRepository;

    public function __construct(Configuration $configuration)
    {
        $this->sessionRepository = new SessionRepository($configuration);
    }

    /**
     * Returns the number of currently online (logged-in) users within the last windowSeconds.
     */
    public function getNumberOfOnlineUsers(int $windowSeconds = 600): int
    {
        $count = 0;

        try {
            $minTimestamp = (int) Request::createFromGlobals()->server->get('REQUEST_TIME') - $windowSeconds;
            $count = $this->sessionRepository->countOnlineUsersFromFaqUser($minTimestamp);
        } catch (Throwable) {
            $count = 0;
        }

        return $count;
    }
}
