<?php

declare(strict_types=1);

namespace phpMyFAQ\Event;

use phpMyFAQ\Configuration;
use phpMyFAQ\Enums\FaqStatus;
use phpMyFAQ\Event\Faq\FaqCreated;
use phpMyFAQ\TestDatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(Configuration::class)]
#[UsesNamespace('phpMyFAQ')]
final class ConfigurationDomainEventsTest extends TestCase
{
    use TestDatabaseTrait;

    public function testAConfigurationOwnsADomainEventDispatcher(): void
    {
        $configuration = $this->createTestConfiguration();

        $this->assertSame($configuration->getDomainEventDispatcher(), $configuration->getDomainEventDispatcher());
    }

    public function testDomainEventsReachListenersOnTheSymfonyDispatcherOfTheConfiguration(): void
    {
        $configuration = $this->createTestConfiguration();
        $received = [];

        $this->assertSame($configuration->getEventDispatcher(), $configuration->getEventDispatcher());
        $configuration->getEventDispatcher()->addListener(
            FaqCreated::NAME,
            static function (FaqCreated $event) use (&$received): void {
                $received[] = $event;
            },
        );

        $configuration->getDomainEventDispatcher()->dispatch(new FaqCreated(7, 'en', 1007, FaqStatus::Draft));

        $this->assertCount(1, $received);
    }

    public function testTheRealDispatcherIsADomainEventDispatcher(): void
    {
        $configuration = $this->createTestConfiguration();

        $this->assertInstanceOf(DomainEventDispatcher::class, $configuration->getDomainEventDispatcher());
    }

    public function testTheDomainEventDispatcherCanBeReplaced(): void
    {
        $configuration = $this->createTestConfiguration();
        $recorder = new EventRecorder();

        $recorder->attachTo($configuration);
        $configuration->getDomainEventDispatcher()->dispatch(new FaqCreated(7, 'en', 1007, FaqStatus::Draft));

        $this->assertCount(1, $recorder->of(FaqCreated::class));
    }

    public function testTheDispatchersCannotBeOverwrittenThroughTheBulkUpdate(): void
    {
        $configuration = $this->createTestConfiguration();
        $dispatcher = $configuration->getDomainEventDispatcher();

        $configuration->update([
            'core.domainEventDispatcher' => 'overwritten',
            'core.eventDispatcher' => 'overwritten',
        ]);

        $this->assertSame($dispatcher, $configuration->getDomainEventDispatcher());
    }
}
