<?php

declare(strict_types=1);

namespace phpMyFAQ\Widget;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WidgetAnswerHtml::class)]
#[UsesClass(\phpMyFAQ\Filter::class)]
#[UsesClass(WidgetOrigin::class)]
final class WidgetAnswerHtmlTest extends TestCase
{
    private WidgetAnswerHtml $answerHtml;

    protected function setUp(): void
    {
        $this->answerHtml = new WidgetAnswerHtml('https://faq.example.com/support/');
    }

    public function testScriptsAndEventHandlersAreRemoved(): void
    {
        $html = $this->answerHtml->prepare(
            '<p onclick="steal()">Hello</p><script>alert(1)</script><img src="x.png" onerror="alert(2)">',
        );

        $this->assertStringContainsString('<p>Hello</p>', $html);
        $this->assertStringNotContainsString('script', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('onerror', $html);
    }

    public function testFormsAndIframesAreRemoved(): void
    {
        $html = $this->answerHtml->prepare(
            '<form action="/x"><input name="a"></form><iframe src="https://www.youtube.com/embed/x"></iframe><p>Kept</p>',
        );

        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('<input', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringContainsString('<p>Kept</p>', $html);
    }

    public function testRelativeUrlsBecomeAbsoluteUrlsOfTheInstance(): void
    {
        $html = $this->answerHtml->prepare(
            '<img src="content/user/images/a.png" alt="A">'
            . '<img src="/images/b.png" alt="B">'
            . '<a href="index.php?action=faq&amp;id=1">FAQ</a>',
        );

        $this->assertStringContainsString('src="https://faq.example.com/support/content/user/images/a.png"', $html);
        $this->assertStringContainsString('src="https://faq.example.com/images/b.png"', $html);
        $this->assertStringContainsString(
            'href="https://faq.example.com/support/index.php?action=faq&amp;id=1"',
            $html,
        );
    }

    public function testAbsoluteProtocolRelativeAndAnchorUrlsStay(): void
    {
        $html = $this->answerHtml->prepare(
            '<img src="//cdn.example.com/a.png" alt="A">'
            . '<a href="https://other.example.com/x">X</a>'
            . '<a href="mailto:help@example.com">Mail</a>'
            . '<a href="#section">Jump</a>',
        );

        $this->assertStringContainsString('src="//cdn.example.com/a.png"', $html);
        $this->assertStringContainsString('href="https://other.example.com/x"', $html);
        $this->assertStringContainsString('href="mailto:help@example.com"', $html);
        $this->assertStringContainsString('href="#section"', $html);
    }

    public function testJavascriptUrlsAreRemoved(): void
    {
        $html = $this->answerHtml->prepare(
            '<a href="javascript:alert(1)">x</a><img src="javascript:alert(1)"><a href=" JaVaScRiPt:alert(2)">y</a>',
        );

        $this->assertStringNotContainsStringIgnoringCase('javascript:', $html);
    }

    public function testAnEmptyAnswerStaysEmpty(): void
    {
        $this->assertSame('', $this->answerHtml->prepare(''));
    }

    public function testNonAsciiTextSurvives(): void
    {
        $this->assertStringContainsString('Größe – 日本語', $this->answerHtml->prepare('<p>Größe – 日本語</p>'));
    }
}
