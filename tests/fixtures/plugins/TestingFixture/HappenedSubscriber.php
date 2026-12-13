<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\TestingFixture;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/** No TemplateExtensionSubscriber: this one receives domain events. */
final class HappenedSubscriber implements EventSubscriberInterface
{
    /** @var list<string> classes of the domain events this subscriber received */
    public static array $received = [];

    public static function getSubscribedEvents(): array
    {
        return [
            'testing.happened' => 'onHappened',
            // A domain subscriber is never asked for a template extension point.
            'testing.point' => 'onHappened',
        ];
    }

    public function onHappened(object $event): void
    {
        self::$received[] = $event::class;
    }
}
