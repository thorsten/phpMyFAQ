<?php

/**
 * Console command that lists the available backups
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
use phpMyFAQ\Backup\BackupManifest;
use phpMyFAQ\Backup\BackupPart;
use phpMyFAQ\Backup\BackupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'phpmyfaq:backup:list', description: 'List the available backups, newest first')]
final class BackupListCommand extends Command
{
    private const array FORMATS = ['table', 'json'];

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
            name: 'format',
            shortcut: null,
            mode: InputOption::VALUE_REQUIRED,
            description: 'Output format: table or json',
            default: 'table',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $symfonyStyle = new SymfonyStyle($input, $output);
        /** @var mixed $format */
        $format = $input->getOption('format');
        if (!in_array($format, self::FORMATS, strict: true)) {
            $symfonyStyle
                ->getErrorStyle()
                ->error(sprintf(
                    'Unknown format "%s". Use one of: %s.',
                    is_string($format) ? $format : '',
                    implode(', ', self::FORMATS),
                ));
            return Command::FAILURE;
        }

        try {
            $listing = ($this->backupService)()->list();
            $rows = array_map(fn(BackupManifest $manifest): array => [
                'id' => $manifest->id->value,
                'created' => $manifest->createdAt->format(DATE_ATOM),
                'size' => $this->sizeOf($manifest),
                'version' => $manifest->phpMyFaqVersion,
                'parts' => array_map(static fn(BackupPart $part): string => $part->name, $manifest->parts),
            ], $listing->manifests);
        } catch (Throwable $throwable) {
            $symfonyStyle->getErrorStyle()->error('The backups cannot be listed: ' . $throwable->getMessage());
            return Command::FAILURE;
        }

        // On the error output, so that the JSON on the standard output stays parseable.
        foreach ($listing->skipped as $id => $reason) {
            $symfonyStyle->getErrorStyle()->warning(sprintf('The backup %s is not listed: %s', $id, $reason));
        }

        if ($format === 'json') {
            $output->writeln(json_encode($rows, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        if ($rows === []) {
            $symfonyStyle->note('No backups found. Create one with phpmyfaq:backup:create.');
            return Command::SUCCESS;
        }

        $symfonyStyle->table(['Id', 'Created (UTC)', 'Size (bytes)', 'phpMyFAQ', 'Parts'], array_map(
            static fn(array $row): array => [
                $row['id'],
                $row['created'],
                $row['size'],
                $row['version'],
                implode(', ', $row['parts']),
            ],
            $rows,
        ));

        return Command::SUCCESS;
    }

    /**
     * The manifest is untrusted input: hostile part sizes can overflow the sum, which must not hide the other sets.
     */
    private function sizeOf(BackupManifest $manifest): ?int
    {
        try {
            return $manifest->totalSize();
        } catch (Throwable) {
            return null;
        }
    }
}
