<?php

declare(strict_types=1);

namespace phpMyFAQ\Queue;

use phpMyFAQ\Configuration;
use phpMyFAQ\Queue\Transport\DatabaseTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WorkerFactory::class)]
#[UsesClass(Worker::class)]
final class WorkerFactoryTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function valueProvider(): iterable
    {
        yield 'configured' => ['1200', 1200];
        yield 'minimum' => ['60', 60];
        yield 'missing' => [null, 900];
        yield 'too small' => ['59', 900];
        yield 'zero' => ['0', 900];
        yield 'negative' => ['-5', 900];
        yield 'not numeric' => ['abc', 900];
        yield 'fraction' => ['90.5', 900];
        yield 'empty' => ['', 900];
    }

    public function testItBuildsAWorkerFromTheConfiguration(): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturn('1200');

        $worker = WorkerFactory::create($this->createStub(DatabaseTransport::class), $configuration);

        $this->assertSame(1200, new \ReflectionProperty($worker, 'reservationTimeout')->getValue($worker));
    }

    #[DataProvider('valueProvider')]
    public function testItFallsBackToTheDefaultForUnusableValues(mixed $stored, int $expected): void
    {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('get')->willReturnMap([['queue.reservationTimeout', $stored]]);

        $this->assertSame($expected, WorkerFactory::reservationTimeout($configuration));
    }
}
