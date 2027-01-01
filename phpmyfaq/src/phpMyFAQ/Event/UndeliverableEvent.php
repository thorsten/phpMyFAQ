<?php

/**
 * A queued domain event that cannot be handed to a listener.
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

use RuntimeException;

final class UndeliverableEvent extends RuntimeException
{
    public static function unknownEventClass(string $eventClass): self
    {
        return new self(sprintf(
            'The queued event class "%s" is not a domain event; the job cannot be delivered.',
            $eventClass,
        ));
    }

    public static function unknownListener(string $subscriberClass, string $method): self
    {
        return new self(sprintf(
            'No asynchronous listener "%s::%s" is registered; the plugin that queued the job is probably '
            . 'inactive. Activate it or discard the job.',
            $subscriberClass,
            $method,
        ));
    }
}
