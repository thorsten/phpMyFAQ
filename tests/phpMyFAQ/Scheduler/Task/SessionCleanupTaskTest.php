<?php

namespace phpMyFAQ\Scheduler\Task;

use Monolog\Logger;
use phpMyFAQ\Administration\Backup;
use phpMyFAQ\Administration\Session;
use phpMyFAQ\Configuration;
use phpMyFAQ\Faq\Statistics;
use phpMyFAQ\Scheduler\TaskResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(SessionCleanupTask::class)]
#[UsesClass(TaskResult::class)]
class SessionCleanupTaskTest extends TestCase
{
    public function testCleanupSessionsReturnsFailureWhenDeleteSessionsThrows(): void
    {
        $configuration = $this->createConfigurationStub([
            'session.scheduler.retentionSeconds' => 7200,
        ]);

        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('session cleanup threw an exception'),
                $this->callback(
                    static fn(array $context): bool => isset(
                        $context['message'],
                        $context['trace'],
                        $context['cutoffTimestamp'],
                        $context['retentionSeconds'],
                    ),
                ),
            );
        $logger->expects($this->once())->method('warning');
        $configuration->method('getLogger')->willReturn($logger);

        $session = $this->createStub(Session::class);
        $session->method('deleteSessions')->willThrowException(new RuntimeException('DB gone'));

        $backup = $this->createStub(Backup::class);
        $statistics = $this->createStub(Statistics::class);

        $task = new SessionCleanupTask($configuration, $session);
        $result = $task->run();

        $this->assertFalse($result->success);
        $this->assertArrayHasKey('cutoffTimestamp', $result->details);
        $this->assertSame(7200, $result->details['retentionSeconds']);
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
