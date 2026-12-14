<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Queue\DatabaseMessageBus;
use phpMyFAQ\Queue\Message\DomainEventMessage;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueuedEvents::class)]
#[CoversClass(DomainEventMessage::class)]
#[UsesNamespace('phpMyFAQ')]
final class QueuedEventsTest extends TestCase
{
    public function testTheEventGoesOntoTheDefaultQueueAsADomainEventMessage(): void
    {
        $event = new FaqCreated(7, 'en', 1007, FaqStatus::Published, EventSamples::at());

        $transport = $this->createMock(DatabaseTransport::class);
        $transport
            ->expects($this->once())
            ->method('enqueue')
            ->with(
                $this->callback(static function (string $body) use ($event): bool {
                    $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

                    return (
                        $decoded['class'] === DomainEventMessage::class
                        && $decoded['payload'] === [
                            'eventClass' => FaqCreated::class,
                            'payload' => $event->toArray(),
                            'subscriberClass' => 'Acme\\WebhookSubscriber',
                            'method' => 'onFaqCreated',
                        ]
                    );
                }),
                [],
                'default',
            )
            ->willReturn(1);

        new QueuedEvents(new DatabaseMessageBus($transport))->enqueue(
            $event,
            'Acme\\WebhookSubscriber',
            'onFaqCreated',
        );
    }

    public function testTheMessageSurvivesTheRoundTripThroughAnArray(): void
    {
        $message = new DomainEventMessage(FaqCreated::class, ['faqId' => 7], 'Acme\\WebhookSubscriber', 'onFaqCreated');

        $restored = DomainEventMessage::fromArray($message->toArray());

        $this->assertEquals($message, $restored);
    }

    public function testAMessageWithMissingFieldsIsRestoredWithEmptyValues(): void
    {
        $restored = DomainEventMessage::fromArray(['payload' => 'not an array']);

        $this->assertSame('', $restored->eventClass);
        $this->assertSame([], $restored->payload);
        $this->assertSame('', $restored->subscriberClass);
        $this->assertSame('', $restored->method);
    }

    public function testOnlyPayloadKeysThatAreNamesAreRestored(): void
    {
        $restored = DomainEventMessage::fromArray(['payload' => ['faqId' => 7, 5 => 'positional', 'language' => 'en']]);

        $this->assertSame(['faqId' => 7, 'language' => 'en'], $restored->payload);
    }
}
