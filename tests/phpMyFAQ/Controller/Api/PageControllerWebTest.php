<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Api;

use phpMyFAQ\Functional\ControllerWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

#[CoversClass(PageController::class)]
#[UsesNamespace('phpMyFAQ')]
#[UsesClass(AbstractApiController::class)]
#[UsesClass(PaginatedResponseOptions::class)]
final class PageControllerWebTest extends ControllerWebTestCase
{
    public function testTheDeprecatedNewsEndpointAnswersWithTheDeprecationHeader(): void
    {
        $this->overrideConfigurationValues(['api.enableAccess' => true], 'api');

        $response = $this->requestApi('GET', '/v4.0/news');

        self::assertResponseIsSuccessful($response);
        self::assertSame('true', $response->headers->get('Deprecation'));
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertJson((string) $response->getContent());
    }

    public function testThePagesEndpointAnswersWithoutTheDeprecationHeader(): void
    {
        $this->overrideConfigurationValues(['api.enableAccess' => true], 'api');

        $response = $this->requestApi('GET', '/v4.0/pages');

        self::assertResponseIsSuccessful($response);
        self::assertFalse($response->headers->has('Deprecation'));
    }
}
