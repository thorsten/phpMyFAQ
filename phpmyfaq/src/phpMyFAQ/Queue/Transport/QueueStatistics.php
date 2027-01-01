<?php

/**
 * Pending and failed job counts of one queue.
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

namespace phpMyFAQ\Queue\Transport;

final readonly class QueueStatistics
{
    /**
     * @param ?string $oldestPending available_at of the job waiting longest, 'Y-m-d H:i:s', or null
     */
    public function __construct(
        public string $queue,
        public int $pending,
        public int $failed,
        public ?string $oldestPending,
    ) {
    }
}
