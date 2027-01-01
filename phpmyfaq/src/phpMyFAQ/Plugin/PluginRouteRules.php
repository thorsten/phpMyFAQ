<?php

/**
 * The rules a route of a plugin has to follow.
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

use phpMyFAQ\Enums\PermissionType;
use phpMyFAQ\Security\AccessMode;
use phpMyFAQ\Security\AccessRequirement;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCompiler;
use Throwable;

/**
 * Decides whether one route of a plugin may be added to a routing context, and names the rule it
 * breaks otherwise. A route is confined to its plugin: its name starts with "plugin.<slug>.", its
 * path lies below the plugin prefix of the context (a public route not below its "assets" segment, which
 * PluginAssetController serves), it neither widens nor redirects matching (no
 * host, schemes, condition, compiler class, reserved defaults or reserved placeholders), and it
 * requires core rights or the rights its own plugin registered. #[PublicAccess] is refused under
 * the admin and admin API entry points; #[SuperAdmin] is refused under the public and API entry
 * points, where a route is no part of the administration.
 */
final readonly class PluginRouteRules
{
    private const string NAME_PATTERN = '/^[A-Za-z0-9_.-]+$/D';

    /** The first segment below /plugin/<slug>/ that belongs to PluginAssetController. */
    private const string ASSET_SEGMENT = 'assets';

    /** Defaults the route loader sets itself, overwriting whatever the attribute declared. */
    private const array LOADER_DEFAULTS = ['_controller', '_route'];

    /**
     * @param list<string> $registeredRights the names of the rights the plugin registered
     */
    public function __construct(
        private string $slug,
        private RouteContext $context,
        private array $registeredRights,
    ) {
    }

    /**
     * @return string|null the rule the route breaks, or null when it may be added
     */
    public function violation(string $name, Route $route, AccessRequirement $requirement): ?string
    {
        return (
            $this->nameViolation($name)
            ?? $this->pathViolation($route->getPath())
            ?? self::matchingViolation($route)
            ?? self::compileViolation($route)
            ?? $this->accessViolation($requirement)
        );
    }

    private function nameViolation(string $name): ?string
    {
        if ($name === '') {
            return 'it has no name';
        }

        $prefix = 'plugin.' . $this->slug . '.';
        if (
            strlen($name) > strlen($prefix)
            && str_starts_with($name, $prefix)
            && preg_match(self::NAME_PATTERN, $name) === 1
        ) {
            return null;
        }

        return sprintf('its name must start with "%s" and consist of letters, digits, ".", "_" and "-"', $prefix);
    }

    private function pathViolation(string $path): ?string
    {
        $prefix = PluginRoutes::pathPrefix($this->slug, $this->context);
        $root = rtrim($prefix, characters: '/');
        if ($path === $root) {
            return null;
        }

        $segments = str_starts_with($path, $prefix) ? explode('/', substr($path, strlen($prefix))) : [];
        if ($this->context === RouteContext::PublicPages && ($segments[0] ?? '') === self::ASSET_SEGMENT) {
            return sprintf(
                'its path may not start with "%s%s": PluginAssetController serves the assets of a plugin there',
                $prefix,
                self::ASSET_SEGMENT,
            );
        }

        if (
            $segments !== []
            && array_all(
                $segments,
                static fn(string $segment): bool => !in_array($segment, ['', '.', '..'], strict: true),
            )
        ) {
            return null;
        }

        return sprintf('its path must be "%s" or start with "%s", without empty, "." or ".." segments', $root, $prefix);
    }

    /**
     * Host, schemes and a condition decide whether a route matches; options can replace the route
     * compiler; defaults that start with "_" (_locale, _format, _stateless, ...) are read by the
     * framework. Defaults have to be scalar, because the route cache writes them as PHP code.
     */
    private static function matchingViolation(Route $route): ?string
    {
        if ($route->getHost() !== '' || $route->getSchemes() !== [] || $route->getCondition() !== '') {
            return 'it may not set a host, schemes or a condition';
        }

        $options = $route->getOptions();
        unset($options['utf8']);
        if ($options !== ['compiler_class' => RouteCompiler::class]) {
            return 'its options may only set "utf8"';
        }

        $defaults = array_diff_key($route->getDefaults(), array_flip(self::LOADER_DEFAULTS));
        $reserved = array_filter(array_keys($defaults), static fn(int|string $key): bool => str_starts_with(
            (string) $key,
            '_',
        ));
        $complex = array_filter($defaults, static fn(mixed $value): bool => !($value === null || is_scalar($value)));
        if ($reserved !== [] || $complex !== []) {
            return 'its defaults may not set keys that start with "_" (such as _locale or _format) and must be scalar';
        }

        return null;
    }

    /**
     * A placeholder named like a reserved request attribute (such as {_controller}) would let the
     * URL override it. A requirement that is no valid regular expression would fail every request
     * the router tries the route for.
     */
    private static function compileViolation(Route $route): ?string
    {
        set_error_handler(static fn(): bool => true);

        try {
            $compiled = $route->compile();
            $valid = preg_match($compiled->getRegex(), subject: '') !== false;
        } catch (Throwable $throwable) {
            return sprintf('its path or requirements do not compile: %s', $throwable->getMessage());
        } finally {
            restore_error_handler();
        }

        if (!$valid) {
            return 'its path or requirements do not compile: a requirement is no valid regular expression';
        }

        $variables = array_map(static fn(mixed $variable): string => is_string($variable)
            ? $variable
            : '', $compiled->getVariables());
        $reserved = array_filter($variables, static fn(string $variable): bool => str_starts_with($variable, '_'));

        return $reserved === []
            ? null
            : sprintf('its path placeholders may not start with "_": {%s}', implode('}, {', $reserved));
    }

    private function accessViolation(AccessRequirement $requirement): ?string
    {
        if (
            $requirement->mode === AccessMode::SuperAdmin
            && !in_array($this->context, [RouteContext::Admin, RouteContext::AdminApi], strict: true)
        ) {
            return '#[SuperAdmin] is only allowed in the admin and admin API contexts';
        }

        if (
            $requirement->mode === AccessMode::Public
            && in_array($this->context, [RouteContext::Admin, RouteContext::AdminApi], strict: true)
        ) {
            return '#[PublicAccess] is not allowed in the admin and admin API contexts; declare who may call it';
        }

        foreach ($requirement->rights as $right) {
            if (
                $right instanceof PermissionType
                || in_array($right->rightName(), $this->registeredRights, strict: true)
            ) {
                continue;
            }

            return sprintf(
                'it requires the right "%s", which this plugin did not register; a plugin route may require core rights and the rights its own plugin registers',
                $right->rightName(),
            );
        }

        return null;
    }
}
