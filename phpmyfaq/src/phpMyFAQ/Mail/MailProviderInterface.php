<?php

/**
 * Mail provider abstraction.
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
 * @since     2026-02-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Mail;

interface MailProviderInterface
{
    /**
     * @param array<string, int|string|null> $headers
     * @param string $body Plain text: the whole message, or the alternative of an HTML message
     * @param string $htmlBody HTML message, empty for a plain text mail that is sent as text/plain only
     */
    public function send(string $recipients, array $headers, string $body, string $htmlBody = ''): int;
}
