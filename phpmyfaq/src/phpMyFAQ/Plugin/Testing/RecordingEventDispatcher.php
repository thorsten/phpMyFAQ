<?php

/**
 * Collects domain events instead of delivering them, for the tests of a service or a plugin.
 * Install it with Configuration::setDomainEventDispatcher().
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Plugin\Testing;

use phpMyFAQ\Event\DispatchesDomainEvents;
use phpMyFAQ\Event\DomainEvent;
use PHPUnit\Framework\Assert;

final class RecordingEventDispatcher implements DispatchesDomainEvents
{
    /** @var list<DomainEvent> */
    private array $dispatched = [];

    public function dispatch(DomainEvent $event): void
    {
        $this->dispatched[] = $event;
    }

    /** @return list<DomainEvent> */
    public function dispatched(): array
    {
        return $this->dispatched;
    }

    /** @param class-string<DomainEvent> $eventClass */
    public function assertDispatched(string $eventClass, int $times = 1): void
    {
        $actual = $this->count($eventClass);

        Assert::assertSame(
            $times,
            $actual,
            sprintf(
                'Expected %s to be dispatched %d time(s), it was dispatched %d time(s).',
                $eventClass,
                $times,
                $actual,
            ),
        );
    }

    /** @param class-string<DomainEvent> $eventClass */
    public function assertNotDispatched(string $eventClass): void
    {
        $this->assertDispatched($eventClass, 0);
    }

    public function assertNothingDispatched(): void
    {
        $names = array_map(static fn(DomainEvent $event): string => $event->name(), $this->dispatched);

        Assert::assertSame([], $names, 'Expected no domain event, got: ' . implode(', ', $names));
    }

    /** @param class-string<DomainEvent> $eventClass */
    private function count(string $eventClass): int
    {
        return count(array_filter(
            $this->dispatched,
            static fn(DomainEvent $event): bool => $event instanceof $eventClass,
        ));
    }
}
