<?php

/**
 * Lock that keeps web cron and in-request runs from overlapping.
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
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Queue\Runner;

/**
 * Ensures that at most one web cron or in-request run is active at a time.
 */
interface RunLock
{
    /**
     * Never blocks: returns false when another run holds the lock.
     */
    public function acquire(): bool;

    /**
     * Whether the lock store can be used: false when its directory is missing and cannot be
     * created or is not writable, or when the last acquire() failed on the store itself. Tells an
     * unusable store apart from a lock that another run holds.
     */
    public function isUsable(): bool;

    public function release(): void;
}
