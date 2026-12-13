<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin\Testing;

use DateTimeImmutable;
use phpMyFAQ\Event\DomainEvent;
use phpMyFAQ\Plugin\PluginIntegrity;
use phpMyFAQ\Plugin\TestingFixture\HappenedSubscriber;
use phpMyFAQ\Plugin\TestingFixture\TestingFixturePlugin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use RuntimeException;

#[CoversClass(PluginTestCase::class)]
#[UsesNamespace('phpMyFAQ')]
final class PluginTestCaseTest extends PluginTestCase
{
    protected function manifestFile(): string
    {
        return PMF_TEST_DIR . '/fixtures/plugins/TestingFixture/plugin.json';
    }

    public function testItReadsTheManifest(): void
    {
        $this->assertSame('TestingFixture', $this->manifest()->name);
        $this->assertSame('testing-fixture', $this->manifest()->slug());
    }

    public function testTheContextPointsAtThePluginDirectory(): void
    {
        $this->assertSame(PMF_TEST_DIR . '/fixtures/plugins/TestingFixture', $this->context()->directory());
    }

    public function testRegistrationsHoldWhatThePluginRegistered(): void
    {
        $registrations = $this->registrations();

        $this->assertCount(2, $registrations->subscribers);
        $this->assertInstanceOf(TestingFixturePlugin::class, $registrations->subscribers[0]);
        $this->assertInstanceOf(HappenedSubscriber::class, $registrations->subscribers[1]);
    }

    public function testRegisterRunsOnlyOncePerTest(): void
    {
        $this->assertSame($this->registrations(), $this->registrations());
    }

    public function testATemplatePointReturnsTheOutputOfThePlugin(): void
    {
        $this->assertSame('fixture:hello', $this->triggerTemplatePoint('testing.point', 'hello'));
    }

    public function testASettingSavedBeforeRegistrationReachesThePlugin(): void
    {
        $this->context()->saveSetting('prefix', 'custom');

        $this->assertSame('custom:hello', $this->triggerTemplatePoint('testing.point', 'hello'));
    }

    public function testATemplatePointWithoutAListenerRendersNothing(): void
    {
        $this->assertSame('', $this->triggerTemplatePoint('nobody.listens'));
    }

    public function testATemplatePointDoesNotReachADomainSubscriber(): void
    {
        HappenedSubscriber::$received = [];

        $this->triggerTemplatePoint('testing.point', 'hello');

        $this->assertSame([], HappenedSubscriber::$received);
    }

    public function testADomainEventIsDeliveredToTheSubscriber(): void
    {
        HappenedSubscriber::$received = [];
        $event = new readonly class implements DomainEvent {
            public function name(): string
            {
                return 'testing.happened';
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
                return new self();
            }
        };

        $this->deliver($event);

        $this->assertSame([$event::class], HappenedSubscriber::$received);
    }

    public function testAnExceptionOfAListenerFailsTheTest(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');

        $this->triggerTemplatePoint('testing.throws');
    }

    public function testTheFixtureStaysIntactForTheRealLoadingPath(): void
    {
        $result = new PluginIntegrity()->verify($this->manifest());

        $this->assertTrue($result->passed(), implode("\n", array_map(strval(...), $result->violations())));
    }
}
