<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use phpMyFAQ\Event\AsynchronousEventQueue;
use phpMyFAQ\Event\DomainEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use TypeError;

#[CoversClass(PluginSubscriberWiring::class)]
#[CoversClass(TemplateExtensionPoint::class)]
#[UsesClass(DomainEventDispatcher::class)]
#[UsesClass(PluginRegistrations::class)]
#[UsesClass(PluginManifest::class)]
#[UsesClass(PluginCapability::class)]
#[UsesClass(PluginEvent::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginSubscriberWiringTest extends TestCase
{
    use PluginRegistrationsTestTrait;

    private function domainSubscriber(): EventSubscriberInterface
    {
        return new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return ['faq.created' => 'onFaqCreated'];
            }

            public function onFaqCreated(): void
            {
            }
        };
    }

    private function templateSubscriber(string $output, ?\Throwable $failure = null): TemplateExtensionSubscriber
    {
        return new class($output, $failure) implements TemplateExtensionSubscriber {
            public function __construct(
                private readonly string $output,
                private readonly ?\Throwable $failure,
            ) {
            }

            public static function getSubscribedEvents(): array
            {
                return [TemplateExtensionPoint::PageFooter->value => ['onFooter', 5]];
            }

            public function onFooter(PluginEvent $event): void
            {
                if ($this->failure instanceof \Throwable) {
                    throw $this->failure;
                }

                $event->setOutput($this->output);
            }
        };
    }

    public function testDomainSubscribersGoToTheDomainEventDispatcherAndTemplateSubscribersDoNot(): void
    {
        $registrations = new PluginRegistrations(
            manifest: $this->manifest('DemoPlugin', PluginCapability::Subscribers),
            subscribers: [$this->domainSubscriber(), $this->templateSubscriber('x')],
        );

        $symfony = new EventDispatcher();
        $dispatcher = new DomainEventDispatcher(
            $symfony,
            new Logger('test'),
            $this->createStub(AsynchronousEventQueue::class),
        );

        new PluginSubscriberWiring(new Logger('test'))->wireDomainSubscribers(
            ['DemoPlugin' => $registrations],
            $dispatcher,
        );

        self::assertCount(1, $symfony->getListeners('faq.created'));
        self::assertSame([], $symfony->getListeners(TemplateExtensionPoint::PageFooter->value));
    }

    public function testTemplateSubscribersGoToTheSharedDispatcher(): void
    {
        $registrations = new PluginRegistrations(
            manifest: $this->manifest('DemoPlugin', PluginCapability::Subscribers),
            subscribers: [$this->domainSubscriber(), $this->templateSubscriber('<p>footer</p>')],
        );

        $dispatcher = new EventDispatcher();
        new PluginSubscriberWiring(new Logger('test'))->wireTemplateSubscribers(
            ['DemoPlugin' => $registrations],
            $dispatcher,
        );

        self::assertCount(1, $dispatcher->getListeners(TemplateExtensionPoint::PageFooter->value));
        self::assertSame([], $dispatcher->getListeners('faq.created'));
        self::assertSame(5, $dispatcher->getListenerPriority(
            TemplateExtensionPoint::PageFooter->value,
            $dispatcher->getListeners(TemplateExtensionPoint::PageFooter->value)[0],
        ));

        $event = new PluginEvent(null);
        $dispatcher->dispatch($event, TemplateExtensionPoint::PageFooter->value);
        self::assertSame('<p>footer</p>', $event->getOutput());
    }

    public function testAThrowingTemplateListenerIsLoggedAndTheOthersStillRender(): void
    {
        $broken = new PluginRegistrations(
            manifest: $this->manifest('BrokenPlugin', PluginCapability::Subscribers),
            subscribers: [$this->templateSubscriber('', new TypeError('bad type'))],
        );
        $alsoBroken = new PluginRegistrations(
            manifest: $this->manifest('AlsoBroken', PluginCapability::Subscribers),
            subscribers: [$this->templateSubscriber('', new RuntimeException('boom'))],
        );
        $healthy = new PluginRegistrations(
            manifest: $this->manifest('HealthyPlugin', PluginCapability::Subscribers),
            subscribers: [$this->templateSubscriber('ok')],
        );

        $handler = new TestHandler();
        $dispatcher = new EventDispatcher();
        new PluginSubscriberWiring(new Logger('test', [$handler]))->wireTemplateSubscribers(
            ['BrokenPlugin' => $broken, 'AlsoBroken' => $alsoBroken, 'HealthyPlugin' => $healthy],
            $dispatcher,
        );

        $event = new PluginEvent(null);
        $dispatcher->dispatch($event, TemplateExtensionPoint::PageFooter->value);

        self::assertSame('ok', $event->getOutput());
        self::assertTrue($handler->hasRecordThatContains('broken-plugin', Level::Error));
        self::assertTrue($handler->hasRecordThatContains('also-broken', Level::Error));
    }

    public function testADomainSubscriberThatCannotBeAddedIsLoggedAndTheOthersAreStillAdded(): void
    {
        $broken = new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return ['faq.created' => 'missingMethod'];
            }
        };
        $registrations = [
            'BrokenPlugin' => new PluginRegistrations(
                manifest: $this->manifest('BrokenPlugin', PluginCapability::Subscribers),
                subscribers: [$broken],
            ),
            'HealthyPlugin' => new PluginRegistrations(
                manifest: $this->manifest('HealthyPlugin', PluginCapability::Subscribers),
                subscribers: [$this->domainSubscriber()],
            ),
        ];

        $handler = new TestHandler();
        $symfony = new EventDispatcher();
        $dispatcher = new DomainEventDispatcher(
            $symfony,
            new Logger('test'),
            $this->createStub(AsynchronousEventQueue::class),
        );

        new PluginSubscriberWiring(new Logger('test', [$handler]))->wireDomainSubscribers($registrations, $dispatcher);

        self::assertCount(1, $symfony->getListeners('faq.created'));
        self::assertTrue($handler->hasRecordThatContains('broken-plugin', Level::Error));
    }

    /**
     * A subscriber whose getSubscribedEvents() returns (or, for a Throwable, throws) the given value.
     * The declaration is static state of the anonymous class: use one instance per kind in a test.
     */
    private function subscriberDeclaring(mixed $declaration, bool $template = false): EventSubscriberInterface
    {
        if ($template) {
            return new class($declaration) implements TemplateExtensionSubscriber {
                private static mixed $declared = null;

                public function __construct(mixed $declaration)
                {
                    self::$declared = $declaration;
                }

                public static function getSubscribedEvents(): array
                {
                    if (self::$declared instanceof \Throwable) {
                        throw self::$declared;
                    }

                    return self::$declared;
                }

                public function onEvent(object $event): void
                {
                }

                private function hidden(object $event): void
                {
                }
            };
        }

        return new class($declaration) implements EventSubscriberInterface {
            private static mixed $declared = null;

            public function __construct(mixed $declaration)
            {
                self::$declared = $declaration;
            }

            public static function getSubscribedEvents(): array
            {
                if (self::$declared instanceof \Throwable) {
                    throw self::$declared;
                }

                return self::$declared;
            }

            public function onEvent(object $event): void
            {
            }

            private function hidden(object $event): void
            {
            }
        };
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function garbageDeclarations(): array
    {
        return [
            'throws' => [new RuntimeException('getSubscribedEvents exploded')],
            'integer event name' => [[0 => 'onEvent']],
            'empty event name' => [['' => 'onEvent']],
            'method does not exist' => [['faq.created' => 'missing']],
            'method is private' => [['faq.created' => 'hidden']],
            'method name is not a string' => [['faq.created' => [42, 0]]],
            'priority is not an int' => [['faq.created' => ['onEvent', 'high']]],
            'declaration is an int' => [['faq.created' => 5]],
            'list entry is garbage' => [['faq.created' => [['onEvent', 1], 'nonsense']]],
            'second event is garbage' => [['faq.created' => 'onEvent', 'faq.updated' => 'missing']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('garbageDeclarations')]
    public function testAGarbageDeclarationIsRefusedAsAWholeAndLoggedWithPluginAndClass(mixed $declaration): void
    {
        $subscriber = $this->subscriberDeclaring($declaration);
        $registrations = [
            'BrokenPlugin' => new PluginRegistrations(
                manifest: $this->manifest('BrokenPlugin', PluginCapability::Subscribers),
                subscribers: [$subscriber],
            ),
            'HealthyPlugin' => new PluginRegistrations(
                manifest: $this->manifest('HealthyPlugin', PluginCapability::Subscribers),
                subscribers: [$this->domainSubscriber()],
            ),
        ];

        $handler = new TestHandler();
        $symfony = new EventDispatcher();
        $dispatcher = new DomainEventDispatcher(
            $symfony,
            new Logger('test'),
            $this->createStub(AsynchronousEventQueue::class),
        );

        new PluginSubscriberWiring(new Logger('test', [$handler]))->wireDomainSubscribers($registrations, $dispatcher);

        // Nothing of the broken subscriber was added, not even its valid first entry
        self::assertCount(1, $symfony->getListeners('faq.created'));
        self::assertSame([], $symfony->getListeners('faq.updated'));
        self::assertTrue($handler->hasRecordThatContains('broken-plugin', Level::Error));
        self::assertTrue($handler->hasRecordThatContains($subscriber::class, Level::Error));
    }

    public function testADomainSubscriberCannotListenAtATemplateExtensionPoint(): void
    {
        $subscriber = $this->subscriberDeclaring([TemplateExtensionPoint::PageFooter->value => 'onEvent']);
        $registrations = [
            'DemoPlugin' => new PluginRegistrations(
                manifest: $this->manifest('DemoPlugin', PluginCapability::Subscribers),
                subscribers: [$subscriber],
            ),
        ];
        $handler = new TestHandler();
        $symfony = new EventDispatcher();
        $dispatcher = new DomainEventDispatcher(
            $symfony,
            new Logger('test'),
            $this->createStub(AsynchronousEventQueue::class),
        );

        new PluginSubscriberWiring(new Logger('test', [$handler]))->wireDomainSubscribers($registrations, $dispatcher);

        self::assertSame([], $symfony->getListeners(TemplateExtensionPoint::PageFooter->value));
        self::assertTrue($handler->hasRecordThatContains('demo-plugin', Level::Error));
    }

    public function testATemplateSubscriberMayListenAtAPointOfItsOwn(): void
    {
        $subscriber = new class implements TemplateExtensionSubscriber {
            public static function getSubscribedEvents(): array
            {
                return ['hello.world' => 'onHello'];
            }

            public function onHello(PluginEvent $event): void
            {
                $event->setOutput('phpMyFAQ says ' . (string) $event->getData() . '<br>');
            }
        };
        $registrations = [
            'DemoPlugin' => new PluginRegistrations(
                manifest: $this->manifest('DemoPlugin', PluginCapability::Subscribers),
                subscribers: [$subscriber],
            ),
        ];
        $dispatcher = new EventDispatcher();

        $points = new PluginSubscriberWiring(new Logger('test'))->wireTemplateSubscribers($registrations, $dispatcher);

        self::assertSame(['hello.world'], $points);
        $event = new PluginEvent('World');
        $dispatcher->dispatch($event, 'hello.world');
        self::assertSame('phpMyFAQ says World<br>', $event->getOutput());
    }

    public function testATemplateSubscriberCannotListenAtAnUnknownPointOfTheReservedPrefix(): void
    {
        $subscriber = $this->subscriberDeclaring(
            [TemplateExtensionPoint::PageFooter->value => 'onEvent', 'template.does_not_exist' => 'onEvent'],
            template: true,
        );
        $registrations = [
            'DemoPlugin' => new PluginRegistrations(
                manifest: $this->manifest('DemoPlugin', PluginCapability::Subscribers),
                subscribers: [$subscriber],
            ),
        ];
        $handler = new TestHandler();
        $dispatcher = new EventDispatcher();

        $points = new PluginSubscriberWiring(new Logger('test', [$handler]))->wireTemplateSubscribers(
            $registrations,
            $dispatcher,
        );

        self::assertSame([], $points);
        self::assertSame([], $dispatcher->getListeners(TemplateExtensionPoint::PageFooter->value));
        self::assertSame([], $dispatcher->getListeners('template.does_not_exist'));
        self::assertTrue($handler->hasRecordThatContains('demo-plugin', Level::Error));
        self::assertTrue($handler->hasRecordThatContains('template.page.footer', Level::Error));
    }

    public function testATemplateListenerIgnoresAnEventThatIsNoPluginEvent(): void
    {
        $subscriber = new class implements TemplateExtensionSubscriber {
            public static int $calls = 0;

            public static function getSubscribedEvents(): array
            {
                return ['faq.created' => 'onEvent'];
            }

            public function onEvent(PluginEvent $event): void
            {
                ++self::$calls;
            }
        };
        $registrations = [
            'DemoPlugin' => new PluginRegistrations(
                manifest: $this->manifest('DemoPlugin', PluginCapability::Subscribers),
                subscribers: [$subscriber],
            ),
        ];
        $handler = new TestHandler();
        $dispatcher = new EventDispatcher();
        new PluginSubscriberWiring(new Logger('test', [$handler]))->wireTemplateSubscribers($registrations, $dispatcher);
        $domainEvent = new readonly class implements \phpMyFAQ\Event\DomainEvent {
            public function name(): string
            {
                return 'faq.created';
            }

            public function occurredAt(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-13T10:00:00+00:00');
            }

            public function toArray(): array
            {
                return [];
            }

            public static function fromArray(array $payload): static
            {
                return new self();
            }
        };

        $dispatcher->dispatch($domainEvent, 'faq.created');

        self::assertSame(0, $subscriber::$calls);
        self::assertSame([], $handler->getRecords());
    }

    public function testATemplateSubscriberWhoseDeclarationThrowsIsLoggedAndTheOthersAreWired(): void
    {
        $registrations = [
            'BrokenPlugin' => new PluginRegistrations(
                manifest: $this->manifest('BrokenPlugin', PluginCapability::Subscribers),
                subscribers: [$this->subscriberDeclaring(new TypeError('declaration exploded'), template: true)],
            ),
            'HealthyPlugin' => new PluginRegistrations(
                manifest: $this->manifest('HealthyPlugin', PluginCapability::Subscribers),
                subscribers: [$this->templateSubscriber('ok')],
            ),
        ];
        $handler = new TestHandler();
        $dispatcher = new EventDispatcher();

        new PluginSubscriberWiring(new Logger('test', [$handler]))->wireTemplateSubscribers($registrations, $dispatcher);

        $event = new PluginEvent(null);
        $dispatcher->dispatch($event, TemplateExtensionPoint::PageFooter->value);
        self::assertSame('ok', $event->getOutput());
        self::assertTrue($handler->hasRecordThatContains('broken-plugin', Level::Error));
    }

    public function testEchoedOutputOfATemplateListenerIsDiscarded(): void
    {
        $echoing = new class implements TemplateExtensionSubscriber {
            public static function getSubscribedEvents(): array
            {
                return [TemplateExtensionPoint::PageFooter->value => 'onFooter'];
            }

            public function onFooter(PluginEvent $event): void
            {
                echo '<script>alert(1)</script>';
                $event->setOutput('ok');
            }
        };
        $dispatcher = new EventDispatcher();
        new PluginSubscriberWiring(new Logger('test'))->wireTemplateSubscribers(
            [
                'EchoPlugin' => new PluginRegistrations(
                    manifest: $this->manifest('EchoPlugin', PluginCapability::Subscribers),
                    subscribers: [$echoing],
                ),
            ],
            $dispatcher,
        );

        ob_start();
        $event = new PluginEvent(null);
        $dispatcher->dispatch($event, TemplateExtensionPoint::PageFooter->value);
        $printed = (string) ob_get_clean();

        self::assertSame('', $printed);
        self::assertSame('ok', $event->getOutput());
    }

    public function testEveryExtensionPointHasAnUniqueDottedValue(): void
    {
        $values = array_map(static fn(TemplateExtensionPoint $point): string => $point->value, TemplateExtensionPoint::cases());

        self::assertCount(5, $values);
        self::assertSame($values, array_values(array_unique($values)));
        self::assertSame(
            ['template.page.header', 'template.page.footer', 'template.faq.before_answer', 'template.faq.after_answer', 'template.admin.dashboard'],
            $values,
        );
    }
}
