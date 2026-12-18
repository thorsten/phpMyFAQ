<?php

namespace phpMyFAQ\Scheduler\Task;

use DateTimeImmutable;
use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Scheduler\TaskResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FailedJobCleanupTask::class)]
#[UsesClass(TaskResult::class)]
class FailedJobCleanupTaskTest extends TestCase
{
    /**
     * @return array<string, array{mixed, int}>
     */
    public static function retentionSettings(): array
    {
        return [
            'configured' => ['14', 14],
            'missing' => [null, 30],
            'zero falls back' => ['0', 30],
            'garbage falls back' => ['soon', 30],
        ];
    }

    #[DataProvider('retentionSettings')]
    public function testDeletesFailuresOlderThanTheRetention(mixed $configured, int $expectedDays): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturn($configured);

        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->expects($this->once())
            ->method('deleteFailedBefore')
            ->with($this->callback(static fn(DateTimeImmutable $cutoff): bool => abs(
                $cutoff->getTimestamp() - (time() - $expectedDays * 86_400),
            ) <= 2))
            ->willReturn(4);

        $result = new FailedJobCleanupTask($configuration, $transport)->run();

        $this->assertTrue($result->success);
        $this->assertSame(4, $result->details['deleted']);
    }
}
