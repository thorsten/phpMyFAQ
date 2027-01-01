<?php

/**
 * A job reserved from the queue.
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

final readonly class ReservedJob
{
    /**
     * @param array<string, mixed> $headers
     */
    public function __construct(
        public int $id,
        public string $queue,
        public string $body,
        public array $headers,
        public int $attempts,
        public bool $failed = false,
    ) {
    }
}
