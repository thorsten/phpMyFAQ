<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

use phpMyFAQ\Configuration;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * A real DomainEventDispatcher that remembers every core event dispatched through it.
 */
final class EventRecorder
{
    /** @var list<DomainEvent> */
    private array $events = [];

    /** @var list<array{event: DomainEvent, subscriber: string, method: string}> */
    private array $queued = [];

    private readonly DomainEventDispatcher $dispatcher;

    public function __construct()
    {
        $eventDispatcher = new EventDispatcher();
        foreach (EventCatalogue::classes() as $eventClass) {
            $eventDispatcher->addListener(
                (string) constant($eventClass . '::NAME'),
                function (DomainEvent $event): void {
                    $this->events[] = $event;
                },
            );
        }

        $queue = new class($this->queued) implements AsynchronousEventQueue {
            /**
             * @param list<array{event: DomainEvent, subscriber: string, method: string}> $queued
             */
            public function __construct(
                private array &$queued,
            ) {
            }

            public function enqueue(DomainEvent $event, string $subscriberClass, string $method): void
            {
                $this->queued[] = ['event' => $event, 'subscriber' => $subscriberClass, 'method' => $method];
            }
        };

        $this->dispatcher = new DomainEventDispatcher($eventDispatcher, new NullLogger(), $queue);
    }

    public function dispatcher(): DomainEventDispatcher
    {
        return $this->dispatcher;
    }

    public function attachTo(Configuration $configuration): void
    {
        $configuration->setDomainEventDispatcher($this->dispatcher);
    }

    /**
     * @return list<DomainEvent>
     */
    public function all(): array
    {
        return $this->events;
    }

    /**
     * @template T of DomainEvent
     * @param class-string<T> $eventClass
     * @return list<T>
     */
    public function of(string $eventClass): array
    {
        return array_values(array_filter(
            $this->events,
            static fn(DomainEvent $event): bool => $event instanceof $eventClass,
        ));
    }

    /**
     * @return list<array{event: DomainEvent, subscriber: string, method: string}>
     */
    public function queued(): array
    {
        return $this->queued;
    }
}
