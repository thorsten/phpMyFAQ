<?php

/**
 * The admin navigation entries of the active plugins.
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

use phpMyFAQ\Administration\AdminMenuBuilder;
use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\AccessMode;
use phpMyFAQ\Security\AccessRequirement;
use phpMyFAQ\Translation;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * The admin navigation entries of the active plugins, resolved to the rows the admin menu
 * renders. This class decides what is shown; AdminMenuBuilder decides who sees it.
 *
 * An entry is shown only when everything it names is the plugin's own and still holds at use
 * time: a label in the namespace of the plugin, a right the plugin registered, and a route the
 * plugin registered in the admin context that needs this right and has no path parameters.
 * Every other entry is hidden and logged with the plugin and the route. Nothing here throws.
 */
final class PluginAdminNavigation
{
    /**
     * @param array<string, PluginRegistrations> $registrations
     * @param RouteCollection $routes the routes of the admin context
     * @return list<array{right: string, labelKey: string, path: string}> right is a restriction string
     *         of AdminMenuBuilder ("a+b": any of them, "a*b": all of them) that equals what the route
     *         demands; path is relative to the admin base URL
     */
    public static function entries(array $registrations, RouteCollection $routes, LoggerInterface $logger): array
    {
        $entries = [];

        foreach ($registrations as $registration) {
            foreach ($registration->adminNavigation as $entry) {
                $row = self::row($registration, $entry, $routes, $logger);
                if ($row !== null) {
                    $entries[] = $row;
                }
            }
        }

        return $entries;
    }

    /**
     * The menu rows of the entries as HTML, each shown only to a user who holds its right. An entry
     * whose label has no translation is hidden: a raw key is not a caption.
     *
     * @param array<string, PluginRegistrations> $registrations
     */
    public static function menu(
        array $registrations,
        RouteCollection $routes,
        LoggerInterface $logger,
        AdminMenuBuilder $menu,
    ): string {
        $rendered = '';

        foreach (self::entries($registrations, $routes, $logger) as $entry) {
            $caption = Translation::get($entry['labelKey']);
            if (!is_string($caption) || $caption === '') {
                $logger->warning(
                    sprintf(
                        'The admin navigation entry "%s" is hidden: the label has no translation.',
                        $entry['labelKey'],
                    ),
                    ['label' => $entry['labelKey']],
                );
                continue;
            }

            $rendered .= $menu->addMenuEntry($entry['right'], $entry['labelKey'], $entry['path']);
        }

        return $rendered;
    }

    /**
     * @return array{right: string, labelKey: string, path: string}|null
     */
    private static function row(
        PluginRegistrations $registration,
        AdminNavigationEntry $entry,
        RouteCollection $routes,
        LoggerInterface $logger,
    ): ?array {
        $slug = $registration->manifest->slug();
        $route = str_starts_with($entry->routeName, 'plugin.' . $slug . '.') ? $routes->get($entry->routeName) : null;

        $problem = self::ownershipProblem($registration, $entry, $route);
        $access = null;
        if ($problem === null && $route instanceof Route) {
            [$access, $problem] = self::accessOf($registration, $entry, $route, $logger);
        }

        if ($problem !== null || $access === null || !$route instanceof Route) {
            $logger->warning(
                sprintf(
                    'The admin navigation entry of plugin "%s" to the route "%s" is hidden: %s.',
                    $registration->manifest->name,
                    $entry->routeName,
                    $problem ?? 'it cannot be resolved',
                ),
                ['plugin' => $slug, 'route' => $entry->routeName],
            );

            return null;
        }

        return [
            'right' => $access,
            'labelKey' => $entry->labelKey,
            'path' => ltrim($route->getPath(), characters: '/'),
        ];
    }

    private static function ownershipProblem(
        PluginRegistrations $registration,
        AdminNavigationEntry $entry,
        ?Route $route,
    ): ?string {
        $slug = $registration->manifest->slug();

        if (!str_starts_with($entry->labelKey, 'plugin.' . $slug . '.')) {
            return sprintf('the label "%s" is not in the translation namespace of the plugin', $entry->labelKey);
        }

        if (!self::registeredRight($registration, $entry->permission)) {
            return sprintf('the right "%s" was not registered by the plugin', $entry->permission->rightName());
        }

        if (!$route instanceof Route) {
            return 'no admin route of the plugin has that name';
        }

        if (($registration->controllerDirectories[RouteContext::Admin->value] ?? []) === []) {
            return 'the plugin registered no admin controllers';
        }

        $path = $route->getPath();
        $prefix = PluginRoutes::pathPrefix($slug, RouteContext::Admin);
        if ($path !== rtrim($prefix, characters: '/') && !str_starts_with($path, $prefix)) {
            return 'the route is not below the admin path of the plugin';
        }

        return str_contains($path, '{') ? 'the route has path parameters and cannot be linked from the menu' : null;
    }

    private static function registeredRight(PluginRegistrations $registration, PluginPermission $permission): bool
    {
        if ($permission->plugin !== $registration->manifest->slug()) {
            return false;
        }

        return array_any(
            $registration->permissions,
            static fn(PluginPermission $registered): bool => (
                $registered->plugin === $permission->plugin
                && $registered->rightName() === $permission->rightName()
            ),
        );
    }

    private static function controllerOf(Route $route): string
    {
        return array_filter($route->getDefaults(), is_string(...))['_controller'] ?? '';
    }

    /**
     * The restriction string for the menu, so the entry shows for exactly those who get past the
     * access check of the route, or the reason the entry cannot be shown.
     *
     * @return array{string|null, string|null} restriction, problem
     */
    private static function accessOf(
        PluginRegistrations $registration,
        AdminNavigationEntry $entry,
        Route $route,
        LoggerInterface $logger,
    ): array {
        $parts = explode(separator: '::', string: self::controllerOf($route));
        if (count($parts) !== 2 || !class_exists($parts[0])) {
            return [null, 'the route has no controller to read its access declaration from'];
        }

        [$class, $method] = $parts;

        try {
            $requirement = PluginOutput::discard(
                $registration->manifest->name,
                $logger,
                static fn(): AccessRequirement => AccessRequirement::ofControllerMethod($class, $method),
            );
        } catch (Throwable $throwable) {
            return [null, sprintf('its access declaration cannot be read: %s', $throwable->getMessage())];
        }

        if ($requirement->mode === AccessMode::SuperAdmin) {
            return [null, 'the route is reserved for super admins, which no right of the plugin can express'];
        }

        $names = array_map(static fn(PermissionType|PluginPermission $right): string => $right instanceof PermissionType
            ? $right->value
            : $right->rightName(), $requirement->rights);
        if (!in_array($entry->permission->rightName(), $names, strict: true)) {
            return [null, 'the route does not require the right of the entry'];
        }

        return match ($requirement->mode) {
            AccessMode::AllOf => [implode('*', $names), null],
            AccessMode::AnyOf => [implode('+', $names), null],
            AccessMode::Public, AccessMode::Authenticated, AccessMode::SuperAdmin => [
                null,
                'the route does not require the right of the entry',
            ],
        };
    }
}
