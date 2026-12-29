<?php

namespace phpMyFAQ\Queue\Runner;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(SymfonyRunLock::class)]
class SymfonyRunLockTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/pmf-lock-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory . '/*') ?: []);
        @rmdir($this->directory);

        parent::tearDown();
    }

    public function testASecondHolderIsTurnedAwayUntilRelease(): void
    {
        $first = new SymfonyRunLock($this->directory);
        $second = new SymfonyRunLock($this->directory);

        $this->assertTrue($first->acquire());
        $this->assertFalse($second->acquire());

        $first->release();

        $this->assertTrue($second->acquire());
        $second->release();
    }

    public function testReleaseWithoutAcquireIsHarmless(): void
    {
        new SymfonyRunLock($this->directory)->release();

        $this->assertTrue(true);
    }

    public function testAnUnusableDirectoryCountsAsNotAcquired(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pmf-not-a-dir-');
        $this->assertNotFalse($file);

        try {
            // A path below a regular file can never become a directory.
            $this->assertFalse(new SymfonyRunLock($file . '/locks')->acquire());
        } finally {
            unlink($file);
        }
    }

    public function testAnUnusableDirectoryIsLoggedWithItsPath(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pmf-not-a-dir-');
        $this->assertNotFalse($file);
        $directory = $file . '/locks';

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('skipped because the lock store is unusable'),
                $this->callback(static function (array $context) use ($directory): bool {
                    self::assertSame($directory, $context['directory']);
                    return true;
                }),
            );

        try {
            $this->assertFalse(new SymfonyRunLock($directory, $logger)->acquire());
        } finally {
            unlink($file);
        }
    }

    public function testAHeldLockLeavesTheStoreUsable(): void
    {
        $first = new SymfonyRunLock($this->directory);
        $second = new SymfonyRunLock($this->directory);

        $this->assertTrue($first->acquire());
        $this->assertFalse($second->acquire());
        $this->assertTrue($second->isUsable());

        $first->release();
    }

    public function testAMissingDirectoryIsCreatedAndUsable(): void
    {
        $this->assertDirectoryDoesNotExist($this->directory);

        $this->assertTrue(new SymfonyRunLock($this->directory)->isUsable());
        $this->assertDirectoryExists($this->directory);
    }

    public function testADirectoryThatCannotBeCreatedIsNotUsable(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pmf-not-a-dir-');
        $this->assertNotFalse($file);

        try {
            $this->assertFalse(new SymfonyRunLock($file . '/locks')->isUsable());
        } finally {
            unlink($file);
        }
    }

    public function testAReadOnlyDirectoryIsNotUsable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can write to every directory.');
        }

        mkdir($this->directory, 0o500);

        try {
            $this->assertFalse(new SymfonyRunLock($this->directory)->isUsable());
        } finally {
            chmod($this->directory, 0o700);
        }
    }

    public function testAStoreThatFailedOnAcquireIsNotUsable(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pmf-not-a-dir-');
        $this->assertNotFalse($file);
        $lock = new SymfonyRunLock($file . '/locks');

        try {
            $this->assertFalse($lock->acquire());
            $this->assertFalse($lock->isUsable());
        } finally {
            unlink($file);
        }
    }
}
