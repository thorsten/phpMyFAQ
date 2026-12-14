<?php

namespace phpMyFAQ\Queue\Handler;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Queue\JobContext;
use phpMyFAQ\Queue\JobOutcome;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Message\SendMailMessage;
use phpMyFAQ\Queue\RetryPolicy;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
#[CoversClass(BackupHandler::class)]
#[UsesClass(BackupMessage::class)]
#[UsesClass(JobContext::class)]
#[UsesClass(JobOutcome::class)]
#[UsesClass(RetryPolicy::class)]
#[UsesClass(SendMailMessage::class)]
class BackupHandlerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/pmf-backup-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        if (is_file($this->directory)) {
            unlink($this->directory);
        }

        @rmdir($this->directory);

        parent::tearDown();
    }

    private function backup(): Backup
    {
        $backup = $this->createStub(Backup::class);
        $backup->method('getBackupTableNames')->willReturn('faqconfig faqdata faqglossary ');
        $backup->method('backupHeader')->willReturnCallback(static fn(string $tables): string => '-- ' . $tables);
        $backup->method('tableBackupQueries')->willReturnCallback(
            static fn(string $table): string => '[' . $table . ']',
        );
        $backup->method('createBackup')->willReturn('phpmyfaq-data.2026-12-06-10-00-00.sql');

        return $backup;
    }

    private function farDeadline(): float
    {
        return microtime(true) + 60;
    }

    public function testExportsEveryTableInOneChunkWhenThereIsTime(): void
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        $handler = new BackupHandler($this->backup(), $this->directory);

        $outcome = $handler->handle($message, new JobContext(null, $this->farDeadline()));

        $this->assertTrue($outcome->isFinished());
        $this->assertSame(
            '-- faqconfig faqdata faqglossary [faqconfig][faqdata][faqglossary]',
            file_get_contents($this->directory . '/phpmyfaq-data.2026-12-06-10-00-00.sql'),
        );
        $this->assertSame(
            'phpmyfaq-data.2026-12-06-10-00-00.sql',
            file_get_contents(BackupHandler::pointerFile($this->directory, $message->token)),
        );
        $this->assertSame([], glob($this->directory . '/*.part'));
    }

    public function testAnExpiredDeadlineStillMakesProgressAndThenYields(): void
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        $handler = new BackupHandler($this->backup(), $this->directory);

        $first = $handler->handle($message, new JobContext(null, microtime(true) - 1));

        $this->assertSame('continue', $first->status);
        $this->assertSame('1', $first->cursor);
        $this->assertSame(1, $first->done);
        $this->assertSame(3, $first->total);

        $second = $handler->handle($message, new JobContext('1', microtime(true) - 1));
        $third = $handler->handle($message, new JobContext('2', microtime(true) - 1));

        $this->assertSame('2', $second->cursor);
        $this->assertTrue($third->isFinished());
        $this->assertSame(
            '-- faqconfig faqdata faqglossary [faqconfig][faqdata][faqglossary]',
            file_get_contents($this->directory . '/phpmyfaq-data.2026-12-06-10-00-00.sql'),
        );
    }

    public function testRepeatingAChunkDoesNotDuplicateItsTable(): void
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        $handler = new BackupHandler($this->backup(), $this->directory);

        $handler->handle($message, new JobContext(null, microtime(true) - 1));
        $handler->handle($message, new JobContext(null, microtime(true) - 1));
        $handler->handle($message, new JobContext('1', $this->farDeadline()));

        $this->assertSame(
            '-- faqconfig faqdata faqglossary [faqconfig][faqdata][faqglossary]',
            file_get_contents($this->directory . '/phpmyfaq-data.2026-12-06-10-00-00.sql'),
        );
    }

    public function testFilesAreNotReadableByOthers(): void
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        new BackupHandler($this->backup(), $this->directory)->handle($message, new JobContext(null, $this->farDeadline()));

        $this->assertSame(0o600, fileperms($this->directory . '/phpmyfaq-data.2026-12-06-10-00-00.sql') & 0o777);
        $this->assertSame(0o700, fileperms($this->directory) & 0o777);
    }

    public function testACursorBeyondTheTableListFinishesInsteadOfLooping(): void
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        $handler = new BackupHandler($this->backup(), $this->directory);
        $handler->handle($message, new JobContext(null, $this->farDeadline()));

        // The table list shrank between chunks (a plugin table was dropped).
        $outcome = $handler->handle($message, new JobContext('99', $this->farDeadline()));

        $this->assertTrue($outcome->isFinished());
    }

    public function testAFinishedJobDeliveredAgainDoesNothing(): void
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        $handler = new BackupHandler($this->backup(), $this->directory);
        $handler->handle($message, new JobContext(null, $this->farDeadline()));
        $before = glob($this->directory . '/*');

        $outcome = $handler->handle($message, new JobContext(null, $this->farDeadline()));

        $this->assertTrue($outcome->isFinished());
        $this->assertSame($before, glob($this->directory . '/*'));
    }

    private function touchOld(string $name, int $age): string
    {
        $file = $this->directory . '/' . $name;
        file_put_contents($file, 'x');
        touch($file, time() - $age);

        return $file;
    }

    public function testTheFirstChunkRemovesOldWorkFilesOfOtherJobsOnly(): void
    {
        mkdir($this->directory, 0o700);
        $oldPart = $this->touchOld(str_repeat('b', 32) . '.0.part', 90_000);
        $oldWork = $this->touchOld(str_repeat('b', 32) . '.sql.part', 90_000);
        $freshPart = $this->touchOld(str_repeat('c', 32) . '.0.part', 60);
        $oldBackup = $this->touchOld('phpmyfaq-data.2026-01-01-10-00-00.sql', 900_000);
        $oldPointer = $this->touchOld(str_repeat('d', 32) . '.name', 900_000);
        $oldForeign = $this->touchOld('notes.part', 900_000);

        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        new BackupHandler($this->backup(), $this->directory)->handle($message, new JobContext(
            null,
            $this->farDeadline(),
        ));

        $this->assertFileDoesNotExist($oldPart);
        $this->assertFileDoesNotExist($oldWork);
        $this->assertFileExists($freshPart);
        $this->assertFileExists($oldBackup);
        $this->assertFileExists($oldPointer);
        $this->assertFileExists($oldForeign);
    }

    public function testAnInjectedClockDecidesWhatIsOld(): void
    {
        mkdir($this->directory, 0o700);
        $part = $this->touchOld(str_repeat('b', 32) . '.0.part', 60);

        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        new BackupHandler($this->backup(), $this->directory, static fn(): int => time() + 86_400 * 2)->handle(
            $message,
            new JobContext(null, $this->farDeadline()),
        );

        $this->assertFileDoesNotExist($part);
    }

    public function testLaterChunksDoNotSweep(): void
    {
        mkdir($this->directory, 0o700);
        $oldPart = $this->touchOld(str_repeat('b', 32) . '.0.part', 90_000);

        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        new BackupHandler($this->backup(), $this->directory)->handle($message, new JobContext(
            '1',
            microtime(true) - 1,
        ));

        $this->assertFileExists($oldPart);
    }

    public function testARetryAfterAnInterruptedFinishReusesTheWorkFile(): void
    {
        $backup = $this->createMock(Backup::class);
        $backup->method('getBackupTableNames')->willReturn('faqconfig faqdata ');
        $backup->expects($this->once())->method('backupHeader')->willReturn('-- header ');
        $backup->method('tableBackupQueries')->willReturnCallback(static fn(string $table): string => '[' . $table . ']');
        $backup->expects($this->exactly(2))->method('createBackup')->willReturn('phpmyfaq-data.sql');

        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        $handler = new BackupHandler($backup, $this->directory);

        // A directory in place of the pointer file makes the last step of the first run fail.
        mkdir(BackupHandler::pointerFile($this->directory, $message->token), 0o700, true);
        try {
            $handler->handle($message, new JobContext(null, $this->farDeadline()));
            $this->fail('The pointer file could not be written, the run must fail.');
        } catch (IOException) {
            // expected
        }

        $workFile = $this->directory . '/' . $message->token . '.sql.part';
        $this->assertSame('-- header [faqconfig][faqdata]', file_get_contents($workFile));
        $this->assertSame(0o600, fileperms($workFile) & 0o777);
        $this->assertSame(0o600, fileperms($this->directory . '/' . $message->token . '.0.part') & 0o777);

        rmdir(BackupHandler::pointerFile($this->directory, $message->token));
        $outcome = $handler->handle($message, new JobContext('2', $this->farDeadline()));

        $this->assertTrue($outcome->isFinished());
        $this->assertSame('-- header [faqconfig][faqdata]', file_get_contents($this->directory . '/phpmyfaq-data.sql'));
        $this->assertSame([], glob($this->directory . '/*.part'));
    }

    public function testAMissingChunkFailsTheJobInsteadOfRetrying(): void
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        $handler = new BackupHandler($this->backup(), $this->directory);

        // Chunk 1 was never written, as if the file had been deleted between two runs.
        $outcome = $handler->handle($message, new JobContext('2', microtime(true) - 1));

        $this->assertSame('failed', $outcome->status);
        $this->assertSame([], glob($this->directory . '/*.name'));
    }

    public function testAnExistingWideDirectoryIsTightened(): void
    {
        mkdir($this->directory, 0o755);
        chmod($this->directory, 0o755);

        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);
        new BackupHandler($this->backup(), $this->directory)->handle($message, new JobContext(
            null,
            $this->farDeadline(),
        ));

        clearstatcache();
        $this->assertSame(0o700, fileperms($this->directory) & 0o777);
    }

    public function testAnUnusableDirectoryThrowsSoThatTheJobIsRetried(): void
    {
        file_put_contents($this->directory, 'not a directory');

        $this->expectException(IOException::class);

        new BackupHandler($this->backup(), $this->directory)->handle(
            BackupMessage::create(BackupType::BACKUP_TYPE_DATA),
            new JobContext(null, $this->farDeadline()),
        );
    }

    private function configuration(mixed $backupsToKeep, ?TestHandler $logHandler = null): Configuration
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $key): mixed => $key === 'queue.scheduledBackupsToKeep'
                ? $backupsToKeep
                : null);
        $configuration->method('getLogger')->willReturn(new Logger('test', [$logHandler ?? new TestHandler()]));

        return $configuration;
    }

    /**
     * A finished backup of an earlier job: the backup file and its pointer, both $age seconds old.
     *
     * @return array{string, string} backup file and pointer file
     */
    private function finishedBackup(string $tokenCharacter, int $age): array
    {
        $fileName = sprintf('phpmyfaq-data.old-%s.sql', $tokenCharacter);
        $backup = $this->touchOld($fileName, $age);
        $pointer = $this->directory . '/' . str_repeat($tokenCharacter, 32) . '.name';
        file_put_contents($pointer, $fileName);
        touch($pointer, time() - $age);

        return [$backup, $pointer];
    }

    private function runBackup(Backup $backup, ?Configuration $configuration, ?Filesystem $filesystem = null): JobOutcome
    {
        $message = BackupMessage::create(BackupType::BACKUP_TYPE_DATA);

        return new BackupHandler($backup, $this->directory, null, $configuration, $filesystem)->handle(
            $message,
            new JobContext(null, $this->farDeadline()),
        );
    }

    public function testOnlyTheNewestFinishedBackupsAreKept(): void
    {
        mkdir($this->directory, 0o700);
        [$newerBackup, $newerPointer] = $this->finishedBackup('a', 3600);
        [$olderBackup, $olderPointer] = $this->finishedBackup('b', 7200);
        [$oldestBackup, $oldestPointer] = $this->finishedBackup('c', 10_800);

        $backup = $this->createMock(Backup::class);
        $backup->method('getBackupTableNames')->willReturn('faqconfig ');
        $backup->method('backupHeader')->willReturn('-- ');
        $backup->method('tableBackupQueries')->willReturn('[faqconfig]');
        $backup->method('createBackup')->willReturn('phpmyfaq-data.new.sql');
        $deleted = [];
        $backup
            ->expects($this->exactly(2))
            ->method('deleteBackupRecord')
            ->willReturnCallback(static function (string $fileName) use (&$deleted): bool {
                $deleted[] = $fileName;

                return true;
            });

        $outcome = $this->runBackup($backup, $this->configuration('2'));

        $this->assertTrue($outcome->isFinished());
        $this->assertFileExists($this->directory . '/phpmyfaq-data.new.sql');
        $this->assertFileExists($newerBackup);
        $this->assertFileExists($newerPointer);
        $this->assertFileDoesNotExist($olderBackup);
        $this->assertFileDoesNotExist($olderPointer);
        $this->assertFileDoesNotExist($oldestBackup);
        $this->assertFileDoesNotExist($oldestPointer);
        $this->assertSame(['phpmyfaq-data.old-b.sql', 'phpmyfaq-data.old-c.sql'], $deleted);
    }

    public function testZeroKeepsTheDefaultOfSevenForAdminStartedBackups(): void
    {
        mkdir($this->directory, 0o700);
        $pointers = [];
        foreach (range(1, 8) as $age) {
            $pointers[] = $this->finishedBackup(dechex($age), $age * 3600)[1];
        }

        $this->assertTrue($this->runBackup($this->backup(), $this->configuration('0'))->isFinished());

        // The new backup and the six newest old ones stay.
        foreach (array_slice($pointers, 0, 6) as $kept) {
            $this->assertFileExists($kept);
        }

        $this->assertFileDoesNotExist($pointers[6]);
        $this->assertFileDoesNotExist($pointers[7]);
    }

    public function testBackupsWithoutAPointerAndForeignFilesAreNeverTouched(): void
    {
        mkdir($this->directory, 0o700);
        $cronBackup = $this->touchOld('phpmyfaq-data.2025-01-01-02-00-00.sql', 900_000);
        $notes = $this->touchOld('notes.txt', 900_000);
        $oddPointer = $this->touchOld('readme.name', 900_000);
        [$queueBackup, $queuePointer] = $this->finishedBackup('e', 900_000);

        $this->runBackup($this->backup(), $this->configuration('1'));

        $this->assertFileExists($cronBackup);
        $this->assertFileExists($notes);
        $this->assertFileExists($oddPointer);
        $this->assertFileDoesNotExist($queueBackup);
        $this->assertFileDoesNotExist($queuePointer);
    }

    public function testAPointerNamingAPathOutsideTheDirectoryOnlyLosesThePointer(): void
    {
        mkdir($this->directory, 0o700);
        $outside = tempnam(sys_get_temp_dir(), 'pmf-outside-') . '.sql';
        file_put_contents($outside, 'keep me');
        $pointer = $this->directory . '/' . str_repeat('f', 32) . '.name';
        file_put_contents($pointer, '../' . basename($outside));
        touch($pointer, time() - 3600);
        $symlink = $this->directory . '/phpmyfaq-data.link.sql';
        symlink($outside, $symlink);
        $linkPointer = $this->directory . '/' . str_repeat('9', 32) . '.name';
        file_put_contents($linkPointer, 'phpmyfaq-data.link.sql');
        touch($linkPointer, time() - 7200);

        try {
            $this->runBackup($this->backup(), $this->configuration('1'));

            $this->assertFileDoesNotExist($pointer);
            $this->assertFileDoesNotExist($linkPointer);
            $this->assertSame('keep me', file_get_contents($outside));
        } finally {
            @unlink($symlink);
            unlink($outside);
        }
    }

    public function testAPruningErrorIsLoggedAndDoesNotFailTheJob(): void
    {
        mkdir($this->directory, 0o700);
        [, $oldPointer] = $this->finishedBackup('a', 7200);

        $backup = $this->createStub(Backup::class);
        $backup->method('getBackupTableNames')->willReturn('faqconfig ');
        $backup->method('backupHeader')->willReturn('-- ');
        $backup->method('tableBackupQueries')->willReturn('[faqconfig]');
        $backup->method('createBackup')->willReturn('phpmyfaq-data.new.sql');
        $backup->method('deleteBackupRecord')->willThrowException(new \RuntimeException('database gone'));
        $log = new TestHandler();

        $outcome = $this->runBackup($backup, $this->configuration('1', $log));

        $this->assertTrue($outcome->isFinished());
        $this->assertFileExists($this->directory . '/phpmyfaq-data.new.sql');
        $this->assertFileExists($oldPointer, 'The pointer stays when its backup could not be removed completely.');
        $this->assertTrue($log->hasWarningThatContains('An old backup could not be deleted.'));
    }

    public function testADirectoryThatCannotBeTightenedIsLoggedAndTheBackupStillRuns(): void
    {
        mkdir($this->directory, 0o755);
        chmod($this->directory, 0o755);
        $directory = $this->directory;
        $filesystem = new class($directory) extends Filesystem {
            public function __construct(
                private readonly string $directory,
            ) {
            }

            public function chmod(string|iterable $files, int $mode, int $umask = 0o000, bool $recursive = false): void
            {
                if ($files === $this->directory) {
                    throw new IOException('Operation not permitted');
                }

                parent::chmod($files, $mode, $umask, $recursive);
            }
        };
        $log = new TestHandler();

        $outcome = $this->runBackup($this->backup(), $this->configuration('7', $log), $filesystem);

        $this->assertTrue($outcome->isFinished());
        $this->assertTrue($log->hasWarningThatContains('could not be restricted to its owner'));
    }

    public function testADirectoryWithoutWiderPermissionsIsNotChanged(): void
    {
        mkdir($this->directory, 0o700);
        $filesystem = new class extends Filesystem {
            /** @var list<string> */
            public array $changed = [];

            public function chmod(string|iterable $files, int $mode, int $umask = 0o000, bool $recursive = false): void
            {
                foreach (is_string($files) ? [$files] : $files as $file) {
                    $this->changed[] = (string) $file;
                }

                parent::chmod($files, $mode, $umask, $recursive);
            }
        };

        $this->assertTrue($this->runBackup($this->backup(), null, $filesystem)->isFinished());
        $this->assertNotContains($this->directory, $filesystem->changed);
        $this->assertNotSame([], $filesystem->changed, 'The backup files themselves are still restricted.');
    }

    public function testRejectsForeignMessages(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BackupHandler($this->backup(), $this->directory)->handle(
            new SendMailMessage('user@example.org', 'Subject', 'Body'),
            new JobContext(null, $this->farDeadline()),
        );
    }
}
