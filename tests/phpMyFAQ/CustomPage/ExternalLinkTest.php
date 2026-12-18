<?php

declare(strict_types=1);

namespace phpMyFAQ\CustomPage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExternalLink::class)]
final class ExternalLinkTest extends TestCase
{
    public function testAnEmptyUrlIsNoLink(): void
    {
        $this->assertNull(ExternalLink::fromStrings(null, 'Title', 'blank'));
        $this->assertNull(ExternalLink::fromStrings('  ', 'Title', 'blank'));
    }

    public function testAnHttpsLinkKeepsItsParts(): void
    {
        $link = ExternalLink::fromStrings('https://example.org/a?b=1', 'Read more', 'blank');

        $this->assertSame('https://example.org/a?b=1', $link->url);
        $this->assertSame('Read more', $link->title);
        $this->assertSame('blank', $link->target);
    }

    public function testAMissingTitleFallsBackToTheUrl(): void
    {
        $this->assertSame('http://example.org', ExternalLink::fromStrings('http://example.org', '', 'self')->title);
    }

    #[DataProvider('targets')]
    public function testTheTargetIsNormalized(?string $given, string $expected): void
    {
        $this->assertSame($expected, ExternalLink::fromStrings('https://example.org', 't', $given)->target);
    }

    public static function targets(): array
    {
        return [
            'blank' => ['blank', 'blank'],
            'underscore form' => ['_blank', 'blank'],
            'parent' => ['parent', 'parent'],
            'self' => ['self', 'self'],
            'unknown' => ['top', 'self'],
            'missing' => [null, 'self'],
        ];
    }

    #[DataProvider('unsafeUrls')]
    public function testAnUnsafeUrlCannotBecomeALink(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ExternalLink::fromStrings($url, 't', 'blank');
    }

    #[DataProvider('unsafeUrls')]
    public function testTryFromStringsDropsAnUnsafeUrl(string $url): void
    {
        $this->assertNull(ExternalLink::tryFromStrings($url, 't', 'blank'));
    }

    public static function unsafeUrls(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'mixed case javascript' => ['JaVaScRiPt:alert(1)'],
            'data' => ['data:text/html,<script>alert(1)</script>'],
            'protocol relative' => ['//example.org'],
            'relative' => ['index.html'],
            'no host' => ['https://'],
            'control character' => ["https://example.org/\n"],
        ];
    }
}
