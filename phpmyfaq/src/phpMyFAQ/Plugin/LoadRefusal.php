<?php

/**
 * Why an active plugin is not loaded in this request.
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

/**
 * A refusal either counts as a load failure (a plugin that fails too often in a row is
 * deactivated) or switches the plugin off at once, because its files are not the ones that were
 * activated or it does not support this phpMyFAQ version.
 */
final readonly class LoadRefusal
{
    private function __construct(
        public string $reason,
        public bool $deactivates,
    ) {
    }

    public static function failure(string $reason): self
    {
        return new self($reason, deactivates: false);
    }

    public static function deactivation(string $reason): self
    {
        return new self($reason, deactivates: true);
    }
}
