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
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Throwable;

/**
 * The phpmyfaq:plugin:* commands are the way back when a broken plugin fails every request, so an
 * invocation that runs a core command or one of them never loads a plugin. Everything else (no
 * command, list, help, completion, a name core does not know, an ambiguous name, an abbreviation of
 * another core command) does, to show or run the commands plugins add.
 *
 * The command name is taken and resolved the way the console application does it, against the
 * core commands only, so no input exists that runs a recovery command after plugins were loaded.
 */
final class PluginConsoleLoading
{
    private const string RECOVERY_NAMESPACE = 'phpmyfaq:plugin:';

    /** Commands that list other commands, so they need the plugin commands. */
    private const array LISTING_COMMANDS = ['list', 'help', 'completion', '_complete'];

    /**
     * @param Application $application holds the core commands only
     * @param list<string> $argv the raw arguments, script name first
     */
    public static function isNeeded(Application $application, array $argv): bool
    {
        $name = self::commandName($application, $argv);
        if ($name === null) {
            return true;
        }

        try {
            $command = $application->find($name);
        } catch (Throwable) {
            // Not found or ambiguous: nothing of core runs, unless it is spelled like a recovery command
            return !self::isRecovery($name);
        }

        $resolved = (string) $command->getName();
        if (in_array(strtolower($resolved), self::LISTING_COMMANDS, strict: true)) {
            return true;
        }

        return (
            !self::isRecovery($resolved)
            && !self::isSpelledExactly(array_values(array_map(strval(...), $command->getAliases())), $resolved, $name)
        );
    }

    /**
     * What Application::getCommandName() asks the input for, after the same binding.
     *
     * @param list<string> $argv
     */
    private static function commandName(Application $application, array $argv): ?string
    {
        $input = new ArgvInput($argv);

        try {
            $input->bind($application->getDefinition());

            return $input->getFirstArgument();
        } catch (Throwable) {
            // The application goes on with the arguments it has, too
            return $input->getFirstArgument();
        }
    }

    private static function isRecovery(string $name): bool
    {
        return str_starts_with(strtolower($name), self::RECOVERY_NAMESPACE);
    }

    /**
     * Whether the name is the resolved command's name or one of its aliases, apart from letter case.
     *
     * @param list<string> $aliases
     */
    private static function isSpelledExactly(array $aliases, string $resolved, string $name): bool
    {
        return in_array(
            strtolower($name),
            array_map(
                strtolower(...),
                [
                    $resolved,
                    ...$aliases,
                ],
            ),
            strict: true,
        );
    }
}
