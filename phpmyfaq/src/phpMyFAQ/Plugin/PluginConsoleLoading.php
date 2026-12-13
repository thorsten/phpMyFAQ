<?php

/**
 * Decides whether bin/console loads the active plugins.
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
 * The phpmyfaq:plugin:* commands are the way back when a broken plugin fails every request, so an
 * invocation of a core command or of one of them never loads a plugin. Everything else (no command,
 * list, help, completion, a name core does not know, an abbreviation) does, to show or run the
 * commands plugins add.
 */
final class PluginConsoleLoading
{
    private const string RECOVERY_NAMESPACE = 'phpmyfaq:plugin:';

    /** Commands that list other commands, so they need the plugin commands. */
    private const array LISTING_COMMANDS = ['list', 'help', 'completion', '_complete'];

    /**
     * @param list<string> $argv the raw arguments, script name first
     * @param list<string> $coreCommandNames the names and aliases of the commands core registered
     */
    public static function isNeeded(array $argv, array $coreCommandNames): bool
    {
        $name = self::commandName($argv);

        if ($name === null || in_array($name, self::LISTING_COMMANDS, strict: true)) {
            return true;
        }

        return !in_array($name, $coreCommandNames, strict: true) && !str_starts_with($name, self::RECOVERY_NAMESPACE);
    }

    /**
     * The first argument that is not an option, as the console application takes it.
     *
     * @param list<string> $argv
     */
    private static function commandName(array $argv): ?string
    {
        foreach (array_slice($argv, offset: 1) as $argument) {
            if ($argument === '--') {
                return null;
            }

            if (!str_starts_with($argument, '-')) {
                return $argument;
            }
        }

        return null;
    }
}
