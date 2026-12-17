<?php

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(WidgetOrigin::class)]
final class WidgetOriginTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function validOrigins(): array
    {
        return [
            'plain https' => ['https://shop.example.com', 'https://shop.example.com'],
            'trailing slash' => ['https://shop.example.com/', 'https://shop.example.com'],
            'upper case' => ['HTTPS://Shop.Example.COM', 'https://shop.example.com'],
            'default https port' => ['https://shop.example.com:443', 'https://shop.example.com'],
            'default http port' => ['http://shop.example.com:80', 'http://shop.example.com'],
            'custom port' => ['http://localhost:8080', 'http://localhost:8080'],
            'surrounding blanks' => ['  https://shop.example.com  ', 'https://shop.example.com'],
            'punycode host' => ['https://xn--bcher-kva.example', 'https://xn--bcher-kva.example'],
        ];
    }

    #[DataProvider('validOrigins')]
    public function testFromStringNormalises(string $input, string $expected): void
    {
        $this->assertSame($expected, WidgetOrigin::fromString($input)->toString());
    }

    /** @return array<string, array{string}> */
    public static function invalidOrigins(): array
    {
        return [
            'empty' => [''],
            'no scheme' => ['shop.example.com'],
            'other scheme' => ['ftp://shop.example.com'],
            'javascript' => ['javascript://shop.example.com'],
            'path' => ['https://shop.example.com/shop'],
            'query' => ['https://shop.example.com?a=b'],
            'fragment' => ['https://shop.example.com#top'],
            'credentials' => ['https://user:secret@shop.example.com'],
            'wildcard' => ['https://*.example.com'],
            'null origin' => ['null'],
            'two origins' => ['https://a.example.com https://b.example.com'],
            'non-ASCII host, browsers send it as punycode' => ['https://bücher.example'],
        ];
    }

    #[DataProvider('invalidOrigins')]
    public function testFromStringRejects(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        WidgetOrigin::fromString($input);
    }

    public function testOfUrlIgnoresPathAndQuery(): void
    {
        $this->assertSame(
            'https://faq.example.com',
            WidgetOrigin::ofUrl('https://faq.example.com/support/index.php?a=b')->toString(),
        );
    }

    public function testOfUrlRejectsARelativeUrl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WidgetOrigin::ofUrl('/support/');
    }

    public function testEqualsComparesTheNormalisedForm(): void
    {
        $this->assertTrue(
            WidgetOrigin::fromString('https://Shop.Example.com:443')->equals(
                WidgetOrigin::fromString('https://shop.example.com'),
            ),
        );
        $this->assertFalse(
            WidgetOrigin::fromString('http://shop.example.com')->equals(
                WidgetOrigin::fromString('https://shop.example.com'),
            ),
        );
    }
}
