<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\ThrowsInListener;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginRegistrar;

final class ThrowsInListenerPlugin implements Plugin
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addSubscriber(new ThrowingSubscriber());
    }
}
