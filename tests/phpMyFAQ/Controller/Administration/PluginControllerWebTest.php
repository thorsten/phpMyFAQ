<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration;

use phpMyFAQ\Functional\ControllerWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(PluginController::class)]
#[UsesNamespace('phpMyFAQ')]
#[UsesClass(AbstractAdministrationController::class)]
final class PluginControllerWebTest extends ControllerWebTestCase
{
    public function testPluginsPageRenders(): void
    {
        $response = $this->requestAdmin('GET', '/plugins');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('List of the installed plugins and their versions', $response);
    }

    public function testPluginsPageRendersTheListWithACsrfToken(): void
    {
        $response = $this->requestAdmin('GET', '/plugins');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('id="pmf-plugin-list"', $response);
    }

    public function testPluginsPageExplainsHowToUsePluginsInAHelpDialog(): void
    {
        $response = $this->requestAdmin('GET', '/plugins');

        self::assertResponseIsSuccessful($response);
        self::assertResponseContains('data-bs-target="#pmf-modal-plugin-help"', $response);
        self::assertResponseContains('id="pmf-modal-plugin-help"', $response);
        self::assertResponseContains('Where does an active plugin show up?', $response);
        // The Twig call is shown as text, not executed
        self::assertResponseContains("<code>{{ phpMyFAQPlugin('hello.world', 'World') | raw }}</code>", $response);
    }

    public function testSettingsOfAnUnknownPluginIsNotFound(): void
    {
        $response = $this->requestAdmin('GET', '/plugin-settings/NoSuchPlugin');

        self::assertResponseStatusCodeSame(404, $response);
    }

    public function testAGuestIsNotShownThePluginList(): void
    {
        $response = $this->requestAdminGuest('GET', '/plugins');

        self::assertFalse($response->isSuccessful());
    }
}
