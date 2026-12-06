<?php

/**
 * Resumable handler that exports the database table by table.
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
 * @since     2026-12-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Queue\Handler;

use InvalidArgumentException;
use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Queue\JobContext;
use phpMyFAQ\Queue\JobOutcome;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Message\QueueMessageInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exports the database table by table. Each table goes to its own chunk file, so repeating a
 * chunk overwrites it instead of duplicating rows; the last chunk joins and signs the files.
 */
final class BackupHandler implements ResumableHandler
{
    public function __construct(
        private readonly Backup $backup,
        private readonly string $directory,
    ) {
    }

    public static function pointerFile(string $directory, #[SensitiveParameter] string $token): string
    {
        return $directory . '/' . $token . '.name';
    }

    public function handle(QueueMessageInterface $message, JobContext $context): JobOutcome
    {
        if (!$message instanceof BackupMessage) {
            throw new InvalidArgumentException(sprintf(
                'The backup handler cannot process a message of class %s.',
                $message::class,
            ));
        }

        // A finished job that is delivered again must not export a second time.
        if (is_file(self::pointerFile($this->directory, $message->token))) {
            return JobOutcome::finished();
        }

        $filesystem = new Filesystem();
        $filesystem->mkdir($this->directory, mode: 0o700);

        $tableNames = $this->backup->getBackupTableNames($message->type);
        $tables = array_values(array_filter(
            explode(' ', $tableNames),
            static fn(string $table): bool => $table !== '',
        ));
        $total = count($tables);
        $index = min($total, max(0, (int) ($context->cursor ?? '0')));

        // Always export at least one table per chunk, or a tight deadline would stall the job.
        while ($index < $total) {
            $this->write(
                $filesystem,
                $this->chunkFile($message->token, $index),
                $this->backup->tableBackupQueries($tables[$index]),
            );
            ++$index;

            if ($context->timeLeft() <= 0.0) {
                break;
            }
        }

        if ($index < $total) {
            return JobOutcome::continue((string) $index, $index, $total);
        }

        $this->assemble($filesystem, $message, $tableNames, $total);

        return JobOutcome::finished();
    }

    private function assemble(Filesystem $filesystem, BackupMessage $message, string $tableNames, int $total): void
    {
        $content = $this->backup->backupHeader($tableNames);
        $chunkFiles = [];
        for ($index = 0; $index < $total; ++$index) {
            $chunkFile = $this->chunkFile($message->token, $index);
            $chunk = is_file($chunkFile) ? file_get_contents($chunkFile) : false;
            if ($chunk === false) {
                throw new RuntimeException(sprintf(
                    'Backup chunk %d of %d is missing (%s); retry the backup from the start.',
                    $index + 1,
                    $total,
                    $chunkFile,
                ));
            }

            $content .= $chunk;
            $chunkFiles[] = $chunkFile;
        }

        $fileName = basename($this->backup->createBackup($message->type->value, $content));

        $this->write($filesystem, $this->directory . '/' . $fileName, $content);
        $this->write($filesystem, self::pointerFile($this->directory, $message->token), $fileName);
        $filesystem->remove($chunkFiles);
    }

    private function write(Filesystem $filesystem, string $file, string $content): void
    {
        $filesystem->dumpFile($file, $content);
        $filesystem->chmod($file, mode: 0o600);
    }

    private function chunkFile(#[SensitiveParameter] string $token, int $index): string
    {
        return sprintf('%s/%s.%d.part', $this->directory, $token, $index);
    }
}
