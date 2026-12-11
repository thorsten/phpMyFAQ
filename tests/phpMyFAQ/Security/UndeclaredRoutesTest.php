<?php

declare(strict_types=1);

namespace phpMyFAQ\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesFile;
use PHPUnit\Framework\TestCase;

#[CoversClass(UndeclaredRoutes::class)]
#[UsesFile(__DIR__ . '/../../../phpmyfaq/src/phpMyFAQ/Security/undeclared-routes.php')]
final class UndeclaredRoutesTest extends TestCase
{
    public function testEveryEntryIsAControllerMethod(): void
    {
        foreach (UndeclaredRoutes::all() as $entry) {
            self::assertMatchesRegularExpression('/^phpMyFAQ\\\\Controller\\\\[\\\\\w]+::\w+$/', $entry);
        }

        self::assertSame(array_values(array_unique(UndeclaredRoutes::all())), UndeclaredRoutes::all());
    }

    public function testUnknownControllerMethodIsNotContained(): void
    {
        self::assertFalse(UndeclaredRoutes::contains('phpMyFAQ\Controller\NoSuchController::index'));
    }

    public function testEveryListedControllerMethodIsContained(): void
    {
        self::assertSame(
            UndeclaredRoutes::all(),
            array_values(array_filter(UndeclaredRoutes::all(), UndeclaredRoutes::contains(...))),
        );
    }
}
