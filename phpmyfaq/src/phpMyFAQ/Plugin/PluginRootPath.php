<?php

/**
 * Shows paths below the plugin directory relative to the installation.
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

/**
 * Refusals, integrity violations and invalid manifests name files with their absolute path. A
 * page shows "content/plugins/<Name>/..." instead, which tells an administrator the same without
 * the layout of the server. The text is not escaped here; the template escapes it.
 */
final readonly class PluginRootPath
{
    private const string SHOWN_AS = 'content/plugins';

    public function __construct(
        private string $pluginDirectory,
    ) {
    }

    public function shorten(string $text): string
    {
        $directories = [rtrim($this->pluginDirectory, characters: '/' . DIRECTORY_SEPARATOR)];
        $realPath = realpath($this->pluginDirectory);
        if ($realPath !== false) {
            $directories[] = $realPath;
        }

        // The longer path first, so that a path containing the other one is replaced whole
        usort($directories, static fn(string $first, string $second): int => strlen($second) <=> strlen($first));

        return str_replace(array_unique($directories), self::SHOWN_AS, $text);
    }
}
