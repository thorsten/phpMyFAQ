<?php

declare(strict_types=1);

namespace phpMyFAQ\Controller\Administration\Api;

use phpMyFAQ\Functional\ControllerWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

/**
 * Runs a successful request of a route with #[ChecksObject] through the kernel, so that
 * ObjectCheckListener judges it: a route that answers without asking the voter fails here
 * with HTTP 500 instead of passing silently. The route only reads, so the test writes nothing.
 */
#[CoversClass(CategoryController::class)]
#[UsesNamespace('phpMyFAQ')]
#[UsesClass(AbstractAdministrationApiController::class)]
final class CategoryControllerWebTest extends ControllerWebTestCase
{
    public function testAnAdministratorReadsTheTranslationsOfACategoryThroughTheKernel(): void
    {
        $response = $this->requestWithContext(
            'admin-api',
            'GET',
            '/category/translations/1',
            [],
            ['HTTP_ACCEPT' => 'application/json'],
            null,
            true,
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }
}
