<?php

namespace phpMyFAQ\Queue;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RunBudget::class)]
class RunBudgetTest extends TestCase
{
    public function testUnlimitedHasNoLimitsAndAllQueues(): void
    {
        $budget = RunBudget::unlimited();

        $this->assertSame(0, $budget->maxJobs);
        $this->assertSame(0, $budget->maxSeconds);
        $this->assertSame([], $budget->queues);
    }

    public function testRejectsNegativeLimits(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RunBudget(maxJobs: -1);
    }

    public function testRejectsEmptyQueueNames(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RunBudget(queues: ['mail', '']);
    }
}
