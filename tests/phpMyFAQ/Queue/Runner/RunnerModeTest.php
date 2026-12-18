<?php

namespace phpMyFAQ\Queue\Runner;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RunnerMode::class)]
class RunnerModeTest extends TestCase
{
    /**
     * @return array<string, array{mixed, RunnerMode}>
     */
    public static function values(): array
    {
        return [
            'in-request' => ['in-request', RunnerMode::InRequest],
            'web-cron' => ['web-cron', RunnerMode::WebCron],
            'worker' => ['worker', RunnerMode::Worker],
            'missing key' => [null, RunnerMode::InRequest],
            'unknown value' => ['carrier-pigeon', RunnerMode::InRequest],
            'wrong type' => [true, RunnerMode::InRequest],
        ];
    }

    #[DataProvider('values')]
    public function testFromConfiguration(mixed $value, RunnerMode $expected): void
    {
        $this->assertSame($expected, RunnerMode::fromConfiguration($value));
    }
}
