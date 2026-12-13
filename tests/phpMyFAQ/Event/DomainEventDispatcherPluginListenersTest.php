<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

use DateTimeImmutable;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Plugin\PluginEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

#[CoversClass(DomainEventDispatcher::class)]
#[UsesNamespace('phpMyFAQ')]
final class DomainEventDispatcherPluginListenersTest extends TestCase
{
    private EventDispatcher $eventDispatcher;

    private DomainEventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $GLOBALS['pmf_listener_probe'] = [];
        $this->eventDispatcher = new EventDispatcher();
        $this->dispatcher = new DomainEventDispatcher(
            $this->eventDispatcher,
            new class extends AbstractLogger {
                public function log($level, string|Stringable $message, array $context = []): void
                {
                }
            },
            $this->createStub(AsynchronousEventQueue::class),
        );
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pmf_listener_probe']);
    }

    private function faqCreated(): FaqCreated
    {
        return new FaqCreated(7, 'en', 1007, FaqStatus::Draft);
    }

    private function demoEvent(): DomainEvent
    {
        return new class implements DomainEvent {
            public function name(): string
            {
                return 'demo.happened';
            }

            public function occurredAt(): DateTimeImmutable
            {
                return new DateTimeImmutable();
            }

            public function toArray(): array
            {
                return [];
            }

            public static function fromArray(array $payload): static
            {
                return new static();
            }
        };
    }

    private function recordingSubscriber(string $eventName): EventSubscriberInterface
    {
        return new class($eventName) implements EventSubscriberInterface {
            private static string $eventName = '';

            public function __construct(string $eventName)
            {
                self::$eventName = $eventName;
            }

            public static function getSubscribedEvents(): array
            {
                return [self::$eventName => 'onEvent'];
            }

            public function onEvent(object $event): void
            {
                $GLOBALS['pmf_listener_probe'][] = $event::class;
            }
        };
    }

    public function testAPluginListenerReceivesDomainEventsOnly(): void
    {
        $this->dispatcher->addListeners($this->recordingSubscriber('demo.happened'), [['demo.happened', 'onEvent', 0]], 'demo');

        $this->eventDispatcher->dispatch(new PluginEvent(null), 'demo.happened');
        $this->assertSame([], $GLOBALS['pmf_listener_probe'], 'A PluginEvent is not a domain event.');

        $this->dispatcher->dispatch($this->demoEvent());
        $this->assertCount(1, $GLOBALS['pmf_listener_probe'], 'A plugin-defined domain event is delivered.');
    }

    public function testACoreListenerStillReceivesWhateverIsDispatchedUnderItsName(): void
    {
        $this->dispatcher->addSubscriber($this->recordingSubscriber('demo.happened'));

        $this->eventDispatcher->dispatch(new PluginEvent(null), 'demo.happened');

        $this->assertSame([PluginEvent::class], $GLOBALS['pmf_listener_probe']);
    }

    public function testThePluginDecisionDoesNotDependOnTheValueOfTheOrigin(): void
    {
        $echoing = new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return [FaqCreated::NAME => 'onCreated'];
            }

            public function onCreated(object $event): void
            {
                echo 'leaked';
                throw new RuntimeException('plugin listener exploded');
            }
        };

        foreach (['core', 'unknown', 'demo'] as $origin) {
            $dispatcher = new DomainEventDispatcher(new EventDispatcher(), new \Psr\Log\NullLogger(), $this->createStub(AsynchronousEventQueue::class));
            $dispatcher->addListeners($echoing, [[FaqCreated::NAME, 'onCreated', 0]], $origin);

            ob_start();
            $dispatcher->dispatch($this->faqCreated());
            $this->assertSame('', ob_get_clean(), sprintf('Output of a plugin with the slug "%s" must be discarded.', $origin));
        }
    }

    public function testAListThatContainsAnUnusableMethodAddsNothing(): void
    {
        $this->expectException(\Throwable::class);

        try {
            $this->dispatcher->addListeners(
                $this->recordingSubscriber(FaqCreated::NAME),
                [[FaqCreated::NAME, 'onEvent', 0], ['faq.updated', 'missing', 0]],
                'demo',
            );
        } finally {
            $this->assertSame([], $this->eventDispatcher->getListeners(FaqCreated::NAME));
        }
    }

    private function asynchronousSubscriber(bool $throw): EventSubscriberInterface
    {
        return $throw
            ? new class implements EventSubscriberInterface, AsynchronousSubscriber {
                public static function getSubscribedEvents(): array
                {
                    return [FaqCreated::NAME => 'onCreated'];
                }

                public function onCreated(object $event): void
                {
                    echo 'leaked before failing';
                    throw new RuntimeException('async plugin listener exploded');
                }
            }
            : new class implements EventSubscriberInterface, AsynchronousSubscriber {
                public static function getSubscribedEvents(): array
                {
                    return [FaqCreated::NAME => 'onCreated'];
                }

                public function onCreated(object $event): void
                {
                    echo 'leaked';
                    $GLOBALS['pmf_listener_probe'][] = 'delivered';
                }
            };
    }

    public function testAnAsynchronousPluginListenerIsDeliveredWithoutOutput(): void
    {
        $subscriber = $this->asynchronousSubscriber(throw: false);
        $this->dispatcher->addListeners($subscriber, [[FaqCreated::NAME, 'onCreated', 0]], 'demo');

        ob_start();
        $this->dispatcher->deliverQueued(FaqCreated::class, $this->faqCreated()->toArray(), $subscriber::class, 'onCreated');
        $printed = ob_get_clean();

        $this->assertSame('', $printed);
        $this->assertSame(['delivered'], $GLOBALS['pmf_listener_probe']);
    }

    public function testAThrowingAsynchronousPluginListenerStillThrowsToTheQueue(): void
    {
        $subscriber = $this->asynchronousSubscriber(throw: true);
        $this->dispatcher->addListeners($subscriber, [[FaqCreated::NAME, 'onCreated', 0]], 'demo');

        ob_start();
        try {
            $this->dispatcher->deliverQueued(FaqCreated::class, $this->faqCreated()->toArray(), $subscriber::class, 'onCreated');
            $this->fail('The retry policy of the queue needs the exception.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('async plugin listener exploded', $runtimeException->getMessage());
        } finally {
            $this->assertSame('', ob_get_clean());
        }
    }

    public function testALoggerThatThrowsDoesNotMakeDispatchThrow(): void
    {
        $dispatcher = new DomainEventDispatcher(
            $this->eventDispatcher,
            new class extends AbstractLogger {
                public function log($level, string|Stringable $message, array $context = []): void
                {
                    throw new RuntimeException('log handler exploded');
                }
            },
            $this->createStub(AsynchronousEventQueue::class),
        );
        $failing = new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return [FaqCreated::NAME => 'onCreated'];
            }

            public function onCreated(object $event): void
            {
                echo 'discarded, which logs';
                throw new RuntimeException('listener exploded');
            }
        };
        $dispatcher->addListeners($failing, [[FaqCreated::NAME, 'onCreated', 0]], 'demo');
        $healthy = $this->recordingSubscriber(FaqCreated::NAME);
        $dispatcher->addSubscriber($healthy);

        $dispatcher->dispatch($this->faqCreated());

        $this->assertSame([FaqCreated::class], $GLOBALS['pmf_listener_probe']);
    }
}
