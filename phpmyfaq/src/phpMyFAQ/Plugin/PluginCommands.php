<?php

/**
 * Adds the console commands of the active plugins to the console application.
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
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Throwable;

/**
 * Adds the console commands of the active plugins to the console application. It runs after the
 * core commands were added and never replaces one of them. A command object is plugin code that
 * can change its name after it was registered, so name and aliases are read and checked again here
 * and added as they were checked.
 */
final class PluginCommands
{
    /**
     * @param array<string, PluginRegistrations> $registrations
     * @return int the number of commands that were added
     */
    public static function addTo(Application $application, array $registrations, LoggerInterface $logger): int
    {
        $logger = new NonThrowingLogger($logger);
        $added = 0;

        foreach ($registrations as $registration) {
            try {
                $slug = $registration->manifest->slug();
                $plugin = $registration->manifest->name;
                $commands = $registration->commands;
            } catch (Throwable $throwable) {
                $logger->error('The commands of a plugin were not added: ' . $throwable->getMessage());
                continue;
            }

            foreach ($commands as $command) {
                $added += self::addOne($application, $command, $slug, $plugin, $logger) ? 1 : 0;
            }
        }

        return $added;
    }

    private static function addOne(
        Application $application,
        Command $command,
        string $slug,
        string $plugin,
        LoggerInterface $logger,
    ): bool {
        $names = [];

        try {
            return PluginOutput::discard($plugin, $logger, static function () use (
                $application,
                $command,
                $slug,
                $plugin,
                $logger,
                &$names,
            ): bool {
                $names = [(string) $command->getName(), ...array_map(strval(...), $command->getAliases())];
                $refusal = self::refusal($application, $slug, $names);
                if ($refusal !== null) {
                    $logger->warning(
                        sprintf('The command "%s" of plugin "%s" was not added: %s.', $names[0], $plugin, $refusal),
                        ['plugin' => $slug, 'command' => $names[0]],
                    );

                    return false;
                }

                // Symfony reads the name and the aliases of what it is given again, and a plugin's
                // command can answer differently the second time. It is given a command that
                // holds the answers checked here and hands the work over to the plugin's command.
                $pinned = new LazyCommand(
                    $names[0],
                    array_slice($names, offset: 1),
                    $command->getDescription(),
                    $command->isHidden(),
                    static fn(): Command => $command,
                    isEnabled: null,
                );

                return $application->addCommand($pinned) instanceof Command;
            });
        } catch (Throwable $throwable) {
            $logger->error(
                sprintf(
                    'The command "%s" of plugin "%s" was not added: %s',
                    $names[0] ?? '?',
                    $plugin,
                    $throwable->getMessage(),
                ),
                ['plugin' => $slug, 'command' => $names[0] ?? '', 'exception' => $throwable],
            );

            return false;
        }
    }

    /**
     * Why the command may not be added, or null.
     *
     * @param list<string> $names the name followed by the aliases
     */
    private static function refusal(Application $application, string $slug, array $names): ?string
    {
        foreach ($names as $name) {
            if (!PluginNames::isOwnCommandName($slug, $name)) {
                return sprintf('"%s" is not inside the command namespace "%s:"', $name, $slug);
            }

            if ($application->has($name)) {
                return sprintf('a command named "%s" already exists', $name);
            }
        }

        return null;
    }
}
