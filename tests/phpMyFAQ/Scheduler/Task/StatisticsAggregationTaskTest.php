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

#[CoversClass(StatisticsAggregationTask::class)]
#[UsesClass(TaskResult::class)]
class StatisticsAggregationTaskTest extends TestCase
{
    public function testAggregateStatisticsReturnsFailureWhenExceptionThrown(): void
    {
        $configuration = $this->createConfigurationStub([]);

        $logger = $this->createMock(Logger::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with($this->stringContains('statistics aggregation failed'), $this->arrayHasKey('message'));
        $configuration->method('getLogger')->willReturn($logger);

        $session = $this->createStub(Session::class);
        $backup = $this->createStub(Backup::class);
        $statistics = $this->createStub(Statistics::class);
        $statistics->method('totalFaqs')->willThrowException(new RuntimeException('Query failed'));

        $task = new StatisticsAggregationTask($configuration, $session, $statistics);
        $result = $task->run();

        $this->assertFalse($result->success);
        $this->assertArrayHasKey('generatedAt', $result->details);
        $this->assertNull($result->details['totalFaqs']);
        $this->assertNull($result->details['totalSessions']);
        $this->assertSame('Query failed', $result->details['error']);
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
