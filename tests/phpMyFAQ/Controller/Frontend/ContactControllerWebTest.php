<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Frontend;

use phpMyFAQ\Functional\ControllerWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(ContactController::class)]
#[UsesNamespace('phpMyFAQ')]
final class ContactControllerWebTest extends ControllerWebTestCase
{
    public function testContactPageRenders(): void
    {
        $this->overrideConfigurationValues(['main.enableUserTracking' => false]);

        $response = $this->requestPublic('GET', '/contact.html');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('Contact', $response);
    }

    public function testContactPageFormatsPlainTextContactInformationWithLineBreaks(): void
    {
        $this->getConfiguration()->getAll();
        $this->overrideConfigurationValues([
            'main.enableUserTracking' => false,
            'main.contactInformation' => "Line one\nLine two",
            'layout.contactInformationHTML' => false,
        ]);

        $response = $this->requestPublic('GET', '/contact.html');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('Line one<br />', $response);
        self::assertResponseContains('Line two', $response);
    }

    public function testContactPageRendersHtmlContactInformationWhenEnabled(): void
    {
        $this->getConfiguration()->getAll();
        $this->overrideConfigurationValues([
            'main.enableUserTracking' => false,
            'main.contactInformation' => '&lt;strong&gt;HTML contact&lt;/strong&gt;',
            'layout.contactInformationHTML' => true,
        ]);

        $response = $this->requestPublic('GET', '/contact.html');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('<strong>HTML contact</strong>', $response);
    }

    public function testContactPageKeepsEncodedHtmlEscapedWhenHtmlModeIsDisabled(): void
    {
        $this->getConfiguration()->getAll();
        $this->overrideConfigurationValues([
            'main.enableUserTracking' => false,
            'main.contactInformation' => '&lt;strong&gt;Escaped contact&lt;/strong&gt;',
            'layout.contactInformationHTML' => false,
        ]);

        $response = $this->requestPublic('GET', '/contact.html');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('&lt;strong&gt;Escaped contact&lt;/strong&gt;', $response);
    }

    public function testContactPageRemovesScriptFromHtmlContactInformation(): void
    {
        $this->getConfiguration()->getAll();
        $this->overrideConfigurationValues([
            'main.enableUserTracking' => false,
            'main.contactInformation' =>
                '&lt;strong&gt;Safe&lt;/strong&gt;&lt;script&gt;alert(document.domain)&lt;/script&gt;'
                . '&lt;img src=x onerror=&quot;alert(1)&quot;&gt;'
                . '&lt;a href=&quot;javascript:alert(1)&quot;&gt;x&lt;/a&gt;',
            'layout.contactInformationHTML' => true,
        ]);

        $response = $this->requestPublic('GET', '/contact.html');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('<strong>Safe</strong>', $response);
        self::assertStringNotContainsString('alert(document.domain)', (string) $response->getContent());
        self::assertStringNotContainsString('onerror', (string) $response->getContent());
        self::assertStringNotContainsString('javascript:alert', (string) $response->getContent());
    }

    public function testContactPageEscapesRawHtmlWhenHtmlModeIsDisabled(): void
    {
        $this->getConfiguration()->getAll();
        $this->overrideConfigurationValues([
            'main.enableUserTracking' => false,
            'main.contactInformation' => '<script>alert(document.domain)</script>',
            'layout.contactInformationHTML' => false,
        ]);

        $response = $this->requestPublic('GET', '/contact.html');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('&lt;script&gt;alert(document.domain)&lt;/script&gt;', $response);
        self::assertStringNotContainsString('<script>alert(document.domain)', (string) $response->getContent());
    }
}
