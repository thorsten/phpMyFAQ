<?php

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllowedOrigins::class)]
#[UsesClass(WidgetOrigin::class)]
final class AllowedOriginsTest extends TestCase
{
    public function testContainsAnOriginOfTheList(): void
    {
        $allowed = AllowedOrigins::fromStoredValue("https://shop.example.com\r\n\r\nhttp://localhost:8080\n");

        $this->assertTrue($allowed->contains(WidgetOrigin::fromString('https://Shop.Example.com:443')));
        $this->assertTrue($allowed->contains(WidgetOrigin::fromString('http://localhost:8080')));
        $this->assertFalse($allowed->contains(WidgetOrigin::fromString('https://evil.example.com')));
    }

    public function testAnEmptyValueAllowsNothing(): void
    {
        $this->assertFalse(
            AllowedOrigins::fromStoredValue('')->contains(WidgetOrigin::fromString('https://shop.example.com')),
        );
    }

    public function testStoredInvalidLinesAreSkippedInsteadOfFailing(): void
    {
        $allowed = AllowedOrigins::fromStoredValue("https://*.example.com\nhttps://shop.example.com");

        $this->assertTrue($allowed->contains(WidgetOrigin::fromString('https://shop.example.com')));
    }

    public function testFirstInvalidLineNamesTheLine(): void
    {
        $this->assertSame(
            'https://shop.example.com/path',
            AllowedOrigins::firstInvalidLine("https://ok.example.com\n https://shop.example.com/path \nnonsense"),
        );
    }

    public function testFirstInvalidLineIsNullForAValidOrEmptyList(): void
    {
        $this->assertNull(AllowedOrigins::firstInvalidLine("https://ok.example.com\n\n"));
        $this->assertNull(AllowedOrigins::firstInvalidLine(''));
    }
}
