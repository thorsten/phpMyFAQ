<?php

namespace phpMyFAQ\Queue;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JobOutcome::class)]
#[CoversClass(JobContext::class)]
class JobOutcomeTest extends TestCase
{
    public function testFinished(): void
    {
        $outcome = JobOutcome::finished();

        $this->assertTrue($outcome->isFinished());
        $this->assertSame(['status' => 'finished', 'done' => 0, 'total' => 0], $outcome->toArray());
    }

    public function testContinueCarriesCursorAndProgress(): void
    {
        $outcome = JobOutcome::continue('7', 7, 20);

        $this->assertFalse($outcome->isFinished());
        $this->assertSame('7', $outcome->cursor);
        $this->assertSame(['status' => 'continue', 'done' => 7, 'total' => 20], $outcome->toArray());
    }

    public function testContinueRejectsImpossibleProgress(): void
    {
        $this->expectException(InvalidArgumentException::class);

        JobOutcome::continue('7', 21, 20);
    }

    public function testTimeLeftNeverGoesNegative(): void
    {
        $context = new JobContext(cursor: null, deadline: microtime(true) - 5);

        $this->assertSame(0.0, $context->timeLeft());
    }

    public function testRetryAndFailedCarryOnlyTheirStatus(): void
    {
        $retry = JobOutcome::retry();
        $failed = JobOutcome::failed();

        $this->assertFalse($retry->isFinished());
        $this->assertSame(['status' => 'retry', 'done' => 0, 'total' => 0], $retry->toArray());
        $this->assertNull($retry->cursor);
        $this->assertFalse($failed->isFinished());
        $this->assertSame(['status' => 'failed', 'done' => 0, 'total' => 0], $failed->toArray());
    }
}
