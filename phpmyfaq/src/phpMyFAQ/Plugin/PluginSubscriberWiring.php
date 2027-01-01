<?php

/**
 * Puts the subscribers of active plugins on the dispatcher they belong to.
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

namespace phpMyFAQ\Plugin;

use phpMyFAQ\Event\DomainEventDispatcher;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;
use UnexpectedValueException;

/**
 * Template extension subscribers go to the shared Symfony dispatcher, all others to the domain event
 * dispatcher. A subscriber is validated as a whole before anything of it is added, so a broken one
 * leaves no half-wired listeners behind; whatever it throws is logged with plugin and class and
 * never reaches the caller or the other plugins. Plugin code runs with its output discarded.
 */
final readonly class PluginSubscriberWiring
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, PluginRegistrations> $registrations
     */
    public function wireDomainSubscribers(array $registrations, DomainEventDispatcher $dispatcher): void
    {
        foreach ($registrations as $registration) {
            $slug = $registration->manifest->slug();

            foreach ($registration->subscribers as $subscriber) {
                if ($subscriber instanceof TemplateExtensionSubscriber) {
                    continue;
                }

                $this->guarded($slug, $subscriber, static function () use ($subscriber, $dispatcher, $slug): void {
                    // Read once: what is added is exactly what was validated
                    $dispatcher->addListeners(
                        $subscriber,
                        self::declaredListeners($subscriber, template: false),
                        $slug,
                    );
                });
            }
        }
    }

    /**
     * @param array<string, PluginRegistrations> $registrations
     * @return list<string> the names of the points that plugins listen to, core points and their own
     */
    public function wireTemplateSubscribers(array $registrations, EventDispatcherInterface $dispatcher): array
    {
        $points = [];

        foreach ($registrations as $registration) {
            $slug = $registration->manifest->slug();

            foreach ($registration->subscribers as $subscriber) {
                if (!$subscriber instanceof TemplateExtensionSubscriber) {
                    continue;
                }

                $this->guarded($slug, $subscriber, function () use ($subscriber, $dispatcher, $slug, &$points): void {
                    foreach (self::declaredListeners($subscriber, template: true) as [$eventName, $method, $priority]) {
                        $dispatcher->addListener(
                            $eventName,
                            fn(object $event) => $this->callTemplateListener($slug, $subscriber, $method, $event),
                            $priority,
                        );
                        $points[$eventName] = $eventName;
                    }
                });
            }
        }

        return array_values($points);
    }

    /**
     * The listener of one plugin: its output is discarded and a failure is logged, so the others
     * still render.
     */
    private function callTemplateListener(
        string $slug,
        TemplateExtensionSubscriber $subscriber,
        string $method,
        object $event,
    ): void {
        // A point named like a domain event would deliver that event here: it is not for this listener
        if (!$event instanceof PluginEvent) {
            return;
        }

        try {
            PluginOutput::discard($slug, $this->logger, static fn() => new ReflectionMethod(
                $subscriber,
                $method,
            )->invoke($subscriber, $event));
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf(
                    'Plugin "%s" failed in %s::%s() at a template extension point: %s',
                    $slug,
                    $subscriber::class,
                    $method,
                    $throwable->getMessage(),
                ),
                ['plugin' => $slug, 'exception' => $throwable],
            );
        }
    }

    /**
     * @param callable(): void $step
     */
    private function guarded(string $slug, object $subscriber, callable $step): void
    {
        try {
            PluginOutput::discard($slug, $this->logger, $step);
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf(
                    'The subscriber %s of plugin "%s" was not added: %s',
                    $subscriber::class,
                    $slug,
                    $throwable->getMessage(),
                ),
                ['plugin' => $slug, 'exception' => $throwable],
            );
        }
    }

    /**
     * Reads and validates getSubscribedEvents(). It accepts the three shapes of Symfony:
     * 'event' => 'method', 'event' => ['method', priority], 'event' => [['method', priority], ...].
     *
     * Public so that the test utilities of plugin authors apply the very same rules.
     *
     * @return list<array{string, string, int}> event name, method, priority
     * @throws UnexpectedValueException when anything of the declaration is not usable
     */
    public static function declaredListeners(EventSubscriberInterface $subscriber, bool $template): array
    {
        $listeners = [];

        /** @var array<array-key, mixed> $declared a plugin can return anything */
        $declared = $subscriber::getSubscribedEvents();

        foreach (array_keys($declared) as $eventName) {
            if (!is_string($eventName) || $eventName === '') {
                throw new UnexpectedValueException('An event name is not a non-empty string.');
            }

            $point = TemplateExtensionPoint::tryFrom($eventName);
            if ($template && !$point instanceof TemplateExtensionPoint && self::isReserved($eventName)) {
                throw new UnexpectedValueException(sprintf(
                    '"%s" is not a template extension point: the prefix "%s" is reserved for core, use one of %s '
                    . 'or a name of your own.',
                    $eventName,
                    TemplateExtensionPoint::RESERVED_PREFIX,
                    implode(', ', array_column(TemplateExtensionPoint::cases(), 'value')),
                ));
            }

            if (!$template && $point instanceof TemplateExtensionPoint) {
                throw new UnexpectedValueException(sprintf(
                    '"%s" is a template extension point; implement TemplateExtensionSubscriber to listen to it.',
                    $eventName,
                ));
            }

            foreach (self::methodsOf($declared[$eventName]) as [$method, $priority]) {
                if (!is_callable([$subscriber, $method])) {
                    throw new UnexpectedValueException(sprintf(
                        'The listener %s::%s() for "%s" is not a public method.',
                        $subscriber::class,
                        $method,
                        $eventName,
                    ));
                }

                $listeners[] = [$eventName, $method, $priority];
            }
        }

        return $listeners;
    }

    private static function isReserved(string $eventName): bool
    {
        return str_starts_with($eventName, TemplateExtensionPoint::RESERVED_PREFIX);
    }

    /**
     * @return list<array{string, int}>
     */
    private static function methodsOf(mixed $declaration): array
    {
        if (is_string($declaration)) {
            return [[$declaration, 0]];
        }

        if (!is_array($declaration) || $declaration === []) {
            throw new UnexpectedValueException('A listener declaration is neither a method name nor a list.');
        }

        if (is_string($declaration[0] ?? null)) {
            return [[$declaration[0], self::priorityOf($declaration[1] ?? 0)]];
        }

        return array_map(self::entryOf(...), array_values($declaration));
    }

    /**
     * @return array{string, int}
     */
    private static function entryOf(mixed $entry): array
    {
        if (!is_array($entry) || !is_string($entry[0] ?? null)) {
            throw new UnexpectedValueException('A listener declaration does not start with a method name.');
        }

        return [$entry[0], self::priorityOf($entry[1] ?? 0)];
    }

    private static function priorityOf(mixed $priority): int
    {
        if (!is_int($priority)) {
            throw new UnexpectedValueException('A listener priority is not an integer.');
        }

        return $priority;
    }
}
