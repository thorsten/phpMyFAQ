<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

use phpMyFAQ\Event\Question\QuestionSubmitted;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[CoversNamespace('phpMyFAQ\Event')]
#[UsesNamespace('phpMyFAQ')]
final class DomainEventContractTest extends TestCase
{
    /**
     * @return iterable<string, array{DomainEvent}>
     */
    public static function events(): iterable
    {
        foreach (EventSamples::all() as $event) {
            yield $event::class => [$event];
        }
    }

    public function testEveryEventClassHasASample(): void
    {
        $sampled = array_map(static fn(DomainEvent $event): string => $event::class, EventSamples::all());
        sort($sampled);

        $this->assertSame(EventCatalogue::classes(), $sampled);
    }

    public function testEventNamesAreUnique(): void
    {
        $names = array_map(static fn(DomainEvent $event): string => $event->name(), EventSamples::all());

        $this->assertSame($names, array_values(array_unique($names)));
    }

    #[DataProvider('events')]
    public function testTheNameFollowsTheConventionAndEqualsTheConstant(DomainEvent $event): void
    {
        $this->assertMatchesRegularExpression('/^[a-z]+\.[a-z]+(_[a-z]+)*(\.v[0-9]+)?$/', $event->name());
        $this->assertSame(constant($event::class . '::NAME'), $event->name());
    }

    #[DataProvider('events')]
    public function testTheClassIsFinalAndReadonly(DomainEvent $event): void
    {
        $class = new ReflectionClass($event);

        $this->assertTrue($class->isFinal());
        $this->assertTrue($class->isReadOnly());
    }

    #[DataProvider('events')]
    public function testTheEventSurvivesTheRoundTripThroughAnArray(DomainEvent $event): void
    {
        $payload = $event->toArray();

        $this->assertSame(EventSamples::at()->format(DATE_ATOM), $payload['occurredAt']);
        $this->assertSame($payload, json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true));
        $this->assertEquals($event, $event::fromArray($payload));
        $this->assertSame($payload, $event::fromArray($payload)->toArray());
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function brokenKeys(): iterable
    {
        yield 'missing key' => ['faqId', null];
        yield 'wrong type' => ['faqId', 'seven'];
        yield 'unknown status' => ['status', 'archived'];
        yield 'malformed time' => ['occurredAt', 'garbage'];
        yield 'time of wrong type' => ['occurredAt', 12345];
    }

    #[DataProvider('brokenKeys')]
    public function testAnInvalidPayloadIsRejected(string $key, mixed $value): void
    {
        $payload = EventSamples::all()[0]->toArray();
        if ($key === 'faqId' && $value === null) {
            unset($payload[$key]);
        } else {
            $payload[$key] = $value;
        }

        $this->expectException(InvalidEventPayload::class);
        $this->expectExceptionMessage('"' . $key . '"');

        EventSamples::all()[0]::fromArray($payload);
    }

    public function testABooleanThatIsNotABooleanIsRejected(): void
    {
        $payload = new QuestionSubmitted(5, 'en', 3, true, EventSamples::at())->toArray();
        $payload['visible'] = 'yes';

        $this->expectException(InvalidEventPayload::class);
        $this->expectExceptionMessage('"visible"');

        QuestionSubmitted::fromArray($payload);
    }

    public function testTheMessageNamesTheEvent(): void
    {
        $this->expectExceptionMessage('Event "faq.created"');

        EventSamples::all()[0]::fromArray([]);
    }
}
