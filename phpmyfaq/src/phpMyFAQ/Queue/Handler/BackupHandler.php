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

use Closure;
use InvalidArgumentException;
use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\JobContext;
use phpMyFAQ\Queue\JobOutcome;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Message\QueueMessageInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Exports the database table by table. Each table goes to its own chunk file, so repeating a
 * chunk overwrites it instead of duplicating rows; the last chunk joins and signs the files.
 */
final class BackupHandler implements ResumableHandler
{
    /** Work files of a job that died are removed after this many seconds. */
    private const int STALE_WORK_FILE_SECONDS = 86_400;

    /** Finished backups kept when queue.scheduledBackupsToKeep is missing or 0. */
    private const int DEFAULT_BACKUPS_TO_KEEP = 7;

    /** @var Closure(): int */
    private readonly Closure $now;

    private readonly Filesystem $filesystem;

    /**
     * @param (Closure(): int)|null $now unix time; injected by tests
     * @param Configuration|null $configuration number of backups to keep and the logger; without
     *   it the default number is kept and nothing is logged
     */
    public function __construct(
        private readonly Backup $backup,
        private readonly string $directory,
        ?Closure $now = null,
        private readonly ?Configuration $configuration = null,
        ?Filesystem $filesystem = null,
    ) {
        $this->now = $now ?? time(...);
        $this->filesystem = $filesystem ?? new Filesystem();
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

        $previousUmask = umask(0o077);
        try {
            return $this->export($message, $context, $this->filesystem);
        } finally {
            umask($previousUmask);
        }
    }

    private function export(BackupMessage $message, JobContext $context, Filesystem $filesystem): JobOutcome
    {
        $filesystem->mkdir($this->directory, mode: 0o700);
        $this->tightenDirectory($filesystem);

        if ($context->cursor === null) {
            $this->sweepStaleWorkFiles($filesystem);
        }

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

        return $this->finish($filesystem, $message, $tableNames, $total);
    }

