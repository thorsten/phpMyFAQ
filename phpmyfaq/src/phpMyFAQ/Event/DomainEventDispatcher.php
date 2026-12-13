<?php

/**
 * Dispatches domain events and isolates listener failures.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Event;

use Closure;
use phpMyFAQ\Plugin\PluginOutput;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

final class DomainEventDispatcher implements DispatchesDomainEvents
{
    private const string CORE_ORIGIN = 'core';

    private const string UNKNOWN_ORIGIN = 'unknown';

    /** @var array<int, string> spl_object_id() of a listener registered here => its origin */
    private array $origins = [];

    /** @var array<string, array{subscriber: EventSubscriberInterface, methods: list<string>}> */
    private array $asynchronousSubscribers = [];

    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
        private readonly AsynchronousEventQueue $queue,
    ) {
    }

    /**
     * Calls every listener of the event. A listener that fails is logged and skipped; this method
     * never throws.
     */
    public function dispatch(DomainEvent $event): void
    {
        try {
            $listeners = $this->eventDispatcher->getListeners($event->name());
        } catch (Throwable $throwable) {
            $this->logFailure($event, self::UNKNOWN_ORIGIN, $throwable);

            return;
        }

        foreach ($listeners as $listener) {
            $origin = $this->originOf($listener);

            try {
                $this->call($listener, $event, $origin);
            } catch (Throwable $throwable) {
                $this->logFailure($event, $origin, $throwable);
            }
        }
    }

    /**
     * Whatever a plugin listener (a listener with the slug of a plugin as origin) prints is discarded:
     * it would end up in the middle of the response.
     */
    private function call(callable $listener, DomainEvent $event, string $origin): void
    {
        if ($origin === self::CORE_ORIGIN || $origin === self::UNKNOWN_ORIGIN) {
            $listener($event, $event->name(), $this->eventDispatcher);

            return;
        }

        PluginOutput::discard($origin, $this->logger, fn() => $listener(
            $event,
            $event->name(),
            $this->eventDispatcher,
        ));
    }

    /**
     * @param string $origin the plugin slug, or 'core'
     */
    public function addSubscriber(EventSubscriberInterface $subscriber, string $origin = self::CORE_ORIGIN): void
    {
        foreach ($subscriber::getSubscribedEvents() as $eventName => $subscription) {
            foreach (self::listenersOf($subscription) as [$method, $priority]) {
                $listener = $subscriber instanceof AsynchronousSubscriber
                    ? $this->queueingListener($subscriber, $method)
                    : $this->methodListener($subscriber, $method);

                $this->origins[spl_object_id($listener)] = $origin;
                $this->eventDispatcher->addListener($eventName, $listener, $priority);
            }
        }
    }

    /**
     * Called by the queue worker: rebuilds the event and calls the asynchronous listener. An exception
     * of the listener passes, so the retry policy of the queue applies.
     *
     * @param array<string, mixed> $payload
     * @throws UndeliverableEvent
     */
    public function deliverQueued(string $eventClass, array $payload, string $subscriberClass, string $method): void
    {
        if (!is_subclass_of($eventClass, DomainEvent::class)) {
            throw UndeliverableEvent::unknownEventClass($eventClass);
        }

        $registration = $this->asynchronousSubscribers[$subscriberClass] ?? null;
        if ($registration === null || !in_array($method, $registration['methods'], strict: true)) {
            throw UndeliverableEvent::unknownListener($subscriberClass, $method);
        }

        $event = $this->rebuild($eventClass, $payload);
        $this->methodListener($registration['subscriber'], $method)($event);
    }

    /**
     * @param class-string<DomainEvent> $eventClass
     * @param array<string, mixed> $payload
     */
    private function rebuild(string $eventClass, array $payload): DomainEvent
    {
        $event = new ReflectionMethod($eventClass, 'fromArray')->invoke(null, $payload);
        if (!$event instanceof DomainEvent) {
            throw UndeliverableEvent::unknownEventClass($eventClass);
        }

        return $event;
    }

    private function methodListener(EventSubscriberInterface $subscriber, string $method): Closure
    {
        /* @mago-expect analysis:less-specific-nested-argument-type - the method name comes from getSubscribedEvents() */
        return Closure::fromCallable([$subscriber, $method]);
    }

    private function queueingListener(
        EventSubscriberInterface&AsynchronousSubscriber $subscriber,
        string $method,
    ): Closure {
        $this->asynchronousSubscribers[$subscriber::class] ??= ['subscriber' => $subscriber, 'methods' => []];
        $this->asynchronousSubscribers[$subscriber::class]['methods'][] = $method;

        return function (DomainEvent $event) use ($subscriber, $method): void {
            $this->queue->enqueue($event, $subscriber::class, $method);
        };
    }

    /**
     * Normalises one value of getSubscribedEvents(): 'method', ['method', priority] or a list of these.
     *
     * @param string|array<array-key, string|int|array<array-key, string|int>> $subscription
     * @return list<array{string, int}>
     */
    private static function listenersOf(string|array $subscription): array
    {
        if (is_string($subscription)) {
            return [[$subscription, 0]];
        }

        if ($subscription === []) {
            return [];
        }

        if (is_string($subscription[0] ?? null)) {
            $priority = $subscription[1] ?? 0;

            return [[$subscription[0], is_int($priority) ? $priority : 0]];
        }

        $listeners = [];
        foreach ($subscription as $entry) {
            if (!is_array($entry) || !is_string($entry[0] ?? null)) {
                continue;
            }

            $priority = $entry[1] ?? 0;
            $listeners[] = [$entry[0], is_int($priority) ? $priority : 0];
        }

        return $listeners;
    }

    private function originOf(mixed $listener): string
    {
        if (!$listener instanceof Closure) {
            return self::UNKNOWN_ORIGIN;
        }

        return $this->origins[spl_object_id($listener)] ?? self::UNKNOWN_ORIGIN;
    }

    private function logFailure(DomainEvent $event, string $origin, Throwable $throwable): void
    {
        $this->logger->error('A domain event listener failed.', [
            'event' => $event->name(),
            'origin' => $origin,
            'exception' => $throwable,
        ]);
    }
}
