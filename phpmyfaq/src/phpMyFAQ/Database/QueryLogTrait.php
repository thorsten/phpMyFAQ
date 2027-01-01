<?php

/**
 * The query log of a database driver, with a cap on its length.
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
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Database;

trait QueryLogTrait
{
    /**
     * The log stops growing at this length (1 MiB). A web request stays far below it; a
     * long-running command such as a restore, which sends every row of a dump through
     * query(), would otherwise hold the whole dump in memory.
     */
    public const int QUERY_LOG_LIMIT = 1_048_576;

    private string $sqlLog = '';

    private function appendToLog(string $text): void
    {
        if (strlen($this->sqlLog) < self::QUERY_LOG_LIMIT) {
            $this->sqlLog .= $text;
        }
    }
}
