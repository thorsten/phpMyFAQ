<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Faq\FaqCreated;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use TypeError;

#[CoversClass(DomainEventDispatcher::class)]
#[CoversClass(UndeliverableEvent::class)]
#[UsesNamespace('phpMyFAQ')]
final class DomainEventDispatcherTest extends TestCase
{
    private EventDispatcher $eventDispatcher;

    /** @var list<array{message: string, context: array<string, mixed>}> */
    private array $errors = [];

    /** @var list<array{event: DomainEvent, subscriber: string, method: string}> */
    private array $queued = [];

    private bool $queueIsBroken = false;

    private DomainEventDispatcher $dispatcher;

    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->eventDispatcher = new EventDispatcher();

        $logger = new class($this->errors) extends AbstractLogger {
            /**
             * @param list<array{message: string, context: array<string, mixed>}> $errors
             */
            public function __construct(
                private array &$errors,
            ) {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->errors[] = ['message' => (string) $message, 'context' => $context];
                }
            }
        };

        $this->logger = $logger;

        $queue = new class($this->queued, $this->queueIsBroken) implements AsynchronousEventQueue {
            /**
             * @param list<array{event: DomainEvent, subscriber: string, method: string}> $queued
             */
            public function __construct(
                private array &$queued,
                private bool &$broken,
            ) {
            }

            public function enqueue(DomainEvent $event, string $subscriberClass, string $method): void
            {
                if ($this->broken) {
                    throw new RuntimeException('Unable to enqueue job: database is gone');
                }

                $this->queued[] = ['event' => $event, 'subscriber' => $subscriberClass, 'method' => $method];
            }
        };

        $this->dispatcher = new DomainEventDispatcher($this->eventDispatcher, $logger, $queue);
    }

    private function event(): FaqCreated
    {
        return new FaqCreated(7, 'en', 1007, FaqStatus::Draft);
    }

    public function testASynchronousSubscriberReceivesTheEvent(): void
    {
        $subscriber = new RecordingSubscriber();
        $this->dispatcher->addSubscriber($subscriber, 'reading-time');

        $event = $this->event();
        $this->dispatcher->dispatch($event);

        $this->assertSame([$event], $subscriber->received);
        $this->assertSame([], $this->errors);
    }

    public function testAnEventWithoutListenersIsDispatchedSilently(): void
    {
        $this->dispatcher->dispatch($this->event());

        $this->assertSame([], $this->errors);
        $this->assertSame([], $this->queued);
    }

    public function testAThrowingListenerIsLoggedWithItsOriginAndTheNextListenerStillRuns(): void
    {
        $this->dispatcher->addSubscriber(new FailingSubscriber(new RuntimeException('boom')), 'broken-plugin');
        $healthy = new RecordingSubscriber();
        $this->dispatcher->addSubscriber($healthy, 'core');

        $this->dispatcher->dispatch($this->event());

        $this->assertCount(1, $healthy->received);
        $this->assertCount(1, $this->errors);
        $this->assertSame('faq.created', $this->errors[0]['context']['event']);
        $this->assertSame('broken-plugin', $this->errors[0]['context']['origin']);
        $this->assertInstanceOf(RuntimeException::class, $this->errors[0]['context']['exception']);
    }

    public function testAListenerThatRaisesAnErrorInsteadOfAnExceptionIsIsolatedToo(): void
    {
        $this->dispatcher->addSubscriber(new FailingSubscriber(new TypeError('wrong type')), 'broken-plugin');
        $healthy = new RecordingSubscriber();
        $this->dispatcher->addSubscriber($healthy);

        $this->dispatcher->dispatch($this->event());

        $this->assertCount(1, $healthy->received);
        $this->assertInstanceOf(TypeError::class, $this->errors[0]['context']['exception']);
    }

    public function testAListenerAddedDirectlyToTheSymfonyDispatcherIsCalledAndIsolated(): void
    {
        $calls = 0;
        $this->eventDispatcher->addListener(FaqCreated::NAME, static function () use (&$calls): void {
            ++$calls;
            throw new RuntimeException('legacy listener');
        });

        $this->dispatcher->dispatch($this->event());

        $this->assertSame(1, $calls);
        $this->assertSame('unknown', $this->errors[0]['context']['origin']);
    }

    public function testAListenerOfAnotherKindThanAClosureIsIsolatedWithAnUnknownOrigin(): void
    {
        $this->eventDispatcher->addListener(FaqCreated::NAME, new class {
            public function __invoke(): void
            {
                throw new RuntimeException('callable listener');
            }
        });

        $this->dispatcher->dispatch($this->event());

        $this->assertCount(1, $this->errors);
        $this->assertSame('unknown', $this->errors[0]['context']['origin']);
    }

    public function testADispatcherThatCannotListTheListenersIsLoggedAndNeverThrows(): void
    {
        $broken = $this->createStub(\Symfony\Component\EventDispatcher\EventDispatcherInterface::class);
        $broken->method('getListeners')->willThrowException(new RuntimeException('listener index is corrupt'));
        $dispatcher = new DomainEventDispatcher($broken, $this->logger, $this->createStub(AsynchronousEventQueue::class));

        $dispatcher->dispatch($this->event());

        $this->assertCount(1, $this->errors);
        $this->assertSame('unknown', $this->errors[0]['context']['origin']);
        $this->assertSame('listener index is corrupt', $this->errors[0]['context']['exception']->getMessage());
    }

    public function testEverySupportedFormOfASubscriptionIsReadAndAnythingElseIsSkipped(): void
    {
        $this->dispatcher->addSubscriber(new OddSubscriptionsSubscriber(), 'odd');

        $this->dispatcher->dispatch($this->event());

        $this->assertSame([], $this->errors);
        $this->assertCount(1, $this->eventDispatcher->getListeners(FaqCreated::NAME));
        $this->assertSame([], $this->eventDispatcher->getListeners('faq.nothing'));
    }

    public function testListenersRunInPriorityOrder(): void
    {
        $order = [];
        $this->dispatcher->addSubscriber(new PrioritizedSubscriber($order), 'core');

        $this->dispatcher->dispatch($this->event());

        $this->assertSame(['first', 'second', 'third'], $order);
    }

    public function testAnAsynchronousSubscriberIsQueuedInsteadOfCalled(): void
    {
        $subscriber = new QueuedSubscriber();
        $this->dispatcher->addSubscriber($subscriber, 'webhooks');

        $event = $this->event();
        $this->dispatcher->dispatch($event);

        $this->assertSame([], $subscriber->received);
        $this->assertSame(
            [['event' => $event, 'subscriber' => QueuedSubscriber::class, 'method' => 'onFaqCreated']],
            $this->queued,
        );
    }

    public function testAQueueThatCannotTakeTheEventIsLoggedAndDoesNotBreakTheDispatch(): void
    {
        $this->queueIsBroken = true;
        $this->dispatcher->addSubscriber(new QueuedSubscriber(), 'webhooks');
        $healthy = new RecordingSubscriber();
        $this->dispatcher->addSubscriber($healthy);

        $this->dispatcher->dispatch($this->event());

        $this->assertCount(1, $healthy->received);
        $this->assertSame('webhooks', $this->errors[0]['context']['origin']);
    }

    public function testAQueuedEventIsDeliveredToTheAsynchronousListener(): void
    {
        $subscriber = new QueuedSubscriber();
        $this->dispatcher->addSubscriber($subscriber, 'webhooks');
        $event = $this->event();

        $this->dispatcher->deliverQueued(FaqCreated::class, $event->toArray(), QueuedSubscriber::class, 'onFaqCreated');

        $this->assertCount(1, $subscriber->received);
        $this->assertSame($event->toArray(), $subscriber->received[0]->toArray());
    }

    public function testAFailingAsynchronousListenerLetsItsExceptionPassSoTheJobIsRetried(): void
    {
        $subscriber = new QueuedSubscriber(new RuntimeException('endpoint down'));
        $this->dispatcher->addSubscriber($subscriber, 'webhooks');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('endpoint down');

        $this->dispatcher->deliverQueued(
            FaqCreated::class,
            $this->event()->toArray(),
            QueuedSubscriber::class,
            'onFaqCreated',
        );
    }

    public function testAQueuedEventForAnUnknownSubscriberIsRefused(): void
    {
        $this->expectException(UndeliverableEvent::class);
        $this->expectExceptionMessage(QueuedSubscriber::class);

        $this->dispatcher->deliverQueued(
            FaqCreated::class,
            $this->event()->toArray(),
            QueuedSubscriber::class,
            'onFaqCreated',
        );
    }

    public function testAQueuedEventForAMethodThatIsNotAListenerIsRefused(): void
    {
        $this->dispatcher->addSubscriber(new QueuedSubscriber(), 'webhooks');

        $this->expectException(UndeliverableEvent::class);
        $this->expectExceptionMessage('getSubscribedEvents');

        $this->dispatcher->deliverQueued(
            FaqCreated::class,
            $this->event()->toArray(),
            QueuedSubscriber::class,
            'getSubscribedEvents',
        );
    }

    public function testAQueuedEventOfAClassThatIsNoDomainEventIsRefused(): void
    {
        $this->dispatcher->addSubscriber(new QueuedSubscriber(), 'webhooks');

        $this->expectException(UndeliverableEvent::class);
        $this->expectExceptionMessage('stdClass');

        $this->dispatcher->deliverQueued('stdClass', [], QueuedSubscriber::class, 'onFaqCreated');
    }
}

