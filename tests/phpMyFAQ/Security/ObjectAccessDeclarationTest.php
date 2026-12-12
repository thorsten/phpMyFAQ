<?php

declare(strict_types=1);

namespace phpMyFAQ\Security;

use FilesystemIterator;
use phpMyFAQ\Controller\Administration\Api\AttachmentController as AdminApiAttachmentController;
use phpMyFAQ\Controller\Administration\Api\CategoryController as AdminApiCategoryController;
use phpMyFAQ\Controller\Administration\Api\FaqController as AdminApiFaqController;
use phpMyFAQ\Controller\Administration\AttachmentsController as AdminAttachmentsController;
use phpMyFAQ\Controller\Administration\CategoryController as AdminCategoryController;
use phpMyFAQ\Controller\Administration\FaqController as AdminFaqController;
use phpMyFAQ\Controller\Api\AttachmentController as ApiAttachmentController;
use phpMyFAQ\Controller\Api\CategoryController as ApiCategoryController;
use phpMyFAQ\Controller\Api\FaqController as ApiFaqController;
use phpMyFAQ\Controller\Frontend\AttachmentController as FrontendAttachmentController;
use phpMyFAQ\Controller\Frontend\FaqController as FrontendFaqController;
use phpMyFAQ\Security\ObjectAccess\ObjectCheckDeclaration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A route that acts on an FAQ, a category or an attachment says which object actions it asks
 * for. A new route in one of the object controllers, or a new route with an object id in its
 * path, fails here until it declares #[ChecksObject] / #[MayCheckObject] or is added to the
 * reviewed list next to this file.
 */
#[CoversClass(ObjectCheckDeclaration::class)]
#[UsesNamespace('phpMyFAQ\Security')]
final class ObjectAccessDeclarationTest extends TestCase
{
    /** Every routed method of these classes declares its object checks or is in no-object-routes.txt. */
    private const array OBJECT_CONTROLLERS = [
        AdminApiAttachmentController::class,
        AdminApiCategoryController::class,
        AdminApiFaqController::class,
        AdminAttachmentsController::class,
        AdminCategoryController::class,
        AdminFaqController::class,
        ApiAttachmentController::class,
        ApiCategoryController::class,
        ApiFaqController::class,
        FrontendAttachmentController::class,
        FrontendFaqController::class,
    ];

    /** A route with one of these path parameters names an object, whatever class it is in. */
    private const array OBJECT_ROUTE_PARAMETERS = ['faqId', 'categoryId', 'attachmentId'];

    /** Methods still using the scope helpers. The list may only shrink; it is deleted in the last stage. */
    private const array NOT_YET_MIGRATED = [
        'phpMyFAQ\Controller\Administration\Api\AttachmentController::delete',
        'phpMyFAQ\Controller\Administration\Api\AttachmentController::refresh',
        'phpMyFAQ\Controller\Administration\Api\AttachmentController::upload',
        'phpMyFAQ\Controller\Administration\Api\CategoryController::delete',
        'phpMyFAQ\Controller\Administration\Api\CategoryController::permissions',
        'phpMyFAQ\Controller\Administration\Api\CategoryController::translations',
        'phpMyFAQ\Controller\Administration\Api\FaqController::create',
        'phpMyFAQ\Controller\Administration\Api\FaqController::delete',
        'phpMyFAQ\Controller\Administration\Api\FaqController::import',
        'phpMyFAQ\Controller\Administration\Api\FaqController::listByCategory',
        'phpMyFAQ\Controller\Administration\Api\FaqController::listPermissions',
        'phpMyFAQ\Controller\Administration\Api\FaqController::saveOrderOfStickyFaqs',
        'phpMyFAQ\Controller\Administration\Api\FaqController::status',
        'phpMyFAQ\Controller\Administration\Api\FaqController::sticky',
        'phpMyFAQ\Controller\Administration\Api\FaqController::update',
        'phpMyFAQ\Controller\Administration\AttachmentsController::index',
        'phpMyFAQ\Controller\Administration\CategoryController::addChild',
        'phpMyFAQ\Controller\Administration\CategoryController::create',
        'phpMyFAQ\Controller\Administration\CategoryController::edit',
        'phpMyFAQ\Controller\Administration\CategoryController::translate',
        'phpMyFAQ\Controller\Administration\CategoryController::update',
        'phpMyFAQ\Controller\Administration\FaqController::add',
        'phpMyFAQ\Controller\Administration\FaqController::addInCategory',
        'phpMyFAQ\Controller\Administration\FaqController::copy',
        'phpMyFAQ\Controller\Administration\FaqController::edit',
        'phpMyFAQ\Controller\Administration\FaqController::translate',
        'phpMyFAQ\Controller\Api\CategoryController::create',
        'phpMyFAQ\Controller\Api\FaqController::create',
        'phpMyFAQ\Controller\Api\FaqController::update',
        'phpMyFAQ\Controller\Frontend\FaqController::show',
    ];

