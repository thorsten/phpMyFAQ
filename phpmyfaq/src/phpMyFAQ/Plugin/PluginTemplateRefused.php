<?php

/**
 * A plugin template that is not served: not found, or not the bytes plugin.json lists.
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

use Twig\Error\LoaderError;

/**
 * A LoaderError, so Twig treats it like any template that is not found ("ignore missing" included).
 * Twig passes it on unchanged through include, extends, embed and import; a request that ends in it
 * answers "not found" (PluginTemplateNotFoundListener), never a server error.
 */
final class PluginTemplateRefused extends LoaderError
{
    /**
     * @param string $plugin the plugin name, "" when no active plugin owns the namespace
     * @param string $relativePath the path relative to the plugin directory, "" when there is none
     */
    public function __construct(
        public readonly string $template,
        public readonly string $plugin,
        public readonly string $relativePath,
        public readonly string $reason,
    ) {
        parent::__construct(sprintf(
            'The plugin template "%s" was not loaded: %s.',
            $template,
            $relativePath === '' ? $reason : sprintf('"%s" %s', $relativePath, $reason),
        ));
    }

    public static function notFound(string $template, string $plugin = ''): self
    {
        return new self($template, $plugin, '', 'it was not found');
    }
}