final class RecordingSubscriber implements EventSubscriberInterface
{
    /** @var list<DomainEvent> */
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

final class OddSubscriptionsSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            FaqCreated::NAME => [['onFaqCreated', 'not a priority'], 'not a listener', [42]],
            'faq.nothing' => [],
        ];
    }

    public function onFaqCreated(FaqCreated $event): void
    {
    }
}

final class FailingSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly \Throwable $failure,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Runs before the default priority 0, so the healthy subscriber comes after the failure.
        return [FaqCreated::NAME => ['onFaqCreated', 10]];
    }

    public function onFaqCreated(): void
    {
        throw $this->failure;
    }
}

final class PrioritizedSubscriber implements EventSubscriberInterface
{
    /**
     * @param list<string> $order
     */
    public function __construct(
        private array &$order,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [FaqCreated::NAME => [['third', -5], ['first', 5], ['second']]];
    }

    public function first(): void
    {
        $this->order[] = 'first';
    }

    public function second(): void
    {
        $this->order[] = 'second';
    }

    public function third(): void
    {
        $this->order[] = 'third';
    }
}

final class QueuedSubscriber implements EventSubscriberInterface, AsynchronousSubscriber
{
    /** @var list<FaqCreated> */
    public array $received = [];

    public function __construct(
        private readonly ?\Throwable $failure = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [FaqCreated::NAME => 'onFaqCreated'];
    }

    public function onFaqCreated(FaqCreated $event): void
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }

        $this->received[] = $event;
    }
}
