<?php

namespace phpMyFAQ\Scheduler\Task;

use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\QueueStatistics;
use phpMyFAQ\Scheduler\TaskResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BackupTask::class)]
#[UsesClass(BackupMessage::class)]
#[UsesClass(DatabaseMessageBus::class)]
#[UsesClass(QueueStatistics::class)]
#[UsesClass(TaskResult::class)]
class BackupTaskTest extends TestCase
{
    private function configuration(mixed $backupsToKeep): Configuration
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnCallback(static fn(string $key): mixed => $key === 'queue.scheduledBackupsToKeep'
                ? $backupsToKeep
                : null);

        return $configuration;
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function enabledSettings(): array
    {
        return [
            'default' => ['7'],
            'one' => ['1'],
            'missing key' => [null],
        ];
    }

    #[DataProvider('enabledSettings')]
    public function testEnqueuesADataBackupOnTheBackupQueue(mixed $backupsToKeep): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('statistics')->willReturn([new QueueStatistics('mail', 3, 0, null)]);
        $transport
            ->expects($this->once())
            ->method('enqueue')
            ->with($this->stringContains('BackupMessage'), [], 'backup', null, 0)
            ->willReturn(31);

        $result = new BackupTask(
            new DatabaseMessageBus($transport),
            $transport,
            $this->configuration($backupsToKeep),
        )->run();

        $this->assertTrue($result->success);
        $this->assertSame(31, $result->details['jobId']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $result->details['token']);
    }

    public function testZeroBackupsToKeepSwitchesTheScheduledBackupOff(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->expects($this->never())->method('enqueue');

        $result = new BackupTask(new DatabaseMessageBus($transport), $transport, $this->configuration('0'))->run();

        $this->assertSame('skipped', $result->status());
    }

    public function testNothingIsQueuedWhileABackupIsStillPendingOrRunning(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('statistics')->willReturn([new QueueStatistics(BackupMessage::QUEUE, 1, 2, null)]);
        $transport->expects($this->never())->method('enqueue');

        $result = new BackupTask(new DatabaseMessageBus($transport), $transport, $this->configuration('7'))->run();

        $this->assertSame('skipped', $result->status());
    }

    public function testFailedBackupsDoNotBlockTheNextOne(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('statistics')->willReturn([new QueueStatistics(BackupMessage::QUEUE, 0, 2, null)]);
        $transport->expects($this->once())->method('enqueue')->willReturn(5);

        $result = new BackupTask(new DatabaseMessageBus($transport), $transport, $this->configuration('7'))->run();

        $this->assertSame('ok', $result->status());
    }
}
