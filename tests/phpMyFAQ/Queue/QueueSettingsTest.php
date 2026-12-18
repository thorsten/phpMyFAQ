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

    public function testTheNumberOfScheduledBackupsIsANonNegativeWholeNumber(): void
    {
        $this->assertNull(QueueSettings::findInvalidKey(['queue.scheduledBackupsToKeep' => '0']));
        $this->assertNull(QueueSettings::findInvalidKey(['queue.scheduledBackupsToKeep' => '14']));
        foreach (['-1', 'many', '1.5'] as $invalid) {
            $this->assertSame(
                'queue.scheduledBackupsToKeep',
                QueueSettings::findInvalidKey(['queue.scheduledBackupsToKeep' => $invalid]),
            );
        }
    }

    public function testTheReservationTimeoutMustBeAtLeastOneMinute(): void
    {
        foreach (['0', '59', 30] as $tooShort) {
            $this->assertSame(
                'queue.reservationTimeout',
                QueueSettings::findInvalidKey(['queue.reservationTimeout' => $tooShort]),
                var_export($tooShort, true),
            );
        }

        $this->assertNull(QueueSettings::findInvalidKey(['queue.reservationTimeout' => '60']));
    }

    public function testTheWebCronRunTimeIsAtMostFiveMinutes(): void
    {
        $this->assertSame(
            'queue.webCronMaxSeconds',
            QueueSettings::findInvalidKey(['queue.webCronMaxSeconds' => '301']),
        );
        $this->assertNull(QueueSettings::findInvalidKey(['queue.webCronMaxSeconds' => '300']));
        $this->assertNull(QueueSettings::findInvalidKey(['queue.webCronMaxSeconds' => '0']));
    }
}
