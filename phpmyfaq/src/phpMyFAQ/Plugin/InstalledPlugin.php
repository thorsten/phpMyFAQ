<?php

/**
 * One installed plugin as stored in faqplugins.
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

final readonly class InstalledPlugin
{
    public function __construct(
        public string $name,
        public string $version,
        public PluginState $state,
        public PluginTimestamps $timestamps,
        public string $deactivationReason,
        public string $manifestHash,
        public int $loadFailures,
    ) {
    }
}
