<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\ThrowsInTemplateHook;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginRegistrar;

final class ThrowsInTemplateHookPlugin implements Plugin
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addSubscriber(new ThrowingHookSubscriber());
    }
}
