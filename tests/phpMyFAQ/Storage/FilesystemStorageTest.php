<?php

namespace phpMyFAQ\Storage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FilesystemStorage::class)]
class FilesystemStorageTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phpmyfaq-storage-' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->removeDirectory($this->tmpDir);
    }

    public function testPutGetExistsSizeDeleteAndUrl(): void
    {
        $storage = new FilesystemStorage($this->tmpDir, 'https://cdn.example.com/storage');

        $this->assertTrue($storage->put('foo/bar.txt', 'hello world'));
        $this->assertTrue($storage->exists('foo/bar.txt'));
        $this->assertSame('hello world', $storage->get('foo/bar.txt'));
        $this->assertSame(strlen('hello world'), $storage->size('foo/bar.txt'));
        $this->assertSame('https://cdn.example.com/storage/foo/bar.txt', $storage->url('foo/bar.txt'));
        $this->assertTrue($storage->delete('foo/bar.txt'));
        $this->assertFalse($storage->exists('foo/bar.txt'));
    }

    public function testPrivateStorageRestrictsFilesAndFoldersToTheOwner(): void
    {
        $storage = new FilesystemStorage($this->tmpDir, private: true);
        $storage->put('set/manifest.json', '{}');
        $stream = fopen('php://memory', 'rb+');
        fwrite($stream, 'data');
        rewind($stream);
        $storage->putStream('set/database.sql.gz', $stream);
        fclose($stream);

        $this->assertSame(0o700, fileperms($this->tmpDir . '/set') & 0o777);
        $this->assertSame(0o600, fileperms($this->tmpDir . '/set/manifest.json') & 0o777);
        $this->assertSame(0o600, fileperms($this->tmpDir . '/set/database.sql.gz') & 0o777);
    }

    public function testPrivateStorageCreatesOnlyTheFolderOfTheFileOwnerOnly(): void
    {
        $storage = new FilesystemStorage($this->tmpDir, private: true);
        $umask = umask(0o022);
        try {
            $storage->put('0/backups/set/manifest.json', '{}');
            $storage->putStream('1/backups/set/database.sql.gz', $this->stream('dump'));
        } finally {
            umask($umask);
        }

        foreach (['0', '0/backups', '1', '1/backups'] as $shared) {
            $this->assertSame(0o755, fileperms($this->tmpDir . '/' . $shared) & 0o777, $shared);
        }

        $this->assertSame(0o700, fileperms($this->tmpDir . '/0/backups/set') & 0o777);
        $this->assertSame(0o700, fileperms($this->tmpDir . '/1/backups/set') & 0o777);
    }

    public function testDeletingTheLastFileRemovesItsFolderInPrivateStorage(): void
    {
        $storage = new FilesystemStorage($this->tmpDir, private: true);
        $storage->put('0/backups/set/manifest.json', '{}');
        $storage->put('0/backups/set/database.sql.gz', 'dump');

        $storage->delete('0/backups/set/manifest.json');
        $this->assertDirectoryExists($this->tmpDir . '/0/backups/set');

        $storage->delete('0/backups/set/database.sql.gz');
        $this->assertDirectoryDoesNotExist($this->tmpDir . '/0/backups/set');
        $this->assertDirectoryExists($this->tmpDir . '/0/backups');
    }

    public function testDeletingAFileKeepsItsFolderInSharedStorage(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);
        $storage->put('ab/cd/file.bin', 'x');

        $storage->delete('ab/cd/file.bin');

        $this->assertDirectoryExists($this->tmpDir . '/ab/cd');
    }

    /** @return resource */
    private function stream(string $contents): mixed
    {
        $stream = fopen('php://memory', 'rb+');
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    public function testReadStreamReturnsTheFileContents(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);
        $storage->put('a/b.txt', 'hello');

        $stream = $storage->readStream('a/b.txt');

        $this->assertIsResource($stream);
        $this->assertSame('hello', stream_get_contents($stream));
        fclose($stream);
    }

    public function testReadStreamThrowsForAMissingFile(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);

        $this->expectException(StorageException::class);
        $storage->readStream('missing.txt');
    }

    public function testListReturnsSortedRelativePathsBelowThePrefix(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);
        $storage->put('sets/2/part.gz', 'x');
        $storage->put('sets/1/manifest.json', 'x');
        $storage->put('other/file.txt', 'x');

        $this->assertSame(['sets/1/manifest.json', 'sets/2/part.gz'], $storage->list('sets'));
        $this->assertSame(['other/file.txt', 'sets/1/manifest.json', 'sets/2/part.gz'], $storage->list());
        $this->assertSame([], $storage->list('nothing-here'));
    }

    public function testPutStreamWritesContents(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);
        $stream = fopen('php://memory', 'rb+');
        $this->assertIsResource($stream);

        try {
            fwrite($stream, 'stream content');
            rewind($stream);

            $this->assertTrue($storage->putStream('stream/file.txt', $stream));
            $this->assertSame('stream content', $storage->get('stream/file.txt'));
        } finally {
            fclose($stream);
        }
    }

    public function testPutStreamThrowsForInvalidStream(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);

        $this->expectException(StorageException::class);
        $storage->putStream('invalid/file.txt', 'not-a-stream');
    }

    public function testUrlAlwaysUsesForwardSlashes(): void
    {
        $storage = new FilesystemStorage($this->tmpDir, 'https://cdn.example.com/files');

        // Even with backslashes in the input path, the URL should use forward slashes
        $this->assertSame(
            'https://cdn.example.com/files/attachments/123/file.pdf',
            $storage->url('attachments\\123\\file.pdf'),
        );
    }

    public function testUrlWithoutBaseUrlUsesForwardSlashes(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);

        $url = $storage->url('sub/dir/file.txt');

        $this->assertStringNotContainsString('\\', $url);
        $this->assertStringContainsString('sub/dir/file.txt', $url);
    }

    public function testUrlWithTrailingSlashInBaseUrl(): void
    {
        $storage = new FilesystemStorage($this->tmpDir, 'https://cdn.example.com/storage/');

        $this->assertSame('https://cdn.example.com/storage/foo/bar.txt', $storage->url('foo/bar.txt'));
    }

    public function testConstructorTrimsTrailingSlashes(): void
    {
        // Forward slash trailing
        $storage = new FilesystemStorage($this->tmpDir . '/', 'https://cdn.example.com');
        $this->assertTrue($storage->put('trim-test.txt', 'ok'));
        $this->assertSame('ok', $storage->get('trim-test.txt'));
    }

    public function testDoubleDotInFilenameIsAllowed(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);

        $this->assertTrue($storage->put('backups/file..backup.txt', 'data'));
        $this->assertSame('data', $storage->get('backups/file..backup.txt'));
    }

    public function testTraversalPathThrowsException(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);

        $this->expectException(StorageException::class);
        $storage->put('../escape.txt', 'invalid');
    }

    public function testEmptySegmentPathThrowsException(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);

        $this->expectException(StorageException::class);
        $storage->put('foo//bar.txt', 'invalid');
    }

    public function testPutThrowsWhenDirectoryCannotBeCreated(): void
    {
        $blockingFile = $this->tmpDir . '/blocked';
        file_put_contents($blockingFile, 'x');
        $storage = new FilesystemStorage($blockingFile);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Unable to create directory for storage path');

        $this->withoutFilesystemWarnings(fn(): bool => $storage->put('nested/file.txt', 'data'));
    }

    public function testPutThrowsWhenTargetCannotBeWritten(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);
        mkdir($this->tmpDir . '/existing-dir', 0777, true);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Unable to write file to storage path: existing-dir');

        $this->withoutFilesystemWarnings(fn(): bool => $storage->put('existing-dir', 'data'));
    }

    public function testPutStreamThrowsWhenDirectoryCannotBeCreated(): void
    {
        $blockingFile = $this->tmpDir . '/blocked';
        file_put_contents($blockingFile, 'x');
        $storage = new FilesystemStorage($blockingFile);
        $stream = fopen('php://memory', 'rb+');
        $this->assertIsResource($stream);

        try {
            fwrite($stream, 'data');
            rewind($stream);

            $this->expectException(StorageException::class);
            $this->expectExceptionMessage('Unable to create directory for storage path');
            $this->withoutFilesystemWarnings(fn(): bool => $storage->putStream('nested/file.txt', $stream));
        } finally {
            fclose($stream);
        }
    }

    public function testPutStreamThrowsWhenTheSourceStreamCannotBeRead(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);
        $writeOnlySource = $this->tmpDir . '/write-only-source.txt';
        $stream = fopen($writeOnlySource, 'wb');
        $this->assertIsResource($stream);

        try {
            $this->expectException(StorageException::class);
            $this->expectExceptionMessage('Unable to write stream contents: target.txt');
            $this->withoutFilesystemWarnings(fn(): bool => $storage->putStream('target.txt', $stream));
        } finally {
            fclose($stream);
        }
    }

    public function testPutStreamThrowsWhenTargetCannotBeOpened(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);
        mkdir($this->tmpDir . '/existing-dir', 0777, true);
        $stream = fopen('php://memory', 'rb+');
        $this->assertIsResource($stream);

        try {
            fwrite($stream, 'data');
            rewind($stream);

            $this->expectException(StorageException::class);
            $this->expectExceptionMessage('Unable to open file for writing');
            $this->withoutFilesystemWarnings(fn(): bool => $storage->putStream('existing-dir', $stream));
        } finally {
            fclose($stream);
        }
    }

    public function testGetThrowsWhenFileCannotBeRead(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Unable to read file from storage path');
        $this->withoutFilesystemWarnings(fn(): string => $storage->get('missing.txt'));
    }

    public function testDeleteReturnsFalseForMissingFile(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);

        $this->assertFalse($storage->delete('missing.txt'));
    }

    public function testDeleteThrowsWhenPathPointsToDirectory(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);
        mkdir($this->tmpDir . '/delete-me', 0777, true);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Unable to delete file from storage path');
        $this->withoutFilesystemWarnings(fn(): bool => $storage->delete('delete-me'));
    }

    public function testSizeThrowsWhenFileDoesNotExist(): void
    {
        $storage = new FilesystemStorage($this->tmpDir);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Unable to fetch file size for storage path');
        $this->withoutFilesystemWarnings(fn(): int => $storage->size('missing.txt'));
    }

    public function testUrlThrowsForEmptyPath(): void
    {
        $storage = new FilesystemStorage($this->tmpDir, 'https://cdn.example.com/files');

        $this->expectException(StorageException::class);
        $storage->url('');
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }

            unlink($path);
        }

        rmdir($directory);
    }

    private function withoutFilesystemWarnings(callable $callback): mixed
    {
        set_error_handler(static fn(): true => true);

        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }
}
