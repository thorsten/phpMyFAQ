<?php

/**
 * Route cache manager
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-01-18
 */

declare(strict_types=1);

namespace phpMyFAQ\Routing;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * Class RouteCacheManager
 *
 * Manages route caching for improved performance in production.
 * Caches compiled RouteCollection to a PHP file and handles cache invalidation.
 *
 * The cache never fails a request: a cache file that is missing, unreadable, torn, does not parse
 * or holds no route collection is a cache miss, and a cache file that cannot be written or removed
 * leaves the routes uncached. Concurrent requests race on these files, and Core\Error turns every
 * PHP warning into an exception, so every filesystem call runs under a handler that swallows
 * warnings. A cache file is written to a temporary file and renamed over the target, so a reader
 * never sees half of it.
 */
class RouteCacheManager
{
    private string $cacheDir;

    public function __construct(
        string $cacheDir,
        private bool $debug = false,
    ) {
        $this->cacheDir = rtrim(string: $cacheDir, characters: '/');

        // Create a cache directory if it doesn't exist; without one the routes stay uncached
        self::quietly(
            fn(): bool => (
                is_dir($this->cacheDir) || mkdir(directory: $this->cacheDir, permissions: 0o755, recursive: true)
            ),
        );
    }

    /**
     * Get routes, either from cache or by loading them.
     *
     * @param string $context The routing context
     * @param callable $loader Callback that loads the routes
     * @param string $variant distinguishes route sets of one context, e.g. the hash of the active plugins;
     *                        '' for the plain core routes
     * @return RouteCollection The route collection
     * @throws \InvalidArgumentException if the variant is no lower-case hexadecimal hash
     */
    public function getRoutes(string $context, callable $loader, string $variant = ''): RouteCollection
    {
        $cacheFile = $this->getCacheFile($context, $variant);

        // In debug mode always reload; otherwise use the cache when it holds
        // a valid collection - a corrupted cache file falls through to reload.
        if (!$this->debug && self::quietly(static fn(): bool => file_exists($cacheFile))) {
            $cachedRoutes = $this->readCache($cacheFile);
            if ($cachedRoutes instanceof RouteCollection) {
                return $cachedRoutes;
            }
        }

        $routes = $loader();
        if (!$routes instanceof RouteCollection) {
            throw new \RuntimeException(sprintf(
                'Route loader for context "%s" did not return a RouteCollection.',
                $context,
            ));
        }

        // Only write cache in production mode
        if (!$this->debug) {
            $this->removeOtherVariants($context, $cacheFile);
            $this->writeCache($cacheFile, $routes);
        }

        return $routes;
    }

    /**
     * Clear all route caches.
     */
    public function clear(): void
    {
        $cacheFiles = self::quietly(fn(): array|false => glob($this->cacheDir . '/routes_*.php'));

        foreach (is_array($cacheFiles) ? $cacheFiles : [] as $file) {
            // A broken symbolic link is left alone, as before
            self::quietly(static fn(): bool => !file_exists($file) || unlink($file));
        }
    }

    /**
     * Clear cache for a specific context.
     *
     * @param string $context The routing context
     */
    public function clearContext(string $context): void
    {
        $this->removeOtherVariants($context, '');
    }

    /**
     * Check if a cache exists for a context.
     *
     * @param string $context The routing context
     * @return bool True if a cache exists
     */
    public function hasCache(string $context): bool
    {
        return file_exists($this->getCacheFile($context));
    }

