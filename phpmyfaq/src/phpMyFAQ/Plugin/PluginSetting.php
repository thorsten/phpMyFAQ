<?php

/**
 * A configuration setting that belongs to a plugin.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use InvalidArgumentException;

final readonly class PluginSetting
{
    /**
     * @param string $key the key without the "plugin.<slug>." prefix
     * @param string $labelKey translation key of the label shown on the plugin's settings page
     */
    public function __construct(
        public string $key,
        public string $default,
        public string $labelKey,
        public PluginSettingType $type = PluginSettingType::Text,
    ) {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/D', $key) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The setting key "%s" is invalid: a key starts with a letter and consists of up to 64 letters, digits, ".", "_" and "-".',
                $key,
            ));
        }

        if (trim($labelKey) === '') {
            throw new InvalidArgumentException(sprintf('The setting "%s" needs a translation key as its label.', $key));
        }
    }
}
