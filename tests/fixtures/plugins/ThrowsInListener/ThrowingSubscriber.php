<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\ThrowsInListener;

use phpMyFAQ\Event\Search\SearchPerformed;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use TypeError;

final class ThrowingSubscriber implements EventSubscriberInterface
{
    public static int $calls = 0;

    public static function getSubscribedEvents(): array
    {
        return [SearchPerformed::NAME => 'onSearchPerformed'];
    }

    public function onSearchPerformed(SearchPerformed $event): void
    {
        ++self::$calls;

        throw new TypeError('ThrowsInListener: the listener failed.');
    }
}
