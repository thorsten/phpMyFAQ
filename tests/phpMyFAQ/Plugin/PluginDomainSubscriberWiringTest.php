<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\AsynchronousSubscriber;
use phpMyFAQ\Event\DomainEventDispatcher;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\Event\UndeliverableEvent;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

#[CoversClass(Configuration::class)]
#[CoversClass(PluginSubscriberWiring::class)]
#[CoversClass(DomainEventDispatcher::class)]
#[CoversClass(PluginManager::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginDomainSubscriberWiringTest extends TestCase
{
    use PluginFixtures;
    use PluginRegistrationsTestTrait;
    use SqliteDatabaseType;
    use TestDatabaseTrait;

    private Configuration $configuration;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configuration = $this->createTestConfiguration();
        $this->log = new TestHandler();
        $this->configuration->getLogger()->pushHandler($this->log);
        $GLOBALS['pmf_wiring_probe'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pmf_wiring_probe']);

        parent::tearDown();
    }

    private function usePluginManager(object $pluginManager): void
    {
        $config = new ReflectionProperty(Configuration::class, 'config');
        $config->setValue($this->configuration, [
            ...$config->getValue($this->configuration),
            'core.pluginManager' => $pluginManager,
        ]);
    }

    private function registered(EventSubscriberInterface ...$subscribers): PluginRegistrations
    {
        return new PluginRegistrations(
            manifest: $this->manifest($this->uniquePluginName('Probe'), PluginCapability::Subscribers),
            subscribers: array_values($subscribers),
        );
    }

    private function faqCreated(): FaqCreated
    {
        return new FaqCreated(7, 'en', 1007, FaqStatus::Draft);
    }

    /**
     * A core listener, as every core subscriber is: on the shared dispatcher. Returns the received events.
     *
     * @return \ArrayObject<int, FaqCreated>
     */
    private function listenAsCore(): \ArrayObject
    {
        /** @var \ArrayObject<int, FaqCreated> $received */
        $received = new \ArrayObject();
        $this->configuration->getEventDispatcher()->addListener(
            FaqCreated::NAME,
            static function (FaqCreated $event) use ($received): void {
                $received[] = $event;
            },
        );

        return $received;
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function garbageDeclarations(): array
    {
        return [
            'throws' => [new RuntimeException('getSubscribedEvents exploded')],
            'not an array' => ['faq.created'],
            'integer event name' => [[0 => 'onEvent']],
            'method does not exist' => [[FaqCreated::NAME => 'missing']],
            'not callable' => [[FaqCreated::NAME => [42, 0]]],
            'priority is not an int' => [[FaqCreated::NAME => ['onEvent', 'high']]],
        ];
    }

    #[DataProvider('garbageDeclarations')]
    public function testAPluginSubscriberWithAGarbageDeclarationLeavesAWorkingDispatcher(mixed $declaration): void
    {
        $subscriber = new class($declaration) implements EventSubscriberInterface {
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

                // Returned as is, also when it is not an array: a plugin can do that
                return self::$declared; // @phpstan-ignore-line
            }

            public function onEvent(object $event): void
            {
            }
        };
        $this->usePluginManager($this->pluginManagerWith($this->registered($subscriber)));
        $received = $this->listenAsCore();

        $dispatcher = $this->configuration->getDomainEventDispatcher();
        $dispatcher->dispatch($this->faqCreated());

        $this->assertInstanceOf(DomainEventDispatcher::class, $dispatcher);
        $this->assertCount(1, $received);
        $this->assertSame($dispatcher, $this->configuration->getDomainEventDispatcher());
    }

    public function testAPluginManagerWhoseRegistrationsThrowLeavesAWorkingDispatcher(): void
    {
        $pluginManager = $this->createStub(PluginManager::class);
        $pluginManager->method('registrations')->willThrowException(new \Error('registry exploded'));
        $this->usePluginManager($pluginManager);
        $received = $this->listenAsCore();

        $dispatcher = $this->configuration->getDomainEventDispatcher();
        $dispatcher->dispatch($this->faqCreated());

        $this->assertCount(1, $received);
        $this->assertTrue($this->log->hasErrorThatContains('registry exploded'));
        $this->assertSame($dispatcher, $this->configuration->getDomainEventDispatcher(), 'Kept: no retry per dispatch.');
    }

    public function testAConfigurationWithoutAPluginManagerStillDispatches(): void
    {
        $config = new ReflectionProperty(Configuration::class, 'config');
        $values = $config->getValue($this->configuration);
        unset($values['core.pluginManager']);
        $config->setValue($this->configuration, $values);
        $received = $this->listenAsCore();

        $this->configuration->getDomainEventDispatcher()->dispatch($this->faqCreated());

        $this->assertCount(1, $received);
    }

    public function testASubscriberThatAsksForTheDispatcherWhileItIsDeclaredDoesNotRecurse(): void
    {
        $subscriber = new class implements EventSubscriberInterface {
            public static int $asked = 0;

            public static function getSubscribedEvents(): array
            {
                ++self::$asked;
                $GLOBALS['pmf_wiring_probe'][] = Configuration::getConfigurationInstance()->getDomainEventDispatcher();

                return [FaqCreated::NAME => 'onCreated'];
            }

            public function onCreated(object $event): void
            {
                $GLOBALS['pmf_wiring_probe']['handled'] = true;
            }
        };
        $this->usePluginManager($this->pluginManagerWith($this->registered($subscriber)));

        $dispatcher = $this->configuration->getDomainEventDispatcher();
        $dispatcher->dispatch($this->faqCreated());

        $this->assertGreaterThan(0, $subscriber::$asked);
        $this->assertTrue($GLOBALS['pmf_wiring_probe']['handled'] ?? false);
        $this->assertSame($dispatcher, $this->configuration->getDomainEventDispatcher());
        // What the nested asks got is a bare dispatcher that was never kept
        foreach ($GLOBALS['pmf_wiring_probe'] as $key => $nested) {
            if ($key === 'handled') {
                continue;
            }

            $this->assertNotSame($dispatcher, $nested);
        }
    }

    public function testAPluginWhoseRegisterAsksForTheDispatcherDoesNotLeaveItWithoutItsSubscribers(): void
    {
        $name = $this->uniquePluginName();
        $manifest = $this->writePlugin(
            $name,
            ['capabilities' => ['subscribers']],
            register: <<<'CODE'
                $GLOBALS['pmf_wiring_probe']['during'] =
                    \phpMyFAQ\Configuration::getConfigurationInstance()->getDomainEventDispatcher();
                $registrar->addSubscriber(new LateSubscriber());
                CODE,
            files: ['LateSubscriber.php' => <<<PHP
                <?php

                declare(strict_types=1);

                namespace phpMyFAQ\\Plugin\\{$name};

                use Symfony\\Component\\EventDispatcher\\EventSubscriberInterface;

                final class LateSubscriber implements EventSubscriberInterface
                {
                    public static function getSubscribedEvents(): array
                    {
                        return ['faq.created' => 'onCreated'];
                    }

                    public function onCreated(object \$event): void
                    {
                        \$GLOBALS['pmf_wiring_probe']['handled'] = true;
                    }
                }
                PHP],
        );
        (new PluginRepository($this->configuration))->add($manifest->name, $manifest->version, $manifest->hash());
        (new PluginRepository($this->configuration))->changeState($manifest->name, PluginState::Active);
        $pluginManager = new PluginManager(
            $this->configuration,
            $this->pluginRoot,
            '4.3.0',
            $this->configuration->getEventDispatcher(),
        );
        $this->usePluginManager($pluginManager);

        // The loading starts somewhere else (a template), not at the dispatcher
        $pluginManager->loadPlugins();
        $dispatcher = $this->configuration->getDomainEventDispatcher();
        $dispatcher->dispatch($this->faqCreated());

        $this->assertArrayHasKey('during', $GLOBALS['pmf_wiring_probe']);
        $this->assertNotSame($dispatcher, $GLOBALS['pmf_wiring_probe']['during']);
        $this->assertTrue($GLOBALS['pmf_wiring_probe']['handled'] ?? false);
        $this->assertSame($dispatcher, $this->configuration->getDomainEventDispatcher());
    }

    public function testAPluginListenerThatEchoesAndThrowsIsIsolatedAndTheOthersStillRun(): void
    {
        $breaking = new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return [FaqCreated::NAME => 'onCreated'];
            }

            public function onCreated(object $event): void
            {
                echo '<b>leaked</b>';

                throw new \TypeError('plugin listener exploded');
            }
        };
        $echoing = new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return [FaqCreated::NAME => 'onCreated'];
            }

            public function onCreated(object $event): void
            {
                echo 'also leaked';
                $GLOBALS['pmf_wiring_probe']['echoing'] = true;
            }
        };
        $this->usePluginManager($this->pluginManagerWith($this->registered($breaking), $this->registered($echoing)));
        $received = $this->listenAsCore();

        ob_start();
        $this->configuration->getDomainEventDispatcher()->dispatch($this->faqCreated());
        $printed = (string) ob_get_clean();

        $this->assertSame('', $printed);
        $this->assertCount(1, $received);
        $this->assertTrue($GLOBALS['pmf_wiring_probe']['echoing'] ?? false);
        $this->assertTrue($this->log->hasErrorThatContains('A domain event listener failed.'));
        $logged = array_filter(
            $this->log->getRecords(),
            static fn($record): bool => ($record->context['origin'] ?? '') !== '' && $record->level === Level::Error,
        );
        $this->assertNotSame([], $logged);
    }

    public function testAnAsynchronousPluginSubscriberIsDeliveredOnlyWhileItIsWired(): void
    {
        $queued = new class implements EventSubscriberInterface, AsynchronousSubscriber {
            public static function getSubscribedEvents(): array
            {
                return [FaqCreated::NAME => 'onCreated'];
            }

            public function onCreated(object $event): void
            {
                $GLOBALS['pmf_wiring_probe']['delivered'] = $event::class;
            }
        };
        $this->usePluginManager($this->pluginManagerWith($this->registered($queued)));
        $dispatcher = $this->configuration->getDomainEventDispatcher();
        $this->assertInstanceOf(DomainEventDispatcher::class, $dispatcher);
        $payload = $this->faqCreated()->toArray();

        // The worker builds its dispatcher the same way: the plugin is wired, so the job is delivered
        $dispatcher->deliverQueued(FaqCreated::class, $payload, $queued::class, 'onCreated');
        $this->assertSame(FaqCreated::class, $GLOBALS['pmf_wiring_probe']['delivered'] ?? null);

        // The plugin is not active (not wired) in this process: the job is refused, nothing runs
        unset($GLOBALS['pmf_wiring_probe']['delivered']);
        $other = $this->createTestConfiguration();
        $this->assertInstanceOf(DomainEventDispatcher::class, $other->getDomainEventDispatcher());
        try {
            $other->getDomainEventDispatcher()->deliverQueued(FaqCreated::class, $payload, $queued::class, 'onCreated');
            $this->fail('A job for an unwired plugin must be refused.');
        } catch (UndeliverableEvent) {
            $this->assertArrayNotHasKey('delivered', $GLOBALS['pmf_wiring_probe']);
        }
    }

    public function testAQueuedPayloadCannotNameAClassToInstantiate(): void
    {
        $dispatcher = $this->configuration->getDomainEventDispatcher();
        $this->assertInstanceOf(DomainEventDispatcher::class, $dispatcher);
        $trap = new class {
            public static bool $constructed = false;

            public function __construct()
            {
                self::$constructed = true;
            }
        };
        $trap::$constructed = false;

        try {
            $dispatcher->deliverQueued($trap::class, [], $trap::class, '__construct');
            $this->fail('A class that is no domain event must be refused.');
        } catch (UndeliverableEvent) {
            $this->assertFalse($trap::$constructed);
        }

        $this->expectException(UndeliverableEvent::class);
        $dispatcher->deliverQueued(FaqCreated::class, $this->faqCreated()->toArray(), $trap::class, '__construct');
    }

    public function testADomainSubscriberCannotReceiveEventsThatAreNotDomainEvents(): void
    {
        $subscriber = new class implements EventSubscriberInterface {
            public static function getSubscribedEvents(): array
            {
                return ['scheduler.register_tasks' => 'onRegisterTasks'];
            }

            public function onRegisterTasks(object $event): void
            {
                $GLOBALS['pmf_wiring_probe']['scheduler'] = $event::class;
            }
        };
        $this->usePluginManager($this->pluginManagerWith($this->registered($subscriber)));
        $this->configuration->getDomainEventDispatcher();

        // The removed scheduler event: a listener must never receive it, whoever dispatches it
        $this->configuration->getEventDispatcher()->dispatch(new PluginEvent(null), 'scheduler.register_tasks');

        $this->assertArrayNotHasKey('scheduler', $GLOBALS['pmf_wiring_probe']);
    }

    public function testASubscriberIsAskedOnceAndOnlyTheValidatedAnswerIsWired(): void
    {
        $subscriber = new class implements EventSubscriberInterface {
            public static int $asked = 0;

            public static function getSubscribedEvents(): array
            {
                return ++self::$asked === 1
                    ? [FaqCreated::NAME => 'onEvent']
                    : ['template.page.footer' => 'onEvent', 'faq.updated' => 'onEvent'];
            }

            public function onEvent(object $event): void
            {
            }
        };
        $this->usePluginManager($this->pluginManagerWith($this->registered($subscriber)));

        $this->configuration->getDomainEventDispatcher();

        $this->assertSame(1, $subscriber::$asked);
        $this->assertCount(1, $this->configuration->getEventDispatcher()->getListeners(FaqCreated::NAME));
        $this->assertSame([], $this->configuration->getEventDispatcher()->getListeners('template.page.footer'));
        $this->assertSame([], $this->configuration->getEventDispatcher()->getListeners('faq.updated'));
    }
}
