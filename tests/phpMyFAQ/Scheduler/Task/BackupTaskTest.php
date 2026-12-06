<?php

namespace phpMyFAQ\Scheduler\Task;

use Monolog\Logger;
use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Administration\Backup\BackupExportResult;
use phpMyFAQ\Administration\Session;
use phpMyFAQ\Configuration;
use phpMyFAQ\Faq\Statistics;
use phpMyFAQ\Scheduler\TaskResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(BackupTask::class)]
#[UsesClass(BackupExportResult::class)]
#[UsesClass(TaskResult::class)]
class BackupTaskTest extends TestCase
{
    private string $backupDirectory;

    protected function setUp(): void
    {
        $this->backupDirectory = sys_get_temp_dir() . '/pmf-scheduler-backups-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->backupDirectory . '/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->backupDirectory)) {
            rmdir($this->backupDirectory);
        }
    }

    public function testCreateBackupWritesBackupContentToBackupDirectory(): void
    {
        $backup = $this->createStub(Backup::class);
        $backup->method('export')->willReturn(new BackupExportResult('phpmyfaq-data.sql', '-- sql --'));

        $task = new BackupTask($this->createConfigurationStub([]), $backup, $this->backupDirectory);
        $result = $task->run();

        $backupFile = $this->backupDirectory . '/phpmyfaq-data.sql';
        $this->assertTrue($result->success);
        $this->assertSame($backupFile, $result->details['filePath']);
        $this->assertSame('-- sql --', file_get_contents($backupFile));
        $this->assertSame(0o600, fileperms($backupFile) & 0o777);
    }

    public function testCreateBackupReturnsFailureWhenBackupDirectoryIsNotWritable(): void
    {
        file_put_contents($this->backupDirectory, 'not a directory');

        $backup = $this->createStub(Backup::class);
        $backup->method('export')->willReturn(new BackupExportResult('phpmyfaq-data.sql', '-- sql --'));

        $configuration = $this->createConfigurationStub([]);
        $configuration->method('getLogger')->willReturn($this->createStub(Logger::class));

        $task = new BackupTask($configuration, $backup, $this->backupDirectory);
        $result = $task->run();

        unlink($this->backupDirectory);
        $this->assertFalse($result->success);
        $this->assertNull($result->details['fileName']);
    }

    public function testCreateBackupReturnsFailureWhenExportThrows(): void
    {
        $configuration = $this->createConfigurationStub([]);

        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with($this->stringContains('backup creation failed'), $this->arrayHasKey('message'));
        $configuration->method('getLogger')->willReturn($logger);

        $session = $this->createStub(Session::class);
        $statistics = $this->createStub(Statistics::class);
        $backup = $this->createStub(Backup::class);
        $backup->method('export')->willThrowException(new RuntimeException('Cannot export backup'));

        $task = new BackupTask($configuration, $backup, $this->backupDirectory);
        $result = $task->run();

        $this->assertFalse($result->success);
        $this->assertNull($result->details['fileName']);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createConfigurationStub(array $values): Configuration
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnCallback(static fn(string $item): mixed => $values[$item] ?? null);

        return $configuration;
    }
}
