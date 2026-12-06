<?php

/**
 * File based run lock built on symfony/lock.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Queue\Runner;

use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Throwable;

final class SymfonyRunLock implements RunLock
{
    private const string RESOURCE = 'phpmyfaq-queue-runner';

    private ?SharedLockInterface $lock = null;

    public function __construct(
        private readonly string $directory,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function acquire(): bool
    {
        try {
            // FlockStore creates the directory and throws when it cannot.
            $lock = new LockFactory(new FlockStore($this->directory))->createLock(self::RESOURCE);
            if (!$lock->acquire(blocking: false)) {
                return false;
            }
        } catch (Throwable $throwable) {
            // Without a lock the run is skipped: running unlocked could process tasks twice.
            $this->logger?->error('The queue run was skipped because the lock store is unusable; make the lock directory writable.', [
                'directory' => $this->directory,
                'message' => $throwable->getMessage(),
            ]);

            return false;
        }

        $this->lock = $lock;

        return true;
    }

    public function release(): void
    {
        $this->lock?->release();
        $this->lock = null;
    }
}
