<?php

/**
 * Console command that creates a backup of the database and, optionally, the uploaded files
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
 * @since     2026-12-08
 */

declare(strict_types=1);

namespace phpMyFAQ\Command;

use Closure;
use phpMyFAQ\Backup\BackupPart;
use phpMyFAQ\Backup\BackupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'phpmyfaq:backup:create',
    description: 'Create a backup of the database and, optionally, the uploaded files',
)]
final class BackupCreateCommand extends Command
{
    /**
     * @param Closure(): BackupService $backupService resolved when the command runs, so that a backup
     *                                               storage that cannot be built only fails this command
     */
    public function __construct(
        private readonly Closure $backupService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            name: 'with-files',
            shortcut: null,
            mode: InputOption::VALUE_NONE,
            description: 'Include attachments and uploaded images',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);

        try {
            $created = ($this->backupService)()->create($input->getOption('with-files') === true);
        } catch (Throwable $throwable) {
            $symfonyStyle->getErrorStyle()->error('The backup failed: ' . $throwable->getMessage());
            return Command::FAILURE;
        }

        $manifest = $created->manifest;
        $symfonyStyle->table(['Part', 'Size (bytes)', 'SHA-256'], array_map(static fn(BackupPart $part): array => [
            $part->name,
            $part->size,
            $part->sha256,
        ], $manifest->parts));
        $this->warnAboutSkippedFiles($symfonyStyle, $created->skippedFiles);
        $symfonyStyle->success(sprintf('Backup %s created.', $manifest->id->value));

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $skippedFiles
     */
    private function warnAboutSkippedFiles(SymfonyStyle $symfonyStyle, array $skippedFiles): void
    {
        if ($skippedFiles === []) {
            return;
        }

        $errorStyle = $symfonyStyle->getErrorStyle();
        $errorStyle->warning(sprintf(
            '%s left out of the files archive because a web server could run it or the name cannot be restored '
            . 'safely. Run the command with -v to see the names.',
            count($skippedFiles) === 1 ? '1 file was' : count($skippedFiles) . ' files were',
        ));
        if ($errorStyle->isVerbose()) {
            $errorStyle->listing($skippedFiles);
        }
    }
}
