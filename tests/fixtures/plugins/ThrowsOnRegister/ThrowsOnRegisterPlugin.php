<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\ThrowsOnRegister;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\PluginSetting;
use TypeError;

final class ThrowsOnRegisterPlugin implements Plugin
{
    public function register(PluginRegistrar $registrar): void
    {
        // Registered before the failure: must not be wired either.
        $registrar->addSetting(new PluginSetting('halfRegistered', '1', 'msgPluginName'));

        // An Error, not an Exception.
        throw new TypeError('ThrowsOnRegister: register() failed.');
    }
}
