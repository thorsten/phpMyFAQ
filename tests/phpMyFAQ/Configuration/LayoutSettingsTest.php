<?php

declare(strict_types=1);

namespace phpMyFAQ\Configuration;

use phpMyFAQ\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LayoutSettingsTest extends TestCase
{
    private function layoutSettings(mixed $customCss): LayoutSettings
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['layout.customCss', $customCss],
            ]);

        return new LayoutSettings($configuration);
    }

    public function testGetCustomCssKeepsPlainCss(): void
    {
        $css = 'body { color: red; }';
        $this->assertSame($css, $this->layoutSettings($css)->getCustomCss());
    }

    public function testGetCustomCssKeepsChildCombinator(): void
    {
        $css = '.parent > .child { margin: 0; }';
        $this->assertSame($css, $this->layoutSettings($css)->getCustomCss());
    }

    public function testGetCustomCssCastsNullToEmptyString(): void
    {
        $this->assertSame('', $this->layoutSettings(null)->getCustomCss());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function xssPayloadProvider(): iterable
    {
        yield 'style breakout script' => ['</style><script>alert(document.domain)</script><style>'];
        yield 'uppercase style breakout' => ['</STYLE><SCRIPT>alert(1)</SCRIPT><STYLE>'];
        yield 'bare script tag' => ['<script>alert(1)</script>'];
        yield 'img onerror' => ['<img src=x onerror=alert(1)>'];
    }

    #[DataProvider('xssPayloadProvider')]
    public function testGetCustomCssStripsHtmlTags(string $payload): void
    {
        $result = $this->layoutSettings($payload)->getCustomCss();

        $this->assertStringNotContainsStringIgnoringCase('<script', $result);
        $this->assertStringNotContainsStringIgnoringCase('</style>', $result);
        $this->assertStringNotContainsString('<', $result);
    }

    private function contactSettings(mixed $contactInformation, mixed $htmlEnabled): LayoutSettings
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration
            ->method('get')
            ->willReturnMap([
                ['main.contactInformation', $contactInformation],
                ['layout.contactInformationHTML', $htmlEnabled],
            ]);

        return new LayoutSettings($configuration);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function contactXssPayloadProvider(): iterable
    {
        yield 'raw script' => ['<script>alert(document.domain)</script>'];
        yield 'escaped script' => ['&lt;script&gt;alert(document.domain)&lt;/script&gt;'];
        yield 'raw img onerror' => ['<img src=x onerror="fetch(\'//c.oast.example/\')">'];
        yield 'escaped img onerror' => [
            '&lt;img src=x onerror=&quot;fetch(&#039;//c.oast.example/&#039;)&quot;&gt;',
        ];
        yield 'raw javascript link' => ['<a href="javascript:alert(1)">x</a>'];
        yield 'escaped javascript link' => ['&lt;a href=&quot;javascript:alert(1)&quot;&gt;x&lt;/a&gt;'];
        yield 'double escaped script' => ['&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;'];
    }

    #[DataProvider('contactXssPayloadProvider')]
    public function testGetContactInformationWithHtmlRemovesScript(string $payload): void
    {
        $result = $this->contactSettings($payload, true)->getContactInformation();

        $this->assertStringNotContainsStringIgnoringCase('<script', $result);
        $this->assertDoesNotMatchRegularExpression('/<[^>]*\bon\w+\s*=/i', $result);
        $this->assertDoesNotMatchRegularExpression('/<[^>]*javascript:/i', $result);
    }

    #[DataProvider('contactXssPayloadProvider')]
    public function testGetContactInformationWithoutHtmlEscapesMarkup(string $payload): void
    {
        $result = $this->contactSettings($payload, false)->getContactInformation();

        $this->assertStringNotContainsString('<', str_replace('<br />', '', $result));
    }

    public function testGetContactInformationWithHtmlKeepsSafeMarkup(): void
    {
        $html = '<p>Call <strong>us</strong> or <a href="https://example.com/imprint">read more</a></p>';

        $this->assertSame($html, $this->contactSettings($html, true)->getContactInformation());
    }

    public function testGetContactInformationWithHtmlKeepsEscapedSafeMarkup(): void
    {
        $this->assertSame(
            '<p>Call <strong>us</strong></p>',
            $this->contactSettings('&lt;p&gt;Call &lt;strong&gt;us&lt;/strong&gt;&lt;/p&gt;', 'true')
                ->getContactInformation(),
        );
    }

    public function testGetContactInformationWithoutHtmlConvertsNewlines(): void
    {
        $this->assertSame(
            "Example Ltd &amp; Co<br />\n1 Main Street",
            $this->contactSettings("Example Ltd & Co\n1 Main Street", false)->getContactInformation(),
        );
    }

    public function testGetContactInformationWithoutHtmlDoesNotDoubleEncode(): void
    {
        $this->assertSame(
            'Example Ltd &amp; Co',
            $this->contactSettings('Example Ltd &amp; Co', false)->getContactInformation(),
        );
    }

    public function testGetContactInformationCastsNullToEmptyString(): void
    {
        $this->assertSame('', $this->contactSettings(null, false)->getContactInformation());
        $this->assertSame('', $this->contactSettings(null, true)->getContactInformation());
    }
}
