<?php

/**
 * Console command that lists the plugins and their state.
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

namespace phpMyFAQ\Command;

use Closure;
use phpMyFAQ\Plugin\PluginCatalogue;
use phpMyFAQ\Plugin\PluginCatalogueEntry;
use phpMyFAQ\Plugin\PluginRegistryUnreadable;
use phpMyFAQ\Plugin\PluginStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Reads plugin.json files and the plugin table only: no plugin code runs.
 */
#[AsCommand(name: 'phpmyfaq:plugin:list', description: 'List the plugins in content/plugins and their state')]
final class PluginListCommand extends Command
{
    /**
     * @param Closure(): PluginCatalogue $pluginCatalogue resolved when the command runs
     */
    public function __construct(
        private readonly Closure $pluginCatalogue,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);

        try {
            $entries = ($this->pluginCatalogue)()->entries();
        } catch (PluginRegistryUnreadable) {
            $symfonyStyle
                ->getErrorStyle()
                ->error('The plugins cannot be listed: the plugin registry (table faqplugins) could not be read.');
            return Command::FAILURE;
        } catch (Throwable $throwable) {
            $symfonyStyle->getErrorStyle()->error('The plugins cannot be listed: ' . $throwable->getMessage());
            return Command::FAILURE;
        }

        if ($entries === []) {
            $symfonyStyle->writeln('No plugins found in content/plugins.');
            return Command::SUCCESS;
        }

        $symfonyStyle->table(['Name', 'Version', 'State', 'Installed version', 'Note'], array_map(
            static fn(PluginCatalogueEntry $entry): array => [
                OutputFormatter::escape($entry->name),
                OutputFormatter::escape($entry->version()),
                self::stateOf($entry),
                OutputFormatter::escape($entry->installed->version ?? ''),
                OutputFormatter::escape($entry->problem),
            ],
            $entries,
        ));

        return Command::SUCCESS;
    }

    /**
     * A plugin whose files are refused still has a stored state, which the status does not show.
     */
    private static function stateOf(PluginCatalogueEntry $entry): string
    {
        if ($entry->status === PluginStatus::Invalid && $entry->installed !== null) {
            return $entry->status->value . ' (stored: ' . $entry->installed->state->value . ')';
        }

        return $entry->status->value;
    }
}
