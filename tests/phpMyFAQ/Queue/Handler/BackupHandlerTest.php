<?php

namespace phpMyFAQ\Queue\Handler;

use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Enums\BackupType;
use phpMyFAQ\Queue\JobContext;
use phpMyFAQ\Queue\JobOutcome;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Message\SendMailMessage;
use phpMyFAQ\Queue\RetryPolicy;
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

    public function testRejectsForeignMessages(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new BackupHandler($this->backup(), $this->directory)->handle(
            new SendMailMessage('user@example.org', 'Subject', 'Body'),
            new JobContext(null, $this->farDeadline()),
        );
    }
}
