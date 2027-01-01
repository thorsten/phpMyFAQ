<?php

/**
 * Builds the queue worker with its settings from the configuration.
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

namespace phpMyFAQ\Queue;

use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\Transport\DatabaseTransport;

final class WorkerFactory
{
    public const int DEFAULT_RESERVATION_SECONDS = 900;

    private const int MIN_RESERVATION_SECONDS = 60;

    /**
     * Reads the reservation timeout when the worker is built, so the container needs neither a
     * language nor a request for it.
     */
    public static function create(DatabaseTransport $databaseTransport, Configuration $configuration): Worker
    {
        return new Worker($databaseTransport, self::reservationTimeout($configuration));
    }

    /**
     * The configured seconds after which a job taken by a crashed run is released again, or the
     * default when the value is missing, not a whole number or below one minute.
     */
    public static function reservationTimeout(Configuration $configuration): int
    {
        $value = $configuration->get('queue.reservationTimeout');
        if (!is_string($value) || !ctype_digit($value)) {
            return self::DEFAULT_RESERVATION_SECONDS;
        }

        $seconds = (int) $value;

        return $seconds < self::MIN_RESERVATION_SECONDS ? self::DEFAULT_RESERVATION_SECONDS : $seconds;
    }
}
