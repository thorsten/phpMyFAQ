<?php

/**
 * One finding of an integrity check.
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

namespace phpMyFAQ\Plugin;

final readonly class IntegrityViolation
{
    private function __construct(
        public string $description,
        public IntegrityViolationKind $kind,
    ) {
    }

    public static function unavailable(string $description): self
    {
        return new self($description, IntegrityViolationKind::Unavailable);
    }

    public static function tampered(string $description): self
    {
        return new self($description, IntegrityViolationKind::Tampered);
    }
}
