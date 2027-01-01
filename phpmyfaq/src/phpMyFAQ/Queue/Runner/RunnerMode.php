<?php

/**
 * Who drives the queue, as chosen in the configuration.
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

enum RunnerMode: string
{
    case InRequest = 'in-request';
    case WebCron = 'web-cron';
    case Worker = 'worker';

    public static function fromConfiguration(mixed $value): self
    {
        return is_string($value) ? self::tryFrom($value) ?? self::InRequest : self::InRequest;
    }
}
