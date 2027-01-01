<?php

/**
 * Puts domain events for asynchronous listeners on the job queue.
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

namespace phpMyFAQ\Event;

use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\Message\DomainEventMessage;

final readonly class QueuedEvents implements AsynchronousEventQueue
{
    private const string QUEUE = 'default';

    public function __construct(
        private DatabaseMessageBus $messageBus,
    ) {
    }

    public function enqueue(DomainEvent $event, string $subscriberClass, string $method): void
    {
        $this->messageBus->dispatch(
            new DomainEventMessage($event::class, $event->toArray(), $subscriberClass, $method),
            self::QUEUE,
        );
    }
}
