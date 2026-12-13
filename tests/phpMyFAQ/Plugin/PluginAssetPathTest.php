<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginAssetPath::class)]
final class PluginAssetPathTest extends TestCase
{
    public function testThePathPointsAtTheAssetRoute(): void
    {
        self::assertSame(
            'plugin/reading-time/assets/assets/css/style.css',
            PluginAssetPath::of('reading-time', 'assets/css/style.css'),
        );
    }

    public function testEachSegmentIsUrlEncoded(): void
    {
        self::assertSame('plugin/x/assets/my%20dir/a%23b.js', PluginAssetPath::of('x', 'my dir/a#b.js'));
    }

    public function testALeadingSlashOfTheFileIsDropped(): void
    {
        self::assertSame('plugin/x/assets/app.js', PluginAssetPath::of('x', '/app.js'));
    }
}
