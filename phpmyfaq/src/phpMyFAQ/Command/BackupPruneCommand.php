<?php

/**
 * Console command that deletes backups beyond the retention limits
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
use InvalidArgumentException;
use phpMyFAQ\Backup\BackupService;
use phpMyFAQ\Backup\RetentionPolicy;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'phpmyfaq:backup:prune', description: 'Delete backups that are older than the given limits')]
final class BackupPruneCommand extends Command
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
            ->addOption('keep-last', null, InputOption::VALUE_REQUIRED, 'Keep the newest N backups')
            ->addOption('keep-days', null, InputOption::VALUE_REQUIRED, 'Keep the backups of the last N days')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be deleted');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        $dryRun = $input->getOption('dry-run') === true;

        try {
            $policy = new RetentionPolicy($this->limit($input, 'keep-last'), $this->limit($input, 'keep-days'));
            $deleted = ($this->backupService)()->prune($policy, $dryRun);
        } catch (Throwable $throwable) {
            $symfonyStyle->getErrorStyle()->error('Pruning failed: ' . $throwable->getMessage());
            return Command::FAILURE;
        }

        $symfonyStyle->listing(array_map(strval(...), $deleted));
        $symfonyStyle->success(sprintf(
            $dryRun ? '%d backups would be deleted.' : '%d backups deleted.',
            count($deleted),
        ));

        return Command::SUCCESS;
    }

    private function limit(InputInterface $input, string $option): ?int
    {
        /** @var mixed $value */
        $value = $input->getOption($option);
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || preg_match('/^\d+\z/', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('--%s must be a whole number, 1 or greater.', $option));
        }

        return (int) $value;
    }
}
