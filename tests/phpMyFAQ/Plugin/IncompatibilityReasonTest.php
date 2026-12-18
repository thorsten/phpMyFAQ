<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IncompatibilityReason::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(VersionConstraint::class)]
#[UsesClass(PluginCapability::class)]
#[UsesClass(Utf8Text::class)]
final class IncompatibilityReasonTest extends TestCase
{
    private function manifest(string $range): PluginManifest
    {
        return PluginManifest::fromArray([
            'name' => 'ReadingTime',
            'version' => '2.0.0',
            'description' => 'Shows the estimated reading time of an FAQ.',
            'author' => 'phpMyFAQ Team',
            'phpmyfaq' => $range,
            'entry' => 'phpMyFAQ\\Plugin\\ReadingTime\\ReadingTimePlugin',
            'capabilities' => [],
            'files' => ['ReadingTimePlugin.php' => 'sha256:' . str_repeat('a', 64)],
        ], sys_get_temp_dir() . '/ReadingTime');
    }

    public function testNamesTheSupportedRangeAndTheRunningVersion(): void
    {
        $this->assertSame('Requires phpMyFAQ >=4.3 <5.0; this installation runs 5.0.0.', IncompatibilityReason::of(
            $this->manifest('>=4.3 <5.0'),
            '5.0.0',
        ));
    }

    public function testRecognisesTheReasonForTheSameVersionOnly(): void
    {
        $reason = IncompatibilityReason::of($this->manifest('<5.0'), '5.0.0');

        $this->assertTrue(IncompatibilityReason::isFor($reason, '5.0.0'));
        $this->assertFalse(IncompatibilityReason::isFor($reason, '5.0.1'));
        $this->assertFalse(IncompatibilityReason::isFor($reason, '0.0'));
    }

    public function testDoesNotRecogniseOtherReasons(): void
    {
        $this->assertFalse(IncompatibilityReason::isFor('', '5.0.0'));
        $this->assertFalse(IncompatibilityReason::isFor('Switched off by hand.', '5.0.0'));
        $this->assertFalse(IncompatibilityReason::isFor(
            'Failed to load 3 times in a row: Requires phpMyFAQ <5.0; this installation runs 5.0.0.',
            '5.0.0',
        ));
    }

    public function testTheReasonOfTheLongestRangeStillFitsTheStoredReason(): void
    {
        // The longest range, and a phpMyFAQ version as long as the longest plugin version
        $manifest = $this->manifest(str_repeat('>=4.3 ', 21) . '<5');
        $version = '1.0.0-' . str_repeat('a', PluginManifest::VERSION_MAX_LENGTH - 6);

        $stored = Utf8Text::cut(IncompatibilityReason::of($manifest, $version), 255);

        $this->assertSame(PluginManifest::RANGE_MAX_LENGTH, strlen($manifest->phpMyFaqRange));
        $this->assertTrue(IncompatibilityReason::isFor($stored, $version));
    }
}
