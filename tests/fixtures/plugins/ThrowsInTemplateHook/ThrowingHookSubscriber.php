<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\ThrowsInTemplateHook;

use phpMyFAQ\Plugin\PluginEvent;
use phpMyFAQ\Plugin\TemplateExtensionPoint;
use phpMyFAQ\Plugin\TemplateExtensionSubscriber;
use RuntimeException;

final class ThrowingHookSubscriber implements TemplateExtensionSubscriber
{
    public static int $calls = 0;

    public static function getSubscribedEvents(): array
    {
        // The page footer is on every frontend page and passes no data.
        return [TemplateExtensionPoint::PageFooter->value => 'onPageFooter'];
    }

    public function onPageFooter(PluginEvent $event): void
    {
        ++self::$calls;

        throw new RuntimeException('ThrowsInTemplateHook: the extension point failed.');
    }
}
