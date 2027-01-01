<?php

/**
 * Lets one caller pass per interval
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

use Closure;
use Psr\Log\LoggerInterface;

/**
 * Lets one caller pass per interval, tracked by the modification time of a file, so that a
 * request that is turned away costs one stat() call and no database query.
 */
class RunThrottle
{
    /** @var Closure(): int */
    private readonly Closure $now;

    /**
     * @param (Closure(): int)|null $now unix time; injected by tests
     */
    public function __construct(
        private readonly string $file,
        private readonly int $intervalSeconds = 60,
        ?Closure $now = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->now = $now ?? time(...);
    }

    public function tryPass(): bool
    {
        $now = ($this->now)();

        clearstatcache(true, $this->file);
        $lastPass = is_file($this->file) ? $this->quietly(fn(): int|false => filemtime($this->file)) : false;
        if ($lastPass !== false && ($now - $lastPass) < $this->intervalSeconds && $lastPass <= $now) {
            return false;
        }

        $directory = dirname($this->file);
        if (
            !is_dir($directory)
            && !$this->quietly(static fn(): bool => mkdir($directory, permissions: 0o700, recursive: true))
        ) {
            // Another request may have created it in the meantime.
            clearstatcache(true, $directory);
            if (!is_dir($directory)) {
                return $this->writeFailed();
            }
        }

        // Two requests may both pass here in the same second; the runner lock sorts them out.
        if (!$this->quietly(fn(): bool => touch($this->file, $now))) {
            return $this->writeFailed();
        }

        return true;
    }

    /**
     * Without the throttle file no in-request run can start, so the failure must not stay silent.
     */
    private function writeFailed(): bool
    {
        $this->logger?->error('The in-request queue run was skipped because the throttle file cannot be written; make the lock directory writable.', [
            'file' => $this->file,
        ]);

        return false;
    }

    /**
     * Runs a filesystem call whose failure is an expected outcome, not a PHP warning.
     *
     * @template T
     * @param Closure(): T $call
     * @return T
     */
    private function quietly(Closure $call): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
