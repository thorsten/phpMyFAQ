<?php

namespace phpMyFAQ\Queue\Runner;

use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(RunState::class)]
#[UsesNamespace('phpMyFAQ')]
class RunStateTest extends TestCase
{
    use TestDatabaseTrait;

    public function testNoRunHasBeenRecordedOnAFreshInstallation(): void
    {
        $state = new RunState($this->createTestConfiguration());

        $this->assertNull($state->lastRunAt());
        $this->assertNull($state->lastRunBy());
        $this->assertNull($state->secondsSinceLastRun());
        $this->assertFalse($state->hasRecentRunBy(RunnerType::Worker, RunnerType::WebCron));
    }

    public function testRecordStoresTimeAndRunner(): void
    {
        $configuration = $this->createTestConfiguration();
        new RunState($configuration, static fn(): int => 1_800_000_000)->record(RunnerType::WebCron);

        $later = new RunState($configuration, static fn(): int => 1_800_000_090);

        $this->assertSame(1_800_000_000, $later->lastRunAt());
        $this->assertSame(RunnerType::WebCron, $later->lastRunBy());
        $this->assertSame(90, $later->secondsSinceLastRun());
        $this->assertTrue($later->hasRecentRunBy(RunnerType::Worker, RunnerType::WebCron));
        $this->assertFalse($later->hasRecentRunBy(RunnerType::Worker));
    }

    public function testARunOlderThanTenMinutesIsNotRecent(): void
    {
        $configuration = $this->createTestConfiguration();
        new RunState($configuration, static fn(): int => 1_800_000_000)->record(RunnerType::Worker);

        $later = new RunState($configuration, static fn(): int => 1_800_000_601);

        $this->assertFalse($later->hasRecentRunBy(RunnerType::Worker));
    }

    public function testARunExactlyTenMinutesAgoIsStillRecent(): void
    {
        $configuration = $this->createTestConfiguration();
        new RunState($configuration, static fn(): int => 1_800_000_000)->record(RunnerType::Worker);

        $later = new RunState($configuration, static fn(): int => 1_800_000_600);

        $this->assertTrue($later->hasRecentRunBy(RunnerType::Worker));
    }
}
