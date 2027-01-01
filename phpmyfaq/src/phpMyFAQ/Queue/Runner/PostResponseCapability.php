<?php

/**
 * Tells whether the response can be delivered before the script ends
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

use Closure;

/**
 * Tells whether this server can hand the response to the visitor before the script ends.
 * Only then may the in-request runner work without slowing the page down.
 * It probes the two functions that Response::send() calls; FrankenPHP provides fastcgi_finish_request as an alias.
 */
class PostResponseCapability
{
    private const array FINISH_FUNCTIONS = [
        'fastcgi_finish_request',
        'litespeed_finish_request',
    ];

    /** @var Closure(string): bool */
    private readonly Closure $functionExists;

    /**
     * @param (Closure(string): bool)|null $functionExists injected by tests
     */
    public function __construct(?Closure $functionExists = null)
    {
        $this->functionExists = $functionExists ?? function_exists(...);
    }

    public function isAvailable(): bool
    {
        return array_any(self::FINISH_FUNCTIONS, fn(string $function): bool => ($this->functionExists)($function));
    }
}
