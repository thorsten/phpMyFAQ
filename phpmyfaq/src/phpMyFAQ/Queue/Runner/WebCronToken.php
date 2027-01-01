<?php

/**
 * Holds the secret token that protects the web cron endpoint.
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

use phpMyFAQ\Configuration;

class WebCronToken
{
    private const string CONFIGURATION_KEY = 'queue.webCronToken';

    public function __construct(
        private readonly Configuration $configuration,
    ) {
    }

    public function current(): string
    {
        $token = $this->configuration->get(self::CONFIGURATION_KEY);

        return is_string($token) ? $token : '';
    }

    public function rotate(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->configuration->set(self::CONFIGURATION_KEY, $token);

        return $token;
    }

    public function matches(#[\SensitiveParameter] string $candidate): bool
    {
        $current = $this->current();

        // An unset token must not be matched by an empty candidate.
        if ($current === '' || $candidate === '') {
            return false;
        }

        return hash_equals($current, $candidate);
    }
}
