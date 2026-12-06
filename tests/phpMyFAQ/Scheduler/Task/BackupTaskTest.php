<?php

namespace phpMyFAQ\Scheduler\Task;

use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\Message\BackupMessage;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Scheduler\TaskResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BackupTask::class)]
#[UsesClass(BackupMessage::class)]
#[UsesClass(DatabaseMessageBus::class)]
#[UsesClass(TaskResult::class)]
class BackupTaskTest extends TestCase
{
    public function testEnqueuesADataBackupOnTheBackupQueue(): void
    {
        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->expects($this->once())
            ->method('enqueue')
            ->with($this->stringContains('BackupMessage'), [], 'backup', null, 0)
            ->willReturn(31);

        $result = new BackupTask(new DatabaseMessageBus($transport))->run();

        $this->assertTrue($result->success);
        $this->assertSame(31, $result->details['jobId']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $result->details['token']);
    }
}
