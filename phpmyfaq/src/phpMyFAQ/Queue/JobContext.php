<?php

/**
 * Context handed to a job handler for one chunk.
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

namespace phpMyFAQ\Queue;

final readonly class JobContext
{
    /**
     * @param string|null $cursor the cursor the previous chunk returned, null on the first chunk
     * @param float $deadline unix time in seconds at which the handler should return
     */
    public function __construct(
        public ?string $cursor,
        public float $deadline,
    ) {
    }

    public function timeLeft(): float
    {
        return max(0.0, $this->deadline - microtime(true));
    }
}
