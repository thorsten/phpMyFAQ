<?php

/**
 * Verdict of an access decision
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
 * @since     2026-12-11
 */

declare(strict_types=1);

namespace phpMyFAQ\Security;

/**
 * The answer to "may this user call this route", with the reason given to the caller.
 */
final readonly class AccessVerdict
{
    private function __construct(
        public AccessOutcome $outcome,
        public string $reason,
    ) {
    }

    public static function granted(): self
    {
        return new self(AccessOutcome::Granted, '');
    }

    public static function unauthenticated(string $reason): self
    {
        return new self(AccessOutcome::Unauthenticated, $reason);
    }

    public static function forbidden(string $reason): self
    {
        return new self(AccessOutcome::Forbidden, $reason);
    }
}
