<?php

/**
 * What a write path needs to report a domain event.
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

/**
 * The side of the event system a write path sees. Dispatching never throws: a failing listener is
 * the dispatcher's concern, not the caller's.
 */
interface DispatchesDomainEvents
{
    public function dispatch(DomainEvent $event): void;
}
