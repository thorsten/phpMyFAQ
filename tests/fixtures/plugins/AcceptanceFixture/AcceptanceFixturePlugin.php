<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\AcceptanceFixture;

use phpMyFAQ\Configuration;
use phpMyFAQ\Plugin\AcceptanceFixture\Migration\CreatePingTable;
use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginPermission;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\PluginSetting;
use phpMyFAQ\Plugin\RouteContext;

final class AcceptanceFixturePlugin implements Plugin
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addControllers('Controller', RouteContext::PublicPages);
        $registrar->addMigration(new CreatePingTable(Configuration::getConfigurationInstance()));
        // The default is written to faqconfig when the plugin is installed.
        $registrar->addSetting(new PluginSetting('greeting', 'pong', 'plugin.acceptance-fixture.greeting'));
        $registrar->addPermission(new PluginPermission('acceptance-fixture', 'ping', 'Right to ping'));
        $registrar->addTemplatePath('templates');
        $registrar->addStylesheet('assets/ping.css');
    }
}