    /**
     * Get the cache file path for a context.
     *
     * @param string $context The routing context
     * @param string $variant '' for the core routes, else a lower-case hexadecimal hash
     * @return string The cache file path
     * @throws \InvalidArgumentException if the variant is no lower-case hexadecimal hash
     */
    private function getCacheFile(string $context, string $variant = ''): string
    {
        if ($variant !== '' && preg_match('/^[0-9a-f]{1,64}$/D', $variant) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'Route cache variant "%s" is invalid; use a lower-case hexadecimal hash.',
                $variant,
            ));
        }

        return $this->cacheDir . '/routes_' . $context . ($variant === '' ? '' : '_' . $variant) . '.php';
    }

    /**
     * A context has one cached route set at a time: the one of the plugins that are active now.
     * Writing it removes the files of every other variant of the context, so they never pile up.
     */
    private function removeOtherVariants(string $context, string $currentCacheFile): void
    {
        $candidates = self::quietly(fn(): array|false => glob($this->cacheDir . '/routes_' . $context . '_*.php'));

        foreach ([$this->getCacheFile($context), ...(is_array($candidates) ? $candidates : [])] as $file) {
            if ($file === $currentCacheFile) {
                continue;
            }

            // Another request may have removed it already; a file that stays is overwritten or ignored
            self::quietly(static fn(): bool => unlink($file));
        }
    }

    /**
     * Write a route collection to a cache file.
     *
     * @param string $cacheFile The cache file path
     * @param RouteCollection $routes The routes to cache
     */
    private function writeCache(string $cacheFile, RouteCollection $routes): void
    {
        $content = '<?php' . PHP_EOL . PHP_EOL;
        $content .= '//' . PHP_EOL;
        $content .= '// This file is auto-generated by phpMyFAQ RouteCacheManager' . PHP_EOL;
        $content .= '// Do not edit this file manually' . PHP_EOL . PHP_EOL;
        $content .= '//' . PHP_EOL;
        $content .= 'use Symfony\Component\Routing\Route;' . PHP_EOL;
        $content .= 'use Symfony\Component\Routing\RouteCollection;' . PHP_EOL . PHP_EOL;
        $content .= '$routes = new RouteCollection();' . PHP_EOL . PHP_EOL;

        foreach ($routes->all() as $name => $route) {
            $content .= $this->generateRouteCode($name, $route);
        }

        $content .= PHP_EOL . 'return $routes;' . PHP_EOL;

        // Without randomness for a unique name the routes stay uncached
        $temporaryFile = self::quietly(static fn(): string => $cacheFile . '.' . bin2hex(random_bytes(8)) . '.tmp');
        if (!is_string($temporaryFile)) {
            return;
        }

        $written = self::quietly(
            static fn(): bool => (
                file_put_contents($temporaryFile, $content) === strlen($content)
                && rename($temporaryFile, $cacheFile)
            ),
        );

        if ($written === true) {
            self::quietly(
                static fn(): bool => (
                    !function_exists('opcache_invalidate') || opcache_invalidate($cacheFile, force: true)
                ),
            );

            return;
        }

        self::quietly(static fn(): bool => !file_exists($temporaryFile) || unlink($temporaryFile));
    }

    /**
     * Generate PHP code for a single route.
     *
     * @param string $name The route name
     * @param Route $route The route
     * @return string The generated PHP code
     */
    private function generateRouteCode(string $name, Route $route): string
    {
        $path = var_export(value: $route->getPath(), return: true);
        $defaults = var_export(value: $route->getDefaults(), return: true);
        $requirements = var_export(value: $route->getRequirements(), return: true);
        $options = var_export(value: $route->getOptions(), return: true);
        $host = var_export(value: $route->getHost(), return: true);
        $schemes = var_export(value: $route->getSchemes(), return: true);
        $methods = var_export(value: $route->getMethods(), return: true);
        $condition = var_export(value: $route->getCondition(), return: true);

        $code = '$routes->add(' . var_export(value: $name, return: true) . ', new Route(' . PHP_EOL;
        $code .= '    path: ' . $path . ',' . PHP_EOL;
        $code .= '    defaults: ' . $defaults . ',' . PHP_EOL;
        $code .= '    requirements: ' . $requirements . ',' . PHP_EOL;
        $code .= '    options: ' . $options . ',' . PHP_EOL;
        $code .= '    host: ' . $host . ',' . PHP_EOL;
        $code .= '    schemes: ' . $schemes . ',' . PHP_EOL;
        $code .= '    methods: ' . $methods . ',' . PHP_EOL;
        $code .= '    condition: ' . $condition . PHP_EOL;
        $code .= '));' . PHP_EOL . PHP_EOL;

        return $code;
    }

    /**
     * Read route collection from a cache file.
     *
     * @param string $cacheFile The cache file path
     * @return RouteCollection|null The cached routes, or null if the file is gone or corrupted
     */
    private function readCache(string $cacheFile): ?RouteCollection
    {
        $routes = self::quietly(static fn(): mixed => include $cacheFile);

        return $routes instanceof RouteCollection ? $routes : null;
    }

    /**
     * Runs a filesystem step that may lose a race or fail: warnings are swallowed, and anything
     * thrown (including a ParseError of a broken cache file) yields null.
     *
     * @template T
     * @param callable(): T $step
     * @return T|null
     */
    private static function quietly(callable $step): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $step();
        } catch (Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }
    }
}
