<?php

namespace phpMyFAQ\Queue\Runner;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(RunThrottle::class)]
class RunThrottleTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = sys_get_temp_dir() . '/pmf-throttle-' . bin2hex(random_bytes(6)) . '/in-request.touch';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @rmdir(dirname($this->file));

        parent::tearDown();
    }

    public function testPassesOncePerInterval(): void
    {
        $now = 1_800_000_000;
        $throttle = new RunThrottle($this->file, 60, static function () use (&$now): int {
            return $now;
        });

        $this->assertTrue($throttle->tryPass());
        $this->assertFalse($throttle->tryPass());

        $now += 59;
        $this->assertFalse($throttle->tryPass());

        $now += 1;
        $this->assertTrue($throttle->tryPass());
    }

    public function testUnwritableThrottleDirectoryDoesNotThrow(): void
    {
        $blocker = tempnam(sys_get_temp_dir(), 'pmf-not-a-dir-');
        $this->assertNotFalse($blocker);

        try {
            $throttle = new RunThrottle($blocker . '/sub/in-request.touch');

            $this->assertFalse($throttle->tryPass());
        } finally {
            unlink($blocker);
        }
    }

    public function testAFailedWriteIsLoggedOncePerCall(): void
    {
        $blocker = tempnam(sys_get_temp_dir(), 'pmf-not-a-dir-');
        $this->assertNotFalse($blocker);
        $file = $blocker . '/sub/in-request.touch';

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->exactly(2))
            ->method('error')
            ->with(
                $this->stringContains('throttle file cannot be written'),
                $this->callback(static function (array $context) use ($file): bool {
                    self::assertSame($file, $context['file']);
                    return true;
                }),
            );

        try {
            $throttle = new RunThrottle($file, 60, null, $logger);

            $this->assertFalse($throttle->tryPass());
            $this->assertFalse($throttle->tryPass());
        } finally {
            unlink($blocker);
        }
    }

    public function testATurnedAwayCallIsNotLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $throttle = new RunThrottle($this->file, 60, static fn(): int => 1_800_000_000, $logger);

        $this->assertTrue($throttle->tryPass());
        $this->assertFalse($throttle->tryPass());
    }

    public function testAFutureModificationTimePassesAndResetsTheInterval(): void
    {
        $now = 1_800_000_000;
        $throttle = new RunThrottle($this->file, 60, static function () use (&$now): int {
            return $now;
        });
        $this->assertTrue($throttle->tryPass());

        // The clock went backwards: the stored time lies in the future.
        $now -= 3_600;
        $this->assertTrue($throttle->tryPass());
        $this->assertFalse($throttle->tryPass());
        $this->assertSame($now, filemtime($this->file));
    }

    public function testThePreviousErrorHandlerIsActiveAgainAfterAFailedPass(): void
    {
        $blocker = tempnam(sys_get_temp_dir(), 'pmf-not-a-dir-');
        $this->assertNotFalse($blocker);
        $previous = static fn(): bool => false;
        set_error_handler($previous);

        try {
            new RunThrottle($blocker . '/sub/in-request.touch')->tryPass();

            $current = set_error_handler(static fn(): bool => false);
            restore_error_handler();
            $this->assertSame($previous, $current);
        } finally {
            restore_error_handler();
            unlink($blocker);
        }
    }

    public function testAThrottleFileThatCannotBeTouchedInAnExistingDirectoryIsLogged(): void
    {
        $directory = dirname($this->file);
        mkdir($directory, 0o700, true);
        // A name beyond NAME_MAX makes touch() fail although the directory exists.
        $file = $directory . '/' . str_repeat('a', 300);

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('throttle file cannot be written'),
                $this->callback(static function (array $context) use ($file): bool {
                    self::assertSame($file, $context['file']);
                    return true;
                }),
            );

        $this->assertFalse(new RunThrottle($file, 60, null, $logger)->tryPass());
    }
}
