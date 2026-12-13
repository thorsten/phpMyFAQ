<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\Testing;

use DateTimeImmutable;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecordingEventDispatcher::class)]
#[UsesNamespace('phpMyFAQ')]
final class RecordingEventDispatcherTest extends TestCase
{
    use TestDatabaseTrait;

    public function testItReplacesTheDispatcherOfAConfiguration(): void
    {
        $configuration = $this->createTestConfiguration();
        $dispatcher = new RecordingEventDispatcher();
        $event = self::event('first.happened');

        $configuration->setDomainEventDispatcher($dispatcher);
        $configuration->getDomainEventDispatcher()->dispatch($event);

        $this->assertSame([$event], $dispatcher->dispatched());
    }

    public function testItRecordsEventsInDispatchOrder(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $first = self::event('first.happened');
        $second = self::event('second.happened');

        $dispatcher->dispatch($first);
        $dispatcher->dispatch($second);

        $this->assertSame([$first, $second], $dispatcher->dispatched());
    }

    public function testAssertDispatchedPassesForTheRecordedClass(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $event = self::event('first.happened');
        $dispatcher->dispatch($event);

        $dispatcher->assertDispatched($event::class);
    }

    public function testAssertDispatchedFailsWhenTheCountDiffers(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $event = self::event('first.happened');
        $dispatcher->dispatch($event);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('to be dispatched 2 time(s), it was dispatched 1 time(s)');
        $dispatcher->assertDispatched($event::class, 2);
    }

    public function testAssertNotDispatchedFailsForARecordedClass(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $event = self::event('first.happened');
        $dispatcher->dispatch($event);

        $this->expectException(AssertionFailedError::class);
        $dispatcher->assertNotDispatched($event::class);
    }

    public function testAssertNothingDispatchedPassesOnAFreshDispatcher(): void
    {
        new RecordingEventDispatcher()->assertNothingDispatched();
        $this->addToAssertionCount(1);
    }

    public function testAssertNothingDispatchedNamesWhatWasDispatched(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $dispatcher->dispatch(self::event('first.happened'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('first.happened');
        $dispatcher->assertNothingDispatched();
    }

    private static function event(string $name): DomainEvent
    {
        return new readonly class($name) implements DomainEvent {
            public function __construct(
                private string $eventName,
            ) {
            }

            public function name(): string
            {
                return $this->eventName;
            }

            public function occurredAt(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-13T10:00:00+00:00');
            }

            public function toArray(): array
            {
                return ['occurredAt' => '2026-12-13T10:00:00+00:00'];
            }

            public static function fromArray(array $payload): static
            {
                return new self('rebuilt');
            }
        };
    }
}
