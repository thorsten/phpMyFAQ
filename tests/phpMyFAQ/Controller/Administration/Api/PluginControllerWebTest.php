<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Functional\ControllerWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(PluginController::class)]
#[UsesNamespace('phpMyFAQ')]
#[UsesClass(AbstractAdministrationApiController::class)]
final class PluginControllerWebTest extends ControllerWebTestCase
{
    public function testATransitionWithoutCsrfTokenChangesNothing(): void
    {
        $response = $this->requestAdminApi('POST', '/plugin/install', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertContains($response->getStatusCode(), [401, 403]);
        self::assertJson((string) $response->getContent());
    }

    public function testTheTransitionRouteAcceptsPostOnly(): void
    {
        $response = $this->requestAdminApi('GET', '/plugin/install', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertSame(405, $response->getStatusCode());
    }

    public function testAnUnknownTransitionHasNoRoute(): void
    {
        $response = $this->requestAdminApi('POST', '/plugin/explode', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testTheSettingsRouteAcceptsPostOnly(): void
    {
        $response = $this->requestAdminApi('GET', '/plugin/settings', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertSame(405, $response->getStatusCode());
    }
}
