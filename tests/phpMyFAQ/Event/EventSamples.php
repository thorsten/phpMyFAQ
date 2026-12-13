<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

use DateTimeImmutable;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Faq\FaqCreated;

/**
 * One instance of every domain event, with a fixed time. Add a sample when you add an event class.
 */
final class EventSamples
{
    public static function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-13T10:00:00+00:00');
    }

    /**
     * @return list<DomainEvent>
     */
    public static function all(): array
    {
        $at = self::at();

        return [
            new FaqCreated(7, 'en', 1007, FaqStatus::Draft, $at),
        ];
    }
}