    /**
     * An existing directory may have been created with wider permissions, for example by a 4.2
     * cron job. A directory owned by another user cannot be changed; the backup still works as
     * long as it is writable, so that is only a warning.
     */
    private function tightenDirectory(Filesystem $filesystem): void
    {
        clearstatcache(true, $this->directory);
        $permissions = fileperms($this->directory);
        if ($permissions === false || ($permissions & 0o077) === 0) {
            return;
        }

        try {
            $filesystem->chmod($this->directory, mode: 0o700);
        } catch (IOException $exception) {
            $this->configuration?->getLogger()->warning('The backup directory could not be restricted to its owner; backups stay readable for others.', [
                'directory' => $this->directory,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Removes work files that a failed or crashed job left behind. Only names this handler creates
     * are touched: finished backups and their pointer files are never matched.
     */
    private function sweepStaleWorkFiles(Filesystem $filesystem): void
    {
        $limit = ($this->now)() - self::STALE_WORK_FILE_SECONDS;
        $files = glob($this->directory . '/*');
        foreach ($files === false ? [] : $files as $file) {
            if (preg_match('/^[a-f0-9]{32}\.(\d+|sql)\.part$/', basename($file)) !== 1) {
                continue;
            }

            $modified = is_file($file) ? filemtime($file) : false;
            if ($modified !== false && $modified < $limit) {
                $filesystem->remove($file);
            }
        }
    }

    /**
     * The assembled content is stored in a work file before it is signed, so a retry after a
     * crash signs and writes the same bytes instead of assembling (and registering) again.
     */
    private function finish(Filesystem $filesystem, BackupMessage $message, string $tableNames, int $total): JobOutcome
    {
        $workFile = $this->workFile($message->token);
        $chunkFiles = [];
        for ($index = 0; $index < $total; ++$index) {
            $chunkFiles[] = $this->chunkFile($message->token, $index);
        }

        $content = is_file($workFile) ? file_get_contents($workFile) : $this->assemble($tableNames, $chunkFiles);
        if ($content === null) {
            // Retrying with the same cursor cannot bring a deleted chunk back.
            return JobOutcome::failed();
        }

        if ($content === false) {
            throw new RuntimeException(sprintf('The backup work file %s cannot be read.', $workFile));
        }

        if (!is_file($workFile)) {
            $this->write($filesystem, $workFile, $content);
        }

        $fileName = basename($this->backup->createBackup($message->type->value, $content));

        $this->write($filesystem, $this->directory . '/' . $fileName, $content);
        $this->write($filesystem, self::pointerFile($this->directory, $message->token), $fileName);
        $filesystem->remove([...$chunkFiles, $workFile]);

        $this->pruneFinishedBackups($filesystem);

        return JobOutcome::finished();
    }

    /**
     * Keeps the newest finished backups of this handler and deletes older ones. A backup belongs
     * to this handler when its pointer file <token>.name exists; files without one are never
     * touched. A failure is logged and never fails the job: the backup itself is complete.
     */
    private function pruneFinishedBackups(Filesystem $filesystem): void
    {
        $candidates = glob($this->directory . '/*.name');
        $pointers = array_values(array_filter(
            $candidates === false ? [] : $candidates,
            static fn(string $file): bool => preg_match('/^[a-f0-9]{32}\.name$/', basename($file)) === 1,
        ));
        $modified = [];
        foreach ($pointers as $pointer) {
            $modified[$pointer] = (int) filemtime($pointer);
        }

        // Newest first; the file name breaks ties so the order is stable.
        uksort(
            $modified,
            static fn(string $left, string $right): int => (
                [$modified[$right], $left] <=> [
                    $modified[$left],
                    $right,
                ]
            ),
        );

        foreach (array_slice(array_keys($modified), $this->backupsToKeep()) as $pointer) {
            try {
                $this->removeFinishedBackup($filesystem, $pointer);
            } catch (Throwable $throwable) {
                $this->configuration?->getLogger()->warning('An old backup could not be deleted.', [
                    'pointer' => basename($pointer),
                    'message' => $throwable->getMessage(),
                ]);
            }
        }
    }

    private function removeFinishedBackup(Filesystem $filesystem, string $pointer): void
    {
        $fileName = $this->backupFileNamedBy($pointer);
        if ($fileName !== null) {
            $filesystem->remove($this->directory . '/' . $fileName);
            $this->backup->deleteBackupRecord($fileName);
        }

        $filesystem->remove($pointer);
    }

    /**
     * The same checks as the download route: a bare .sql file name that resolves inside the
     * backup directory. Anything else is left alone.
     */
    private function backupFileNamedBy(string $pointer): ?string
    {
        $content = file_get_contents($pointer);
        if ($content === false) {
            throw new RuntimeException(sprintf('The backup pointer %s cannot be read.', basename($pointer)));
        }

        $fileName = basename(trim($content));
        $file = $this->directory . '/' . $fileName;
        if ($fileName !== trim($content) || !str_ends_with($fileName, '.sql') || !is_file($file)) {
            return null;
        }

        $directory = realpath($this->directory);
        $resolved = realpath($file);
        if (
            $directory === false
            || $resolved === false
            || !str_starts_with($resolved, $directory . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $fileName;
    }

    private function backupsToKeep(): int
    {
        $configured = $this->configuration?->get('queue.scheduledBackupsToKeep');
        $keep = is_numeric($configured) ? (int) $configured : 0;

        // 0 only switches the scheduled backup off; backups started by an administrator are still pruned.
        return $keep > 0 ? $keep : self::DEFAULT_BACKUPS_TO_KEEP;
    }

    /**
     * @param list<string> $chunkFiles
     * @return string|null null when a chunk file is missing
     */
    private function assemble(string $tableNames, array $chunkFiles): ?string
    {
        $content = $this->backup->backupHeader($tableNames);
        foreach ($chunkFiles as $chunkFile) {
            $chunk = is_file($chunkFile) ? file_get_contents($chunkFile) : false;
            if ($chunk === false) {
                return null;
            }

            $content .= $chunk;
        }

        return $content;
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

    private function workFile(#[SensitiveParameter] string $token): string
    {
        return sprintf('%s/%s.sql.part', $this->directory, $token);
    }
}
