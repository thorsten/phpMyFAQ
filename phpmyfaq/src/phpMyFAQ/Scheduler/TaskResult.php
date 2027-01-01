<?php

/**
 * Outcome of one scheduled task run.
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

namespace phpMyFAQ\Scheduler;

final readonly class TaskResult
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        public bool $success,
        public array $details = [],
        public bool $skipped = false,
    ) {
    }

    public static function failed(string $error): self
    {
        return new self(false, ['error' => $error]);
    }

    public function status(): string
    {
        if ($this->skipped) {
            return 'skipped';
        }

        return $this->success ? 'ok' : 'failed';
    }
}
