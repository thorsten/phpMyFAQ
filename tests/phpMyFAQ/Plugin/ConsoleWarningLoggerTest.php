<?php

declare(strict_types=1);

namespace phpMyFAQ\Plugin;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConsoleWarningLogger::class)]
final class ConsoleWarningLoggerTest extends TestCase
{
    public function testWarningsAndErrorsAreWrittenToTheStreamAndLogged(): void
    {
        $stream = fopen('php://memory', 'w+');
        $handler = new TestHandler();
        $logger = new ConsoleWarningLogger(new Logger('test', [$handler]), $stream);

        $logger->info('quiet');
        $logger->warning('Plugin "DemoPlugin" is odd');
        $logger->error('Plugin "DemoPlugin" broke');

        rewind($stream);
        $written = (string) stream_get_contents($stream);
        self::assertStringNotContainsString('quiet', $written);
        self::assertStringContainsString('Plugin "DemoPlugin" is odd', $written);
        self::assertStringContainsString('Plugin "DemoPlugin" broke', $written);
        self::assertTrue($handler->hasRecordThatContains('quiet', Level::Info));
        self::assertCount(3, $handler->getRecords());
    }
}
