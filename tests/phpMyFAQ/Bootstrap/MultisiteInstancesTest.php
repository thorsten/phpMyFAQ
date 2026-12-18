<?php

declare(strict_types=1);

namespace phpMyFAQ\Bootstrap;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MultisiteInstances::class)]
final class MultisiteInstancesTest extends TestCase
{
    private string $multisiteDirectory;

    protected function setUp(): void
    {
        $this->multisiteDirectory = sys_get_temp_dir() . '/pmf-multisite-instances-' . bin2hex(random_bytes(6));
        mkdir($this->multisiteDirectory, 0o777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->multisiteDirectory . '/multisite.php');
        @rmdir($this->multisiteDirectory . '/one.example.org');
        @rmdir($this->multisiteDirectory);
    }

    public function testExistWhenAHostDirectoryLiesNextToTheMultisiteScript(): void
    {
        touch($this->multisiteDirectory . '/multisite.php');
        mkdir($this->multisiteDirectory . '/one.example.org');

        $this->assertTrue(new MultisiteInstances($this->multisiteDirectory)->exist());
    }

    public function testDoNotExistWhenOnlyTheMultisiteScriptIsShipped(): void
    {
        touch($this->multisiteDirectory . '/multisite.php');

        $this->assertFalse(new MultisiteInstances($this->multisiteDirectory)->exist());
    }

    public function testDoNotExistWhenTheMultisiteScriptWasRemoved(): void
    {
        mkdir($this->multisiteDirectory . '/one.example.org');

        $this->assertFalse(new MultisiteInstances($this->multisiteDirectory)->exist());
    }

    public function testDoNotExistWhenTheMultisiteDirectoryIsMissing(): void
    {
        $this->assertFalse(new MultisiteInstances($this->multisiteDirectory . '/missing')->exist());
    }

    public function testConfigDirectoriesListEveryInstanceDirectory(): void
    {
        touch($this->multisiteDirectory . '/multisite.php');
        mkdir($this->multisiteDirectory . '/one.example.org');

        $this->assertSame(
            [$this->multisiteDirectory . '/one.example.org'],
            new MultisiteInstances($this->multisiteDirectory)->configDirectories(),
        );
    }

    public function testConfigDirectoriesAreListedWithoutTheMultisiteScript(): void
    {
        mkdir($this->multisiteDirectory . '/one.example.org');

        $this->assertSame(
            [$this->multisiteDirectory . '/one.example.org'],
            new MultisiteInstances($this->multisiteDirectory)->configDirectories(),
        );
    }

    public function testConfigDirectoriesAreEmptyWhenTheMultisiteDirectoryIsMissing(): void
    {
        $this->assertSame([], new MultisiteInstances($this->multisiteDirectory . '/missing')->configDirectories());
    }

    public function testConfigDirectoriesAreEmptyWhenTheMultisiteDirectoryCannotBeRead(): void
    {
        // A directory that exists but cannot be opened, as one without read permission.
        stream_wrapper_register('pmf-unreadable', UnreadableDirectoryWrapper::class);
        set_error_handler(static fn(): bool => true);
        try {
            $instances = new MultisiteInstances('pmf-unreadable://multisite');

            $this->assertSame([], $instances->configDirectories());
            $this->assertFalse($instances->exist());
        } finally {
            restore_error_handler();
            stream_wrapper_unregister('pmf-unreadable');
        }
    }
}

/**
 * Stream wrapper whose every path is a directory that refuses to be opened.
 */
final class UnreadableDirectoryWrapper
{
    /** @var resource|null */
    public $context;

    /**
     * @return array<string, int>
     */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0o040000 | 0o755];
    }

    public function dir_opendir(string $path, int $options): bool
    {
        return false;
    }
}
