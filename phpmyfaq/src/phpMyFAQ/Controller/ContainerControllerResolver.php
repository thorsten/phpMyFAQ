<?php

/**
 * Container-aware Controller Resolver
 *
 * Extends Symfony's ControllerResolver to check if a controller class is registered
 * as a service in the DI container or in the plugin services. If yes, returns the pre-configured
 * instance with constructor dependencies resolved. If not, falls back to instantiating with `new`.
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
 * @since     2026-02-16
 */

declare(strict_types=1);

namespace phpMyFAQ\Controller;

use Override;
use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\PluginServices;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class ContainerControllerResolver extends ControllerResolver
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct();
    }

    #[Override]
    public function getController(Request $request): callable|false
    {
        $controllerAttr = $request->attributes->get('_controller');

        // If the controller is in ClassName::method format and registered in the container,
        // resolve it from the container BEFORE the parent tries to instantiate with `new`.
        if (is_string($controllerAttr) && str_contains($controllerAttr, '::')) {
            [$class, $method] = explode('::', $controllerAttr, limit: 2);
            if (!class_exists($class) && str_starts_with($class, 'phpMyFAQ\\Plugin\\')) {
                // A cached route of a plugin whose controller file the plugin autoloader declined
                // (not listed in plugin.json with its hash); the autoloader logged the file
                $this->reportUnloadablePluginController($request, $class);

                throw new NotFoundHttpException(sprintf(
                    'The controller of the plugin route "%s" cannot be loaded.',
                    $request->getPathInfo(),
                ));
            }

            if (class_exists($class)) {
                $instance = $this->container->has($class)
                    ? $this->container->get($class)
                    : $this->pluginController($class);
                $controllerCallable = [$instance, $method];
                if (is_object($instance) && is_callable($controllerCallable)) {
                    return $controllerCallable;
                }
            }
        }

        // Fall back to default resolution for unregistered controllers
        return parent::getController($request);
    }

    private function reportUnloadablePluginController(Request $request, string $class): void
    {
        $matches = [];
        $plugin = preg_match('/^phpMyFAQ\\\\Plugin\\\\([A-Za-z0-9]+)\\\\/', $class, $matches) === 1 ? $matches[1] : '';
        $message = sprintf('The controller class "%s" of a plugin route cannot be loaded.', $class);
        $context = [
            'route' => $request->attributes->get('_route'),
            'path' => $request->getPathInfo(),
            'class' => $class,
            'plugin' => $plugin,
        ];

        try {
            $configuration = $this->container->get('phpmyfaq.configuration');
            $logged = $configuration instanceof Configuration;
            if ($logged) {
                $configuration->getLogger()->error($message, $context);
            }
        } catch (Throwable) {
            $logged = false;
        }

        if (!$logged) {
            error_log('phpMyFAQ: ' . $message);
        }
    }

    /**
     * A controller a plugin registered as a service, so that it can have constructor arguments.
     * Null for every class no active plugin registered, and when the plugin services cannot be
     * had at all: core controllers then resolve as they always did. A factory that throws is the
     * error of this one plugin route.
     */
    private function pluginController(string $class): ?object
    {
        try {
            if (!$this->container->has('phpmyfaq.plugin.services')) {
                return null;
            }

            $pluginServices = $this->container->get('phpmyfaq.plugin.services');
        } catch (Throwable) {
            return null;
        }

        return $pluginServices instanceof PluginServices ? $pluginServices->forClass($class) : null;
    }
}
