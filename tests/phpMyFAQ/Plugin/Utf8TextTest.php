<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Utf8Text::class)]
final class Utf8TextTest extends TestCase
{
    public function testShortTextStaysAsItIs(): void
    {
        $this->assertSame("Gr\u{00FC}\u{00DF}e", Utf8Text::cut("Gr\u{00FC}\u{00DF}e", 255));
    }

    public function testTheCutNeverSplitsACharacter(): void
    {
        $this->assertSame(str_repeat('x', 253), Utf8Text::cut(str_repeat('x', 253) . "\u{1F600}tail", 255));
        $this->assertSame(str_repeat('x', 253) . "\u{1F600}", Utf8Text::cut(str_repeat('x', 253) . "\u{1F600}tail", 257));
    }

    public function testInvalidBytesBecomeTheReplacementCharacter(): void
    {
        $this->assertSame("Broken \u{FFFD}\u{FFFD} file", Utf8Text::cut("Broken \xff\xfe file", 255));
    }

    public function testTheSubstituteCharacterOfTheProcessIsRestored(): void
    {
        $previous = mb_substitute_character();

        Utf8Text::cut("\xff", 10);

        $this->assertSame($previous, mb_substitute_character());
    }
}
