<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\TestingFixture;

use phpMyFAQ\Plugin\Plugin;
use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\PluginRegistrar;
use phpMyFAQ\Plugin\TemplateExtensionPoint;
use phpMyFAQ\Plugin\TemplateExtensionSubscriber;
use RuntimeException;

final class TestingFixturePlugin implements Plugin, TemplateExtensionSubscriber
{
    private string $prefix = 'fixture';

    public function register(PluginRegistrar $registrar): void
    {
        $this->prefix = $registrar->context()->setting('prefix') ?? 'fixture';
        $registrar->addSubscriber($this);
        $registrar->addSubscriber(new HappenedSubscriber());
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TemplateExtensionPoint::PageFooter->value => 'onPoint',
            TemplateExtensionPoint::PageHeader->value => 'onThrows',
            'testing.own_point' => 'onOwnPoint',
        ];
    }

    public function onPoint(PluginEvent $event): void
    {
        $event->setOutput($this->prefix . ':' . (string) $event->getData());
    }

    public function onOwnPoint(PluginEvent $event): void
    {
        $event->setOutput('own:' . (string) $event->getData());
    }

    public function onThrows(PluginEvent $event): void
    {
        throw new RuntimeException('boom');
    }
}
