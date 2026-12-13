<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\RefusesPrivateListener;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginRegistrar;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/** Registers a subscriber that production refuses; PluginTestCase has to refuse it too. */
final class RefusesPrivateListenerPlugin implements Plugin, EventSubscriberInterface
{
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->addSubscriber($this);
    }

    public static function getSubscribedEvents(): array
    {
        return ['testing.happened' => 'onHappened'];
    }

    private function onHappened(object $event): void
    {
    }
}
