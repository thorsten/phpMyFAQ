<?php

/**
 * Runs an asynchronous domain event listener in the queue worker.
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

namespace phpMyFAQ\Queue\Handler;

use phpMyFAQ\Event\DomainEventDispatcher;
use phpMyFAQ\Queue\Message\DomainEventMessage;

final readonly class DomainEventHandler
{
    public function __construct(
        private DomainEventDispatcher $domainEventDispatcher,
    ) {
    }

    /**
     * An exception fails the job, so the retry policy of the queue decides what happens next.
     */
    public function __invoke(DomainEventMessage $message): void
    {
        $this->domainEventDispatcher->deliverQueued(
            $message->eventClass,
            $message->payload,
            $message->subscriberClass,
            $message->method,
        );
    }
}
