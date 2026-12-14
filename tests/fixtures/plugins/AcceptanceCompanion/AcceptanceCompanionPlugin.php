<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\AcceptanceCompanion;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\RouteContext;

final class AcceptanceCompanionPlugin implements Plugin
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addControllers('Controller', RouteContext::PublicPages);
    }
}
