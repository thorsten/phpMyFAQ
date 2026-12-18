<?php

declare(strict_types=1);

namespace phpMyFAQ\Queue\Handler;

use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\AsynchronousSubscriber;
use phpMyFAQ\Event\EventRecorder;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Event\UndeliverableEvent;
use phpMyFAQ\Queue\Message\DomainEventMessage;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use phpMyFAQ\Queue\Transport\ReservedJob;
use phpMyFAQ\Queue\Worker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

#[CoversClass(DomainEventHandler::class)]
#[UsesNamespace('phpMyFAQ')]
final class DomainEventHandlerTest extends TestCase
{
    public function testTheHandlerDeliversTheEventToTheAsynchronousListener(): void
    {
        $subscriber = new WorkerSideSubscriber();
        $recorder = new EventRecorder();
        $recorder->dispatcher()->addSubscriber($subscriber, 'webhooks');
        $event = new FaqCreated(7, 'en', 1007, FaqStatus::Published);

        new DomainEventHandler($recorder->dispatcher())(new DomainEventMessage(
            FaqCreated::class,
            $event->toArray(),
            WorkerSideSubscriber::class,
            'onFaqCreated',
        ));

        $this->assertCount(1, $subscriber->received);
        $this->assertSame(7, $subscriber->received[0]->faqId);
    }

    public function testAMessageForAnUnknownListenerFailsTheJob(): void
    {
        $this->expectException(UndeliverableEvent::class);

        new DomainEventHandler(new EventRecorder()->dispatcher())(new DomainEventMessage(
            FaqCreated::class,
            [],
            WorkerSideSubscriber::class,
            'onFaqCreated',
        ));
    }

    public function testTheWorkerRunsAQueuedDomainEventJob(): void
    {
        $subscriber = new WorkerSideSubscriber();
        $recorder = new EventRecorder();
        $recorder->dispatcher()->addSubscriber($subscriber, 'webhooks');
        $event = new FaqCreated(9, 'de', 1009, FaqStatus::Draft);

        $body = json_encode([
            'class' => DomainEventMessage::class,
            'payload' => new DomainEventMessage(
                FaqCreated::class,
                $event->toArray(),
                WorkerSideSubscriber::class,
                'onFaqCreated',
            )->toArray(),
        ], JSON_THROW_ON_ERROR);

        $transport = $this->createMock(DatabaseTransport::class);
        $transport->method('reserve')->willReturn(new ReservedJob(5, 'default', $body, [], 0));
        $transport->expects($this->once())->method('acknowledge')->with(5)->willReturn(true);

        $worker = new Worker($transport);
        $worker->registerHandler(DomainEventMessage::class, new DomainEventHandler($recorder->dispatcher()));

        $this->assertTrue($worker->runOnce());
        $this->assertSame(9, $subscriber->received[0]->faqId);
    }
}

final class WorkerSideSubscriber implements EventSubscriberInterface, AsynchronousSubscriber
{
    /** @var list<FaqCreated> */
    public array $received = [];

    public static function getSubscribedEvents(): array
    {
        return [FaqCreated::NAME => 'onFaqCreated'];
    }

    public function onFaqCreated(FaqCreated $event): void
    {
        $this->received[] = $event;
    }
}
