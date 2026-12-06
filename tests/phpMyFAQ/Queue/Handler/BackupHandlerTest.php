<?php

namespace phpMyFAQ\Queue\Handler;

use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Queue\JobContext;
use phpMyFAQ\Queue\JobOutcome;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Message\SendMailMessage;
use phpMyFAQ\Queue\RetryPolicy;
use Symfony\Component\Filesystem\Exception\IOException;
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
        $backup->method('getBackupTableNames')->willReturn('faqconfig faqdata faqnews ');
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
            '-- faqconfig faqdata faqnews [faqconfig][faqdata][faqnews]',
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
            '-- faqconfig faqdata faqnews [faqconfig][faqdata][faqnews]',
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
            '-- faqconfig faqdata faqnews [faqconfig][faqdata][faqnews]',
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

    public function testRejectsForeignMessages(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BackupHandler($this->backup(), $this->directory)->handle(
            new SendMailMessage('user@example.org', 'Subject', 'Body'),
            new JobContext(null, $this->farDeadline()),
        );
    }
}