    /** Scope helpers that the voters replace. A name is added here in the stage that removes its last caller. */
    private const array REMOVED_HELPERS = [];

    public function testEveryObjectRouteDeclaresItsObjectChecks(): void
    {
        $exempt = [...self::NOT_YET_MIGRATED, ...self::noObjectRoutes()];
        $undeclared = array_values(array_filter(
            self::objectRoutes(),
            static fn(string $controllerMethod): bool => (
                !self::isDeclared($controllerMethod)
                && !in_array($controllerMethod, $exempt, strict: true)
            ),
        ));

        self::assertSame(
            [],
            $undeclared,
            "These routes act on an FAQ, a category or an attachment, or sit in a controller that does, and\n"
            . "declare no object check. Ask with denyUnlessGranted() / isGranted() and add #[ChecksObject] or\n"
            . "#[MayCheckObject]; if the route names no such object, add it to\n"
            . "tests/phpMyFAQ/Security/no-object-routes.txt:\n"
            . implode("\n", $undeclared),
        );
    }

    public function testNoRouteIsBothExemptAndDeclared(): void
    {
        $both = array_values(array_filter(
            [...self::NOT_YET_MIGRATED, ...self::noObjectRoutes()],
            self::isDeclared(...),
        ));

        self::assertSame([], $both, 'Remove these from the allowlist or from no-object-routes.txt: ' . implode(', ', $both));
    }

    public function testEveryExemptEntryIsAnObjectRoute(): void
    {
        $unknown = array_values(array_diff(
            [...self::NOT_YET_MIGRATED, ...self::noObjectRoutes()],
            self::objectRoutes(),
        ));

        self::assertSame([], $unknown, 'These entries name no object route: ' . implode(', ', $unknown));
    }

    public function testNoControllerCallsARemovedScopeHelper(): void
    {
        $offenders = [];
        foreach (self::controllerFiles() as $file) {
            $source = (string) file_get_contents($file->getPathname());
            foreach (self::REMOVED_HELPERS as $helper) {
                if (preg_match('/\b' . preg_quote($helper, '/') . '\s*\(/', $source) === 1) {
                    $offenders[] = $file->getFilename() . ' calls ' . $helper . '()';
                }
            }
        }

        self::assertSame([], $offenders, 'Ask the voter with denyUnlessGranted() or isGranted() instead.');
    }

    /**
     * @return list<string> sorted "Fully\Qualified\Class::method"
     */
    private static function objectRoutes(): array
    {
        $routes = [];
        foreach (self::controllerFiles() as $file) {
            $directory = PMF_SRC_DIR . '/phpMyFAQ/Controller';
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
                $routeAttributes = $method->getAttributes(Route::class);
                if ($routeAttributes === []) {
                    continue;
                }

                if (
                    in_array($class, self::OBJECT_CONTROLLERS, strict: true)
                    || self::namesAnObject($routeAttributes) && !self::isPublic($class, $method->getName())
                ) {
                    $routes[] = $class . '::' . $method->getName();
                }
            }
        }

        sort($routes);

        return $routes;
    }

    /**
     * @param list<\ReflectionAttribute<Route>> $routeAttributes
     */
    private static function namesAnObject(array $routeAttributes): bool
    {
        foreach ($routeAttributes as $attribute) {
            $path = (string) ($attribute->getArguments()['path'] ?? $attribute->getArguments()[0] ?? '');
            foreach (self::OBJECT_ROUTE_PARAMETERS as $parameter) {
                if (str_contains($path, '{' . $parameter . '}')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isPublic(string $class, string $method): bool
    {
        try {
            return AccessRequirement::ofControllerMethod($class, $method)->mode === AccessMode::Public;
        } catch (InvalidAccessDeclaration) {
            return false;
        }
    }

    private static function isDeclared(string $controllerMethod): bool
    {
        [$class, $method] = explode('::', $controllerMethod);

        return method_exists($class, $method) && ObjectCheckDeclaration::ofControllerMethod($class, $method)->isDeclared();
    }

    /**
     * @return list<string>
     */
    private static function noObjectRoutes(): array
    {
        $lines = file(__DIR__ . '/no-object-routes.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines, 'no-object-routes.txt is missing.');

        return $lines;
    }

    /**
     * @return list<SplFileInfo>
     */
    private static function controllerFiles(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            PMF_SRC_DIR . '/phpMyFAQ/Controller',
            FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file;
            }
        }

        return $files;
    }
}
