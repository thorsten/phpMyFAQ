<?php

/**
 * The plugin loader refused to include the entry file of a plugin.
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
 * A request deactivates the plugin when the entry file was tampered with, and counts a load
 * failure when it is only unavailable for now.
 */
final class PluginFileRefused extends PluginException
{
    public function __construct(
        string $message,
        public readonly IntegrityViolationKind $kind,
    ) {
        parent::__construct($message);
    }
}
