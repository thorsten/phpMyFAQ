<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\RoutedPlugin;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\RouteContext;

/**
 * A plugin with controllers for every route context. It is loaded through the plugin loader, so
 * its classes are reachable only through the plugin autoloader, as in production.
 */
final class RoutedPluginPlugin implements Plugin
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addPermission(new PluginPermission('routed-plugin', 'manage', 'Manage the routed plugin'));
        $registrar->addControllers('Admin', RouteContext::Admin);
        $registrar->addControllers('Pages', RouteContext::PublicPages);
        $registrar->addControllers('Api', RouteContext::Api);
        $registrar->addControllers('AdminApi', RouteContext::AdminApi);
    }
}
