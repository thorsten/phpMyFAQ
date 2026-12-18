<?php

namespace phpMyFAQ\Storage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantScopedStorage::class)]
#[UsesClass(FilesystemStorage::class)]
class TenantScopedStorageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/pmf-storage-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->removeDirectory($this->root);
    }

    public function testListAndReadStreamStayInsideTheTenantPrefix(): void
    {
        $inner = new FilesystemStorage($this->root);
        $inner->put('7/backups/set/manifest.json', 'mine');
        $inner->put('8/backups/set/manifest.json', 'other tenant');
        $storage = new TenantScopedStorage($inner, '7/backups');

        $this->assertSame(['set/manifest.json'], $storage->list());
        $this->assertSame(['set/manifest.json'], $storage->list('set'));
        $stream = $storage->readStream('set/manifest.json');
        $this->assertSame('mine', stream_get_contents($stream));
        fclose($stream);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (array_diff(scandir($directory), ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }

    public function testPrefixesAllOperationsWithTenantScope(): void
    {
        $inner = new RecordingStorage();
        $storage = new TenantScopedStorage($inner, '15/attachments');

        $stream = fopen('php://memory', 'rb+');
        fwrite($stream, 'stream');
        rewind($stream);

        $this->assertTrue($storage->put('a.txt', 'A'));
        $this->assertTrue($storage->putStream('b.txt', $stream));
        $storage->get('c.txt');
        $storage->delete('d.txt');
        $storage->exists('e.txt');
        $storage->url('f.txt');
        $storage->size('g.txt');

        $this->assertSame(
            [
                ['put',       '15/attachments/a.txt'],
                ['putStream', '15/attachments/b.txt'],
                ['get',       '15/attachments/c.txt'],
                ['delete',    '15/attachments/d.txt'],
                ['exists',    '15/attachments/e.txt'],
                ['url',       '15/attachments/f.txt'],
                ['size',      '15/attachments/g.txt'],
            ],
            $inner->calls,
        );

        fclose($stream);
    }

    public function testEmptyPathResolvesToTheTenantPrefixItself(): void
    {
        $inner = new RecordingStorage();
        $storage = new TenantScopedStorage($inner, '/15/attachments/');

        $this->assertSame('https://example.com/15/attachments', $storage->url(''));
        $this->assertSame([['url', '15/attachments']], $inner->calls);
    }
}

final class RecordingStorage implements StorageInterface
{
    public array $calls = [];

    public function put(string $path, string $contents): bool
    {
        $this->calls[] = ['put', $path];
        return true;
    }

    public function putStream(string $path, mixed $stream): bool
    {
        $this->calls[] = ['putStream', $path];
        return true;
    }

    public function get(string $path): string
    {
        $this->calls[] = ['get', $path];
        return 'x';
    }

    public function delete(string $path): bool
    {
        $this->calls[] = ['delete', $path];
        return true;
    }

    public function exists(string $path): bool
    {
        $this->calls[] = ['exists', $path];
        return true;
    }

    public function url(string $path): string
    {
        $this->calls[] = ['url', $path];
        return 'https://example.com/' . $path;
    }

    public function size(string $path): int
    {
        $this->calls[] = ['size', $path];
        return 1;
    }

    public function readStream(string $path): mixed
    {
        $this->calls[] = ['readStream', $path];
        return fopen('php://memory', 'rb');
    }

    public function list(string $prefix = ''): array
    {
        $this->calls[] = ['list', $prefix];
        return [];
    }
}
