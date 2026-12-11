<?php

declare(strict_types=1);

namespace phpMyFAQ\Security;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Deny by default: every routed controller method says who may call it. A new route without an
 * access attribute fails here; so does a new open or login-only route that nobody added to the
 * reviewed lists next to this file.
 */
#[CoversClass(AccessRequirement::class)]
#[UsesClass(InvalidAccessDeclaration::class)]
#[UsesClass(UndeclaredRoutes::class)]
#[UsesNamespace('phpMyFAQ\Security\Attribute')]
final class RouteAccessDeclarationTest extends TestCase
{
    public function testEveryRoutedMethodDeclaresItsAccessRequirement(): void
    {
        $undeclared = array_values(array_filter(
            self::routedControllerMethods(),
            static fn(string $controllerMethod): bool => (
                self::modeOf($controllerMethod) === null
                && !UndeclaredRoutes::contains($controllerMethod)
            ),
        ));

        self::assertSame(
            [],
            $undeclared,
            sprintf(
                'These routed controller methods declare no valid access requirement. Add #[IsGranted], '
                . "#[IsGrantedAny], #[Authenticated] or #[PublicAccess] from phpMyFAQ\\Security\\Attribute:\n%s",
                self::asPhpList($undeclared),
            ),
        );
    }

    public function testAllowlistedMethodsHaveNoDeclaration(): void
    {
        $declared = array_values(array_filter(UndeclaredRoutes::all(), static fn(
            string $controllerMethod,
        ): bool => self::isDeclared($controllerMethod)));

        self::assertSame(
            [],
            $declared,
            sprintf(
                'These controller methods carry an access attribute and are still listed in '
                . "phpmyfaq/src/phpMyFAQ/Security/UndeclaredRoutes.php. Remove them from the list:\n%s",
                self::asPhpList($declared),
            ),
        );
    }

    public function testAllowlistNamesOnlyRoutedMethods(): void
    {
        $unknown = array_values(array_diff(UndeclaredRoutes::all(), self::routedControllerMethods()));

        self::assertSame(
            [],
            $unknown,
            sprintf(
                "These entries of UndeclaredRoutes.php are not routed controller methods. Remove them:\n%s",
                self::asPhpList($unknown),
            ),
        );
    }

    public function testPublicRoutesAreTheReviewedOnes(): void
    {
        self::assertSame(
            self::expectedList('public-routes.txt'),
            self::methodsWithMode(AccessMode::Public),
            'A route is open to everybody only when it is listed in tests/phpMyFAQ/Security/public-routes.txt.',
        );
    }

    public function testLoginOnlyRoutesAreTheReviewedOnes(): void
    {
        self::assertSame(
            self::expectedList('authenticated-only-routes.txt'),
            self::methodsWithMode(AccessMode::Authenticated),
            'A route needs a login but no right only when it is listed in '
            . 'tests/phpMyFAQ/Security/authenticated-only-routes.txt.',
        );
    }

    /**
     * Every public method with a #[Route] in a concrete class below the controller directory.
     *
     * @return list<string> "Fully\Qualified\Class::method", sorted
     */
    private static function routedControllerMethods(): array
    {
        $directory = PMF_SRC_DIR . '/phpMyFAQ/Controller';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            FilesystemIterator::SKIP_DOTS,
        ));

        $controllerMethods = [];
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($directory) + 1, -strlen('.php'));
            $class = 'phpMyFAQ\\Controller\\' . str_replace('/', '\\', $relative);
            if (!class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getAttributes(Route::class) !== []) {
                    $controllerMethods[] = $class . '::' . $method->getName();
                }
            }
        }

        sort($controllerMethods);

        return $controllerMethods;
    }

    /**
     * Null when the method has no valid declaration.
     */
    private static function modeOf(string $controllerMethod): ?AccessMode
    {
        [$class, $method] = explode('::', $controllerMethod);

        try {
            return AccessRequirement::ofControllerMethod($class, $method)->mode;
        } catch (InvalidAccessDeclaration) {
            return null;
        }
    }

    /**
     * Whether the method or its class carries any access or credential attribute, valid or not.
     * An ambiguous declaration counts, so that it cannot hide behind the allowlist.
     */
    private static function isDeclared(string $controllerMethod): bool
    {
        [$class, $method] = explode('::', $controllerMethod);
        if (!method_exists($class, $method)) {
            return false;
        }

        foreach ([new ReflectionMethod($class, $method), new ReflectionClass($class)] as $level) {
            foreach ($level->getAttributes() as $attribute) {
                if (str_starts_with($attribute->getName(), 'phpMyFAQ\\Security\\Attribute\\')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function methodsWithMode(AccessMode $mode): array
    {
        return array_values(array_filter(
            self::routedControllerMethods(),
            static fn(string $controllerMethod): bool => self::modeOf($controllerMethod) === $mode,
        ));
    }

    /**
     * @return list<string> sorted
     */
    private static function expectedList(string $file): array
    {
        $lines = file(__DIR__ . '/' . $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines, sprintf('%s is missing.', $file));
        sort($lines);

        return $lines;
    }

    /**
     * @param list<string> $controllerMethods
     */
    private static function asPhpList(array $controllerMethods): string
    {
        return implode("\n", array_map(static fn(string $controllerMethod): string => sprintf(
            "    '%s',",
            $controllerMethod,
        ), $controllerMethods));
    }
}
