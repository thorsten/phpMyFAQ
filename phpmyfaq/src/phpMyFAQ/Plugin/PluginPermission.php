<?php

/**
 * A right that belongs to a plugin.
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

use InvalidArgumentException;

final readonly class PluginPermission
{
    /** Length of the faqright.name column. */
    private const int RIGHT_NAME_MAX_LENGTH = 50;

    /**
     * @param string $plugin the slug of the plugin (PluginManifest::slug())
     * @param string $key lower-case letters, digits and underscores, starting with a letter
     */
    public function __construct(
        public string $plugin,
        public string $key,
        public string $description = '',
    ) {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $plugin) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'A plugin permission needs the slug of its plugin (such as "reading-time"), got "%s".',
                $plugin,
            ));
        }

        if (preg_match('/^[a-z][a-z0-9_]*$/D', $key) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'The permission key "%s" of plugin "%s" must consist of lower-case letters, digits and underscores and start with a letter.',
                $key,
                $plugin,
            ));
        }

        if (strlen($this->rightName()) > self::RIGHT_NAME_MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'The right name "%s" is longer than %d characters; shorten the permission key.',
                $this->rightName(),
                self::RIGHT_NAME_MAX_LENGTH,
            ));
        }
    }

    public function rightName(): string
    {
        return 'plugin.' . $this->plugin . '.' . $this->key;
    }
}
