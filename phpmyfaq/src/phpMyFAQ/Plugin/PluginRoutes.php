<?php

/**
 * The routes of the active plugins.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Configuration;
use phpMyFAQ\Routing\AttributeRouteLoader;
use phpMyFAQ\Security\AccessRequirement;
use Psr\Log\LoggerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Routing\Attribute\Route as RouteAttribute;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * The routes of the active plugins for one routing context. A route that breaks a rule of
 * PluginRouteRules is dropped with a warning naming the plugin, the controller method and the
 * rule, so a plugin can never shadow a core route or the route of another plugin. The other
 * routes of the plugin and the core routes still load. collect() never throws.
 */
final readonly class PluginRoutes
{
    public function __construct(
        private AttributeRouteLoader $loader,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, PluginRegistrations> $registrations
     */
    public function collect(array $registrations, RouteContext $context): RouteCollection
    {
        $routes = new RouteCollection();

        foreach ($registrations as $registration) {
            try {
                $routes->addCollection($this->routesOf($registration, $context, $routes));
            } catch (Throwable $throwable) {
                $this->logger->error(
                    sprintf(
                        'Plugin "%s": its routes could not be loaded: %s',
                        $registration->manifest->name,
                        $throwable->getMessage(),
                    ),
                    ['plugin' => $registration->manifest->name, 'exception' => $throwable],
                );
            }
        }

        return $routes;
    }

    /**
     * What the active plugins registered; loads them. Never throws: a plugin manager that fails
     * is logged and leaves the core routes only. Without an active plugin it is one query.
     *
     * @return array<string, PluginRegistrations>
     */
    public static function registrationsOf(Configuration $configuration): array
    {
        try {
            return $configuration->getPluginManager()->registrations();
        } catch (Throwable $throwable) {
            self::reportUnloadedRoutes($configuration, $throwable);

            return [];
        }
    }

    /**
     * Logs why the plugin routes are missing; a configuration without a logger leaves it unlogged.
     */
    private static function reportUnloadedRoutes(Configuration $configuration, Throwable $cause): void
    {
        try {
            $logger = new NonThrowingLogger($configuration->getLogger());
        } catch (Throwable) {
            return;
        }

        $logger->error(sprintf('The routes of the active plugins were not loaded: %s', $cause->getMessage()), [
            'exception' => $cause,
        ]);
    }

    public static function pathPrefix(string $slug, RouteContext $context): string
    {
        return match ($context) {
            RouteContext::PublicPages, RouteContext::Api => '/plugin/' . $slug . '/',
            RouteContext::Admin, RouteContext::AdminApi => '/plugins/' . $slug . '/',
        };
    }

    /**
     * Identifies the loaded plugins and everything their routes depend on (version, manifest hash,
     * controller directories, registered rights), so cached routes of another set are never served.
     *
     * @param array<string, PluginRegistrations> $registrations
     */
    public static function variant(array $registrations): string
    {
        if ($registrations === []) {
            return '';
        }

        $identities = array_map(static fn(PluginRegistrations $registration): string => implode("\0", [
            $registration->manifest->name,
            $registration->manifest->version,
            $registration->manifest->hash(),
            json_encode($registration->controllerDirectories),
            implode(',', self::rightsOf($registration)),
        ]), array_values($registrations));
        sort($identities);

        return substr(hash('sha256', implode("\n", $identities)), offset: 0, length: 12);
    }

    /**
     * @return list<string> the names of the rights the plugin registered for itself
     */
    private static function rightsOf(PluginRegistrations $registration): array
    {
        $slug = $registration->manifest->slug();
        $names = array_map(
            static fn(PluginPermission $permission): string => $permission->rightName(),
            array_filter(
                $registration->permissions,
                static fn(PluginPermission $permission): bool => $permission->plugin === $slug,
            ),
        );
        $names = array_values($names);
        sort($names);

        return $names;
    }

    private function routesOf(
        PluginRegistrations $registration,
        RouteContext $context,
        RouteCollection $taken,
    ): RouteCollection {
        $routes = new RouteCollection();
        $directories = $registration->controllerDirectories[$context->value] ?? [];
        if ($directories === []) {
            return $routes;
        }

        $excluded = [];
        foreach ($registration->controllerDirectories as $otherContext => $otherDirectories) {
            if ($otherContext === $context->value) {
                continue;
            }

            $excluded = [...$excluded, ...$otherDirectories];
        }

        $manifest = $registration->manifest;
        $rules = new PluginRouteRules($manifest->slug(), $context, self::rightsOf($registration));
        $classes = new PluginControllerClasses($manifest, $this->logger)->in(
            array_values($directories),
            array_values($excluded),
        );

        foreach ($classes as $class) {
            foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($this->declaredRoutes($manifest, $class, $method) as [$name, $route, $requirement]) {
                    $violation =
                        $taken->get($name) !== null || $routes->get($name) !== null
                            ? 'its name is already taken'
                            : $rules->violation($name, $route, $requirement);
                    if ($violation === null) {
                        $routes->add($name, $route);
                        continue;
                    }

                    $this->refuse(
                        $manifest,
                        $name,
                        $route->getPath(),
                        $class->getName() . '::' . $method->getName(),
                        $violation,
                    );
                }
            }
        }

        return $routes;
    }

    /**
     * The routes a method declares with the access requirement they share. Reading the attributes
     * runs plugin code (constant expressions, autoloading), so it is guarded; a method whose
     * attributes cannot be read declares nothing.
     *
     * @param ReflectionClass<object> $class
     * @return list<array{string, Route, AccessRequirement}>
     */
    private function declaredRoutes(PluginManifest $manifest, ReflectionClass $class, ReflectionMethod $method): array
    {
        $attributes = $method->getAttributes(RouteAttribute::class);
        if ($attributes === []) {
            return [];
        }

        $controllerMethod = $class->getName() . '::' . $method->getName();
        if (!str_starts_with($method->getDeclaringClass()->getName(), $manifest->namespacePrefix())) {
            $this->warnAbout($manifest, sprintf(
                'the #[Route] attributes of %s were not read: the method is declared outside the plugin',
                $controllerMethod,
            ));

            return [];
        }

        try {
            return PluginOutput::discard($manifest->name, $this->logger, fn(): array => $this->routesFrom(
                $manifest,
                $class->getName(),
                $method->getName(),
                $attributes,
            ));
        } catch (Throwable $throwable) {
            $this->warnAbout($manifest, sprintf(
                'the #[Route] attributes of %s cannot be read: %s',
                $controllerMethod,
                $throwable->getMessage(),
            ));

            return [];
        }
    }

    /**
     * @param class-string $class
     * @param list<ReflectionAttribute<RouteAttribute>> $attributes
     * @return list<array{string, Route, AccessRequirement}>
     */
    private function routesFrom(PluginManifest $manifest, string $class, string $method, array $attributes): array
    {
        $routes = [];
        foreach ($attributes as $attribute) {
            $route = $this->loader->createRouteFromAttribute($attribute, $class, $method);
            if (!$route instanceof Route) {
                $this->warnAbout($manifest, sprintf(
                    'a #[Route] attribute of %s::%s cannot be read: it needs a single path',
                    $class,
                    $method,
                ));
                continue;
            }

            $routes[] = [(string) $route->getDefault('_route'), $route];
        }

        if ($routes === []) {
            return [];
        }

        try {
            $requirement = AccessRequirement::ofControllerMethod($class, $method);
        } catch (Throwable $throwable) {
            foreach ($routes as [$name, $route]) {
                $this->refuse(
                    $manifest,
                    $name,
                    $route->getPath(),
                    $class . '::' . $method,
                    sprintf('it has no valid access declaration: %s', $throwable->getMessage()),
                );
            }

            return [];
        }

        return array_map(static fn(array $route): array => [$route[0], $route[1], $requirement], $routes);
    }

    private function refuse(
        PluginManifest $manifest,
        string $name,
        string $path,
        string $controllerMethod,
        string $violation,
    ): void {
        $this->logger->warning(
            sprintf(
                'Plugin "%s" declares the route "%s" (%s) in %s, which was not added: %s.',
                $manifest->name,
                $name,
                $path,
                $controllerMethod,
                $violation,
            ),
            ['plugin' => $manifest->name, 'route' => $name, 'path' => $path, 'controller' => $controllerMethod],
        );
    }

    private function warnAbout(PluginManifest $manifest, string $problem): void
    {
        $this->logger->warning(sprintf('Plugin "%s": %s.', $manifest->name, $problem), [
            'plugin' => $manifest->name,
        ]);
    }
}
