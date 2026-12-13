<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\RefusesUnknownPoint;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\TemplateExtensionSubscriber;

/** Registers a subscriber that production refuses; PluginTestCase has to refuse it too. */
final class RefusesUnknownPointPlugin implements Plugin, TemplateExtensionSubscriber
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addSubscriber($this);
    }

    public static function getSubscribedEvents(): array
    {
        return ['template.does_not_exist' => 'onPoint'];
    }

    public function onPoint(PluginEvent $event): void
    {
    }
}
