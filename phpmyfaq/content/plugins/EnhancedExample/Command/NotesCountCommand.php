<?php

/**
 * Prints how many notes the Enhanced Example plugin has stored.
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

namespace phpMyFAQ\Plugin\EnhancedExample\Command;

use phpMyFAQ\Plugin\EnhancedExample\NoteRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Run it with "php bin/console enhanced-example:notes:count". A command name of a plugin starts
 * with its slug and a colon.
 */
#[AsCommand(name: 'enhanced-example:notes:count', description: 'Count the notes of the Enhanced Example plugin')]
final class NotesCountCommand extends Command
{
    public function __construct(
        private readonly NoteRepository $noteRepository,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $count = $this->noteRepository->count();
        } catch (Throwable $throwable) {
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln($throwable->getMessage());

            return Command::FAILURE;
        }

        $output->writeln((string) $count);

        return Command::SUCCESS;
    }
}
