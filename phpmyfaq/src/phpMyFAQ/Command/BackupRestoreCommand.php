<?php

/**
 * Console command that restores a backup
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
use phpMyFAQ\Backup\BackupId;
use phpMyFAQ\Backup\BackupService;
use phpMyFAQ\Backup\RestoreOptions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'phpmyfaq:backup:restore',
    description: 'Replace the database, and the uploaded files, with a backup',
)]
final class BackupRestoreCommand extends Command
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
        $this
            ->addArgument('id', InputArgument::REQUIRED, 'Backup id, as shown by phpmyfaq:backup:list')
            ->addOption('skip-files', null, InputOption::VALUE_NONE, 'Restore the database only')
            ->addOption(
                'force-version',
                null,
                InputOption::VALUE_NONE,
                'Restore although the backup was created with another schema version',
            )
            ->addOption(
                'skip-signature',
                null,
                InputOption::VALUE_NONE,
                'Restore without signature check when this server has no signing key; checksums are still verified',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $errorStyle = $symfonyStyle->getErrorStyle();

        try {
            $backupService = ($this->backupService)();
            $id = BackupId::fromString((string) $input->getArgument('id'));
            $options = new RestoreOptions(
                skipFiles: $input->getOption('skip-files') === true,
                forceVersion: $input->getOption('force-version') === true,
                skipSignature: $input->getOption('skip-signature') === true,
            );

            $verifiesSignature = $backupService->willVerifySignature($options);
            if (!$verifiesSignature) {
                $errorStyle->warning(
                    'The signature will not be verified: this server has no signing key and --skip-signature is '
                    . 'set. Only the checksums are checked.',
                );
            }

            // What was said before the question holds: a key that disappears while the question is open
            // must fail the restore, not turn it into one that only checks the checksums.
            $options = new RestoreOptions(
                $options->skipFiles,
                $options->forceVersion,
                skipSignature: !$verifiesSignature,
            );

            // --no-interaction is the confirmation; without an answer the default is not to restore.
            $question = sprintf('Replace all data of this installation with backup %s?', $id->value);
            if ($input->isInteractive() && !$symfonyStyle->confirm($question, default: false)) {
                $errorStyle->warning('Nothing was restored.');
                return Command::FAILURE;
            }

            $result = $backupService->restore($id, $options);
        } catch (Throwable $throwable) {
            $errorStyle->error('The restore failed: ' . $throwable->getMessage());
            return Command::FAILURE;
        }

        if (!$result->signatureVerified) {
            $errorStyle->warning(
                'The signature was not verified: only the checksums were checked, which does not detect a '
                . 'backup that was replaced on purpose.',
            );
        }

        $symfonyStyle->success(sprintf(
            'Backup %s restored: %d rows, %d files.',
            $id->value,
            $result->rows,
            $result->files,
        ));

        return Command::SUCCESS;
    }
}
