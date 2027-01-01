<?php

/**
 * What a plugin lifecycle hook may use.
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

use Psr\Log\LoggerInterface;

interface PluginContext
{
    /**
     * The stored value of one of the plugin's own settings, or null when it was never saved.
     *
     * @param string $key the key without the "plugin.<name>." prefix
     */
    public function setting(string $key): ?string;

    /**
     * Leading and trailing whitespace of the value is removed before it is stored.
     *
     * @param string $key the key without the "plugin.<name>." prefix
     * @throws PluginException when the value cannot be stored
     */
    public function saveSetting(string $key, string $value): void;

    public function logger(): LoggerInterface;

    /**
     * The absolute directory of the plugin, without a trailing slash.
     */
    public function directory(): string;
}
