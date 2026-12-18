<?php

declare(strict_types=1);

namespace phpMyFAQ;

use phpMyFAQ\Container\ContainerRegistry;
use phpMyFAQ\EventListener\VisitCounterListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Visits are counted on the public pages only: the admin and the APIs must not add to them.
 */
#[CoversClass(Kernel::class)]
#[UsesNamespace('phpMyFAQ')]
final class KernelVisitCounterTest extends TestCase
{
    protected function tearDown(): void
    {
        ContainerRegistry::reset();

        parent::tearDown();
    }

    public function testThePublicKernelCountsVisitsOnTheResponse(): void
    {
        $this->assertCount(1, $this->visitCounterListeners('public'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherContextProvider(): iterable
    {
        yield 'admin' => ['admin'];
        yield 'api' => ['api'];
        yield 'admin-api' => ['admin-api'];
    }

    #[DataProvider('otherContextProvider')]
    public function testOtherKernelsDoNotCountVisits(string $routingContext): void
    {
        $this->assertSame([], $this->visitCounterListeners($routingContext));
    }

    /**
     * @return list<callable>
     */
    private function visitCounterListeners(string $routingContext): array
    {
        $kernel = new Kernel(routingContext: $routingContext, debug: true);
        $dispatcher = $kernel->getContainer()->get('phpmyfaq.event_dispatcher');
        $this->assertInstanceOf(EventDispatcher::class, $dispatcher);

        return array_values(array_filter(
            $dispatcher->getListeners(KernelEvents::RESPONSE),
            static fn(mixed $listener): bool => is_array($listener) && $listener[0] instanceof VisitCounterListener,
        ));
    }
}
