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

    /** @return array<string, array{string, string}> */
    public static function ipv6Origins(): array
    {
        return [
            'expanded loopback' => ['http://[0:0:0:0:0:0:0:1]:8080', 'http://[::1]:8080'],
            'compressed loopback' => ['http://[::1]:8080', 'http://[::1]:8080'],
            'upper case and leading zeros' => ['https://[2001:0DB8:0000:0000:0001:0000:0000:0001]', 'https://[2001:db8::1:0:0:1]'],
            'first of two equal runs' => ['https://[1:0:0:2:0:0:3:4]', 'https://[1::2:0:0:3:4]'],
            'a single zero piece stays' => ['https://[1:0:3:4:5:6:7:8]', 'https://[1:0:3:4:5:6:7:8]'],
            'IPv4-mapped as hex pieces' => ['http://[::ffff:1.2.3.4]', 'http://[::ffff:102:304]'],
        ];
    }

    /**
     * Browsers serialise an IPv6 host in its shortest form; every spelling has to match it.
     */
    #[DataProvider('ipv6Origins')]
    public function testIpv6HostsAreSerialisedLikeBrowsersDo(string $input, string $expected): void
    {
        $this->assertSame($expected, WidgetOrigin::fromString($input)->toString());
        $this->assertSame($expected, WidgetOrigin::ofUrl($input . '/path')->toString());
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
            'invalid IPv6 address' => ['http://[zz::1]'],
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
