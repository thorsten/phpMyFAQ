<?php

/**
 * Outcome of one queue runner pass.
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

final readonly class RunResult
{
    private function __construct(
        public string $status,
        public int $jobs = 0,
        public int $tasks = 0,
    ) {
    }

    public static function completed(int $jobs, int $tasks): self
    {
        return new self('ok', $jobs, $tasks);
    }

    public static function locked(): self
    {
        return new self('locked');
    }

    /**
     * The lock store cannot be used (for example its directory is not writable), so no run is possible.
     */
    public static function unavailable(): self
    {
        return new self('unavailable');
    }

    public function isUnavailable(): bool
    {
        return $this->status === 'unavailable';
    }
}
