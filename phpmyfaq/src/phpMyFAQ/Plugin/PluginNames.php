<?php

/**
 * The identifiers a plugin owns: its command namespace and its task and route name prefix.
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
 * One definition of "inside the plugin's own namespace", used by the registrar when a plugin
 * registers and by the consumers when core code uses the registration.
 */
final class PluginNames
{
    /** What follows "plugin.<slug>." in a translation key, route name or task name. */
    private const string NAME_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/D';

    /** What follows "<slug>:" in a command name. */
    private const string COMMAND_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9:_-]{0,127}$/D';

    /**
     * Whether the name is "plugin.<slug>.<something>" with something made of plain characters.
     */
    public static function isOwnName(string $slug, string $name): bool
    {
        $prefix = self::prefix($slug);

        return str_starts_with($name, $prefix) && preg_match(self::NAME_PATTERN, substr($name, strlen($prefix))) === 1;
    }

    /**
     * Whether the name is "<slug>:<something>" with something made of letters, digits, ":", "_" or "-".
     */
    public static function isOwnCommandName(string $slug, string $name): bool
    {
        $prefix = $slug . ':';

        return (
            str_starts_with($name, $prefix)
            && preg_match(self::COMMAND_PATTERN, substr($name, strlen($prefix))) === 1
        );
    }

    /**
     * The prefix of the identifiers a plugin owns: services, translation keys, route names and
     * scheduled tasks.
     */
    public static function prefix(string $slug): string
    {
        return 'plugin.' . $slug . '.';
    }
}
