<?php

declare(strict_types=1);

namespace phpMyFAQ\Scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TaskResult::class)]
final class TaskResultTest extends TestCase
{
    public function testASuccessfulResultIsOkAndKeepsItsDetails(): void
    {
        $result = new TaskResult(true, ['deleted' => 3]);

        $this->assertTrue($result->success);
        $this->assertFalse($result->skipped);
        $this->assertSame(['deleted' => 3], $result->details);
        $this->assertSame('ok', $result->status());
    }

    public function testAFailedResultCarriesTheError(): void
    {
        $result = TaskResult::failed('disk full');

        $this->assertFalse($result->success);
        $this->assertSame(['error' => 'disk full'], $result->details);
        $this->assertSame('failed', $result->status());
    }

    public function testASkippedResultIsSkippedEvenWhenSuccessful(): void
    {
        $result = new TaskResult(true, skipped: true);

        $this->assertSame('skipped', $result->status());
        $this->assertSame([], $result->details);
    }
}
