<?php

declare(strict_types=1);

namespace phpMyFAQ\Queue;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueueSettings::class)]
#[UsesClass(\phpMyFAQ\Queue\Runner\RunnerMode::class)]
final class QueueSettingsTest extends TestCase
{
    public function testValidAndUnrelatedValuesPass(): void
    {
        $this->assertNull(QueueSettings::findInvalidKey([]));
        $this->assertNull(QueueSettings::findInvalidKey([
            'queue.runner' => 'web-cron',
            'queue.webCronMaxJobs' => '0',
            'queue.reservationTimeout' => 900,
            'main.titleFAQ' => 'anything',
        ]));
    }

    public function testAnUnknownRunnerIsReported(): void
    {
        $this->assertSame('queue.runner', QueueSettings::findInvalidKey(['queue.runner' => 'cron']));
        $this->assertSame('queue.runner', QueueSettings::findInvalidKey(['queue.runner' => ['worker']]));
    }

    public function testNumbersMustBeNonNegativeWholeNumbers(): void
    {
        foreach (['-1', '1.5', 'abc', '', ' 5'] as $invalid) {
            $this->assertSame(
                'queue.stallWarningSeconds',
                QueueSettings::findInvalidKey(['queue.stallWarningSeconds' => $invalid]),
                var_export($invalid, true),
            );
        }
    }
}
