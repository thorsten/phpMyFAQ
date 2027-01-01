<?php

/**
 * A domain event payload that cannot be turned back into an event.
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

use InvalidArgumentException;

final class InvalidEventPayload extends InvalidArgumentException
{
    public static function missing(string $event, string $key): self
    {
        return new self(sprintf('Event "%s": payload key "%s" is missing.', $event, $key));
    }

    public static function wrongType(string $event, string $key, string $expected): self
    {
        return new self(sprintf('Event "%s": payload key "%s" must be of type %s.', $event, $key, $expected));
    }

    public static function unknownValue(string $event, string $key, string $value): self
    {
        return new self(sprintf('Event "%s": payload key "%s" has the unknown value "%s".', $event, $key, $value));
    }
}
