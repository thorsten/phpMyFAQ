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
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-12-13
 */

declare(strict_types=1);

namespace phpMyFAQ\Event;

use Closure;
use phpMyFAQ\Plugin\NonThrowingLogger;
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

    /** @var array<string, array{subscriber: EventSubscriberInterface, methods: list<string>, plugin: ?string}> */
    private array $asynchronousSubscribers = [];

    private readonly LoggerInterface $logger;

    /**
     * Logging happens while a login or a write is in progress and while plugin output is cleaned up:
     * a log handler that throws must never turn a successful listener into a failure.
     */
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        LoggerInterface $logger,
        private readonly AsynchronousEventQueue $queue,
    ) {
        $this->logger = new NonThrowingLogger($logger);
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
            try {
                $listener($event, $event->name(), $this->eventDispatcher);
            } catch (Throwable $throwable) {
                $this->logFailure($event, $this->originOf($listener), $throwable);
            }
        }
    }

    /**
     * Adds the subscriber of the core. Plugins use addListeners().
     *
     * @param string $origin only used to name the listener in the log
     */
    public function addSubscriber(EventSubscriberInterface $subscriber, string $origin = self::CORE_ORIGIN): void
    {
        foreach ($subscriber::getSubscribedEvents() as $eventName => $subscription) {
            foreach (self::listenersOf($subscription) as [$method, $priority]) {
                if ($subscriber instanceof AsynchronousSubscriber) {
                    $this->rememberAsynchronous($subscriber, $method, null);
                }

                $listener = $subscriber instanceof AsynchronousSubscriber
                    ? $this->queueingListener($subscriber, $method)
                    : $this->methodListener($subscriber, $method);

                $this->origins[spl_object_id($listener)] = $origin;
                $this->eventDispatcher->addListener($eventName, $listener, $priority);
            }
        }
    }

    /**
     * Adds listeners a plugin declared, exactly as validated by the caller; getSubscribedEvents() is
     * not asked again. All of them are added or, when one cannot be built, none. A listener added
     * here is called for domain events only, whatever name it listens to (other code dispatches
     * other kinds of events under names a plugin can choose too), and what it prints is discarded.
     *
     * @param list<array{string, string, int}> $listeners event name, method, priority
     * @param string $origin the plugin slug; only used to name the listener in the log
     */
    public function addListeners(EventSubscriberInterface $subscriber, array $listeners, string $origin): void
    {
        $prepared = [];
        foreach ($listeners as [$eventName, $method, $priority]) {
            $target = $subscriber instanceof AsynchronousSubscriber
                ? $this->queueingListener($subscriber, $method)
                : $this->methodListener($subscriber, $method);

            $prepared[] = [$eventName, $method, $priority, $this->pluginListener($target, $origin)];
        }

        foreach ($prepared as [$eventName, $method, $priority, $listener]) {
            if ($subscriber instanceof AsynchronousSubscriber) {
                $this->rememberAsynchronous($subscriber, $method, $origin);
            }

            $this->origins[spl_object_id($listener)] = $origin;
            $this->eventDispatcher->addListener($eventName, $listener, $priority);
        }
    }

    private function pluginListener(Closure $target, string $origin): Closure
    {
        return function (object $event, mixed ...$arguments) use ($target, $origin): void {
            if (!$event instanceof DomainEvent) {
                return;
            }

            PluginOutput::discard($origin, $this->logger, static fn() => $target($event, ...$arguments));
        };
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
        $listener = $this->methodListener($registration['subscriber'], $method);
        $plugin = $registration['plugin'];
        if ($plugin === null) {
            $listener($event);

            return;
        }

        // The worker and the cron endpoint have no output buffering of their own
        PluginOutput::discard($plugin, $this->logger, static fn() => $listener($event));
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
        return function (DomainEvent $event) use ($subscriber, $method): void {
            $this->queue->enqueue($event, $subscriber::class, $method);
        };
    }

    private function rememberAsynchronous(
        EventSubscriberInterface&AsynchronousSubscriber $subscriber,
        string $method,
        ?string $plugin,
    ): void {
        $this->asynchronousSubscribers[$subscriber::class] ??= [
            'subscriber' => $subscriber,
            'methods' => [],
            'plugin' => $plugin,
        ];
        $this->asynchronousSubscribers[$subscriber::class]['methods'][] = $method;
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
