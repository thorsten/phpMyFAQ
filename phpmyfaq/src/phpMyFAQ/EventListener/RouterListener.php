<?php

/**
 * Router listener for matching requests to routes
 *
 * Matches incoming requests against the route collection and sets request attributes.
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
 * @since     2026-02-15
 */

declare(strict_types=1);

namespace phpMyFAQ\EventListener;

use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

readonly class RouterListener
{
    public function __construct(
        private RouteCollection $routes,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        // Skip if already matched (e.g., by sub-request or test)
        if ($request->attributes->has('_controller')) {
            return;
        }

        $requestContext = new RequestContext();
        $requestContext->fromRequest($request);

        $urlMatcher = new UrlMatcher($this->routes, $requestContext);
        try {
            $pathInfo = $this->normalizePath($request->getPathInfo());
            $parameters = $urlMatcher->match($pathInfo);
        } catch (ResourceNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (MethodNotAllowedException $exception) {
            throw new MethodNotAllowedHttpException(
                $exception->getAllowedMethods(),
                $exception->getMessage(),
                $exception,
            );
        }

        $normalizedParameters = [];
        foreach ($parameters as $parameterName => $parameterValue) {
            $normalizedParameters[(string) $parameterName] = $parameterValue;
        }

        $request->attributes->add($normalizedParameters);
    }

    /**
     * Normalizes the path by removing trailing slashes and /index.php suffix.
     */
    private function normalizePath(string $path): string
    {
        // Strip /index.php suffix (e.g. /update/index.php → /update)
        if (str_ends_with($path, '/index.php')) {
            $path = substr($path, offset: 0, length: -10);
        }

        // Remove trailing slash, but keep root path as /
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, characters: '/');
        }

        return $path === '' ? '/' : $path;
    }
}
